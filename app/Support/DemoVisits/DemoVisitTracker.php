<?php

namespace App\Support\DemoVisits;

use App\Domain\Signing\Services\SigningDemo;
use App\Models\DemoVisit;
use App\Support\ClinicMode;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * VISITAS A LA DEMOSTRACIÓN — quién entra a ver el sistema (20-oct-2026).
 *
 * La demo se recorre con cuentas compartidas por puesto (`admin@his.test`…), así que la
 * bitácora de accesos no distingue a una persona de otra. Esto distingue NAVEGADORES: una
 * cookie de primera parte con un uuid anónimo (`demo_vid`), que basta para contar visitantes
 * únicos y ver quién regresa. (Sin enlaces personalizados: decisión del responsable del producto, 20-oct.)
 *
 * Solo corre en demostración (`ClinicMode`): con `clinic_live` encendido no se escribe nada
 * ni se ponen cookies. No guarda datos clínicos: de cada página solo la SECCIÓN (primer
 * tramo de la ruta, nunca ids ni parámetros) y, de los QR, el código si es un ejemplo
 * sembrado (`DemoEjemplo…`) o un prefijo enmascarado si no.
 *
 * Dos pasos para no frenar la respuesta: `capture()` corre en el middleware ya con la
 * respuesta armada (decide si aplica y pone cookies) y `record()` en `terminate()`, después
 * de enviarla (un SELECT y un INSERT/UPDATE).
 *
 * La alerta por correo la arma GCP con una métrica de logs sobre la línea `DEMO_VISITA`
 * que se escribe al EMPEZAR una visita y al primer login o primer QR de esa visita.
 */
class DemoVisitTracker
{
    public const LOG_MESSAGE = 'DEMO_VISITA';

    private const MAX_MODULES = 40;

    private const MAX_DOCUMENTS = 30;

    /** Rutas que nunca son una visita: salud, disparadores de Cloud Scheduler, assets y el propio panel. */
    private const EXCLUDED_PATHS = ['up', 'tasks/*', 'build/*', 'storage/*', 'favicon.ico', 'robots.txt', 'visitas-demo', 'visitas-demo/*'];

    private const ASSET = '/\.(js|mjs|css|map|png|jpe?g|gif|svg|ico|webp|avif|woff2?|ttf|otf|eot|webmanifest)$/i';

    /**
     * ¿Se registra esta petición? Pone las cookies en la respuesta y devuelve lo que
     * `record()` necesita, o null si no hay nada que escribir.
     *
     * @return array<string, mixed>|null
     */
    public static function capture(Request $request, Response $response): ?array
    {
        if (! config('demo_visits.enabled') || ! $request->isMethod('GET') || $request->is(...self::EXCLUDED_PATHS)
            || preg_match(self::ASSET, $request->path()) === 1 || self::isPrefetch($request)
            || UserAgentSummary::isBot($request->userAgent())) {
            return null;
        }

        $cookies = config('demo_visits.cookies');

        if ($request->cookies->has($cookies['optout']) || ClinicMode::esReal()) {
            return null;
        }

        $visitorId = (string) $request->cookies->get($cookies['visitor']);
        if (! Str::isUuid($visitorId)) {
            $visitorId = (string) Str::uuid();
            $response->headers->setCookie(self::cookie($cookies['visitor'], $visitorId));
        }

        if (! self::isPage($request, $response)) {
            return null;
        }

        $user = $request->user();
        $routeName = (string) $request->route()?->getName();

        return [
            'visitor_id' => $visitorId,
            'user_id' => $user?->id,
            'user_email' => $user?->email,
            'role' => $user ? mb_substr($user->profileLabel(), 0, 80) : null,
            'ip' => $request->ip(),
            ...UserAgentSummary::summarize($request->userAgent()),
            'module' => self::section($request),
            'document' => self::document($request, $routeName),
            'qr' => $routeName === 'verify.document',
            'at' => now(),
        ];
    }

