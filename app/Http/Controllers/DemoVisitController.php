<?php

namespace App\Http\Controllers;

use App\Models\DemoVisit;
use App\Support\ClinicMode;
use App\Support\DemoVisits\DemoVisitTracker;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Panel «Visitas a la demostración» (solo administrador: `can:es-admin` + `view:menu.visitas_demo`).
 * Quién entró a ver la demo, con qué puesto, desde qué dispositivo y qué recorrió.
 */
class DemoVisitController extends Controller
{
    /** Sección (primer tramo de la ruta) → nombre como aparece en el menú. Solo presentación. */
    private const SECTIONS = [
        'login' => 'Inicio de sesión', 'dashboard' => 'Inicio', 'entrenamiento' => 'Entrenamiento',
        'agendas' => 'Agendas', 'agenda-qx' => 'AgendaQX', 'main' => 'Lista de Trabajo',
        'interpretations' => 'Procedimientos', 'studies' => 'Procedimientos', 'patients' => 'Pacientes',
        'urgencias' => 'Urgencias', 'banco-sangre' => 'Banco de Sangre', 'dietas' => 'Dietas',
        'consulta-externa' => 'Consulta Externa', 'interconsultas' => 'Interconsultas', 'catalogs' => 'Catálogos',
        'tarjetas-admin' => 'Tarjetas', 'finances' => 'Finanzas', 'corte' => 'Corte de Caja',
        'facturas' => 'Facturación', 'cotizaciones' => 'Cotizaciones', 'emisores' => 'Config. Facturación',
        'reports' => 'Reportes', 'reportes' => 'Reportes', 'inventory' => 'Inventarios',
        'libro-controlados' => 'Libro de controlados', 'proveedores' => 'Proveedores', 'medicos' => 'Médicos',
        'personal' => 'Personal', 'bitacoras' => 'Bitácoras', 'convenios' => 'Convenios',
        'marketing' => 'Marketing', 'documentoslegales' => 'Doc. Legales', 'arco' => 'Derechos ARCO',
        'ai-credits' => 'Créditos IA', 'perfiles' => 'Perfiles de acceso', 'configuracion' => 'Configuración',
        'registro' => 'Registro público', 'portal' => 'Portal del paciente', 'resultados' => 'Portal de resultados',
        'checador' => 'Checador', 'v' => 'QR de documento firmado', 'impreso' => 'Verificación de impreso',
        'documentos-firmados' => 'Documentos firmados',
    ];

    public function index(Request $request): Response
    {
        // A3 (revisión 2026-11-25): aquí está la IP de las personas REALES que vieron la demo, y el
        // acceso rápido «Administrador» lo abre cualquiera en internet. Se conserva el panel (es como
        // se sabe quién entró), pero a una cuenta de demostración la IP le llega sin su último
        // segmento: alcanza para ver la red de origen, no para identificar a la persona.
        $enmascarar = \App\Support\DemoOutbound::aplica($request->user());
        $visits = DemoVisit::query()
            ->orderByDesc('started_at')
            ->orderByDesc('id')
            ->limit(300)
            ->get();

        // N.ª visita de cada navegador (para ver quién regresa): ids de sus visitas en orden.
        $byVisitor = DemoVisit::whereIn('visitor_id', $visits->pluck('visitor_id')->unique())
            ->orderBy('started_at')->orderBy('id')
            ->get(['id', 'visitor_id'])
            ->groupBy('visitor_id')
            ->map(fn ($rows) => $rows->pluck('id')->flip());

        $visits = $visits->map(fn (DemoVisit $v) => [
                'id' => $v->id,
                'started_at' => $v->started_at->format('d/m/Y H:i'),
                'last_seen_at' => $v->last_seen_at->format('H:i'),
                'minutes' => (int) round($v->started_at->diffInMinutes($v->last_seen_at)),
                'role' => $v->role,
                'roles' => $v->roles ?? [],
                'device' => $v->device,
                'os' => $v->os,
                'browser' => $v->browser,
                'ip' => $enmascarar ? self::ipParcial($v->ip) : $v->ip,
                'pages' => $v->page_count,
                'modules' => array_map(fn ($m) => self::SECTIONS[$m] ?? $m, $v->modules ?? []),
                'documents' => $v->documents ?? [],
                'visitor' => substr($v->visitor_id, 0, 8),
                'visit_number' => ($byVisitor[$v->visitor_id][$v->id] ?? 0) + 1,
                'visitor_total' => count($byVisitor[$v->visitor_id] ?? []),
            ]);

        $week = now()->subDays(7);

        return Inertia::render('DemoVisits', [
            'visits' => $visits,
            'summary' => [
                'today' => DemoVisit::where('started_at', '>=', today())->count(),
                'week' => DemoVisit::where('started_at', '>=', $week)->count(),
                'unique_week' => DemoVisit::where('started_at', '>=', $week)->distinct()->count('visitor_id'),
            ],
            'tracking' => [
                'active' => (bool) config('demo_visits.enabled') && ClinicMode::esDemostracion(),
                'this_browser_excluded' => $request->cookies->has(config('demo_visits.cookies.optout')),
                'retention_days' => (int) config('demo_visits.retention_days'),
                'idle_minutes' => (int) config('demo_visits.idle_minutes'),
            ],
        ]);
    }

    /** Excluye (o vuelve a incluir) ESTE navegador: para que el administrador no se registre a sí mismo. */
    public function thisBrowser(Request $request): RedirectResponse
    {
        $data = $request->validate(['excluir' => ['required', 'boolean']]);
        $name = config('demo_visits.cookies.optout');

        Cookie::queue($data['excluir']
            ? DemoVisitTracker::cookie($name, '1')
            : Cookie::forget($name));

        return back();
    }

    /** IPv4 sin el último octeto (198.51.100.x); IPv6 solo con su prefijo /48. */
    private static function ipParcial(?string $ip): ?string
    {
        if ($ip === null || $ip === '') {
            return $ip;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return preg_replace('/\.\d+$/', '.x', $ip);
        }
        $partes = explode(':', $ip);

        return implode(':', array_slice($partes, 0, 3)).'::x';
    }

}