    /** Escribe la visita (nueva o en curso) y, si es un hito, la línea `DEMO_VISITA`. */
    public static function record(array $hit): void
    {
        /** @var Carbon $at */
        $at = $hit['at'];

        $visit = DemoVisit::query()
            ->where('visitor_id', $hit['visitor_id'])
            ->where('last_seen_at', '>=', $at->copy()->subMinutes(max(1, (int) config('demo_visits.idle_minutes', 30))))
            ->orderByDesc('last_seen_at')
            ->first();

        if ($visit === null) {
            // Revisión de seguridad 2026-11-25: sin la cookie cada petición abría una visita nueva
            // (una fila y una línea de bitácora): un script sin cookies llenaba la tabla y el log.
            // Visitas NUEVAS por IP y hora con tope; las páginas de una visita en curso no cuentan.
            $llave = 'demo-visita-nueva:'.hash('sha256', (string) $hit['ip']);
            if (\Illuminate\Support\Facades\RateLimiter::tooManyAttempts($llave, max(1, (int) config('demo_visits.new_per_ip_hour', 30)))) {
                return;
            }
            \Illuminate\Support\Facades\RateLimiter::hit($llave, 3600);

            $visit = DemoVisit::create([
                'visitor_id' => $hit['visitor_id'],
                'user_id' => $hit['user_id'],
                'user_email' => $hit['user_email'],
                'role' => $hit['role'],
                'roles' => $hit['role'] ? [$hit['role']] : [],
                'ip' => $hit['ip'],
                'browser' => $hit['browser'],
                'os' => $hit['os'],
                'device' => $hit['device'],
                'started_at' => $at,
                'last_seen_at' => $at,
                // Si ya llega con sesión (vuelve tras 30 min), la línea de inicio lleva el puesto
                // y no hace falta otra de «login».
                'logged_in_at' => $hit['user_id'] ? $at : null,
                'page_count' => 1,
                'modules' => [$hit['module']],
                'documents' => $hit['document'] ? [$hit['document']] : [],
            ]);

            // Una visita que EMPIEZA escaneando un QR deja una sola línea (evento qr), no dos.
            // `visita_numero` > 1 = el mismo navegador regresa.
            $number = DemoVisit::where('visitor_id', $hit['visitor_id'])->count();
            self::log($hit['qr'] ? 'qr' : 'inicio', $visit, $hit, true, $number);

            return;
        }

        $events = [];

        if ($hit['user_id']) {
            if ($visit->logged_in_at === null) {
                $visit->logged_in_at = $at;
                $events[] = 'login';
            }
            $visit->user_id = $hit['user_id'];
            $visit->user_email = $hit['user_email'];
            $visit->role = $hit['role'];
            $visit->roles = self::append($visit->roles, $hit['role'], 20);
        }

        if ($hit['qr'] && ! collect($visit->documents ?? [])->contains(fn ($d) => self::isQrPath($d))) {
            $events[] = 'qr';
        }

        $visit->modules = self::append($visit->modules, $hit['module'], self::MAX_MODULES);
        $visit->documents = self::append($visit->documents, $hit['document'], self::MAX_DOCUMENTS);
        $visit->page_count = $visit->page_count + 1;
        $visit->last_seen_at = $at;
        $visit->save();

        foreach ($events as $event) {
            self::log($event, $visit, $hit, false);
        }
    }

    public static function cookie(string $name, string $value): \Symfony\Component\HttpFoundation\Cookie
    {
        return cookie($name, $value, (int) config('demo_visits.cookie_minutes'), '/', null, true, true, false, 'lax');
    }

    /** Sección = primer tramo de la ruta. Nunca ids ni query string. */
    public static function section(Request $request): string
    {
        $first = explode('/', trim($request->path(), '/'))[0];

        return $first === '' || $first === 'login' ? 'login' : mb_substr($first, 0, 40);
    }

    /** ¿Es un QR de documento firmado (`/v/<código>`, sin el sello ni el certificado)? */
    public static function isQrPath(?string $path): bool
    {
        return is_string($path) && preg_match('#^/v/[^/]+$#', $path) === 1;
    }

    private static function log(string $event, DemoVisit $visit, array $hit, bool $new, ?int $number = null): void
    {
        Log::info(self::LOG_MESSAGE, array_filter([
            'evento' => $event,
            'nueva_visita' => $new,
            'visitante' => substr($visit->visitor_id, 0, 8),
            'visita_numero' => $number,
            'puesto' => $visit->role,
            'dispositivo' => $visit->device,
            'sistema' => $visit->os,
            'navegador' => $visit->browser,
            'ruta_qr' => $event === 'qr' ? $hit['document'] : null,
            'visita' => $visit->id,
        ], fn ($v) => $v !== null));
    }

    /**
     * Documento público consultado: el QR de e.firma (`/v/…`) o la verificación de un impreso
     * (`/impreso/…`). El código de un ejemplo sembrado se guarda completo; cualquier otro,
     * enmascarado (es la llave de un documento emitido).
     */
    private static function document(Request $request, string $routeName): ?string
    {
        if (str_starts_with($routeName, 'verify.')) {
            $token = (string) $request->route('token');
            $rest = substr($request->path(), strlen('v/'.$token));
            $shown = str_starts_with($token, SigningDemo::EXAMPLE_TOKEN_PREFIX) ? $token : substr($token, 0, 6).'…';

            return mb_substr('/v/'.$shown.$rest, 0, 120);
        }

        if ($routeName === 'prints.verify') {
            return '/impreso/'.substr((string) $request->route('code'), 0, 4).'…';
        }

        return null;
    }

    /** Página vista: respuesta 2xx que no es una recarga parcial de Inertia ni una llamada de datos. */
    private static function isPage(Request $request, Response $response): bool
    {
        if (! $response->isSuccessful() || $response->getStatusCode() === 204) {
            return false;
        }

        if ($request->header('X-Inertia')) {
            return ! $request->hasHeader('X-Inertia-Partial-Component');
        }

        return ! $request->ajax() && ! $request->expectsJson();
    }

    private static function isPrefetch(Request $request): bool
    {
        return str_contains(strtolower($request->header('Purpose', '').$request->header('Sec-Purpose', '')), 'prefetch');
    }

    /** Agrega sin repetir, conservando el orden de la primera vez, con tope. */
    private static function append(?array $list, ?string $value, int $max): array
    {
        $list = $list ?? [];
        if ($value === null || in_array($value, $list, true) || count($list) >= $max) {
            return $list;
        }
        $list[] = $value;

        return $list;
    }
}
