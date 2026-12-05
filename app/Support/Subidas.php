<?php

namespace App\Support;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Una sola fuente de verdad para el tamaño de los documentos que se suben (config/subidas.php):
 * el tope de la regla `max:`, el texto de los avisos, las cuotas de las puertas públicas y el
 * piso de disco libre.
 */
final class Subidas
{
    public static function maxMb(): int
    {
        return max(1, (int) config('subidas.max_mb', 1024));
    }

    /** Para la regla `max:` de Laravel, que en archivos cuenta kilobytes. */
    public static function maxKb(): int
    {
        return self::maxMb() * 1024;
    }

    /** «1 GB», «500 MB»: para los avisos y para la pantalla. */
    public static function maxTexto(): string
    {
        $mb = self::maxMb();

        return ($mb >= 1024 && $mb % 1024 === 0) ? ($mb / 1024).' GB' : $mb.' MB';
    }

    /** Mensajes de `file.required` y `file.max` con el tope real. */
    public static function mensajes(string $campo = 'file', string $consejo = 'Reduce la resolución del escaneo o divídelo.'): array
    {
        return [
            "{$campo}.required" => 'No llegó ningún archivo. Si pesa más de '.self::maxTexto().', el navegador o el servidor lo descartan.',
            "{$campo}.uploaded" => 'El archivo no terminó de subir. Si pesa más de '.self::maxTexto().', no se puede recibir; si no, vuelve a intentarlo.',
            "{$campo}.max" => 'El archivo pesa más de '.self::maxTexto().'. '.$consejo,
        ];
    }

    /**
     * ¿Se puede guardar este archivo? Devuelve el motivo del rechazo, o null si cabe.
     *
     * Solo MIRA (no aparta nada): sirve a las pantallas internas. Las puertas públicas usan
     * `reservar()`, que revisa y aparta en un solo paso bajo candado.
     *
     * @param  string|null  $ip  IP de quien sube por una puerta pública; null en pantallas internas.
     * @param  int|null  $bytesPrevios  Lo que ya junta esa solicitud o pre-registro; null si no aplica.
     */
    public static function rechazo(UploadedFile $archivo, ?string $ip = null, ?int $bytesPrevios = null): ?string
    {
        return self::motivo((int) $archivo->getSize(), $ip, $bytesPrevios, null);
    }

    /**
     * Revisa las cuotas y APARTA el espacio en el mismo paso, bajo un candado de la caché
     * (revisión de seguridad 2026-11-25). Antes la cuota se miraba y el archivo se anotaba
     * DESPUÉS de guardarlo: veinte subidas en paralelo de la misma IP, o del mismo
     * pre-registro, veían todas la cuota vacía y pasaban juntas. Ahora la segunda ve lo que
     * apartó la primera aunque aún no termine de guardarse.
     *
     * Aparta: los MB de la IP en la hora, los MB del día de todas las puertas públicas (tope
     * global `mb_por_dia_publico`), los bytes «en vuelo» que todavía no llegan al disco (para
     * el piso de disco libre) y los bytes pendientes de la solicitud (`$solicitud`).
     *
     * Devuelve el motivo del rechazo (string) o la reserva, que el llamador cierra con
     * `confirmar()` si guardó o `cancelar()` si no (devuelve lo apartado).
     */
    public static function reservar(UploadedFile $archivo, ?string $ip, ?int $bytesPrevios = null, ?string $solicitud = null): string|SubidaReservada
    {
        $bytes = (int) $archivo->getSize();

        try {
            return Cache::lock('subidas:reserva', 15)->block(10, function () use ($bytes, $ip, $bytesPrevios, $solicitud) {
                if ($motivo = self::motivo($bytes, $ip, $bytesPrevios, $solicitud)) {
                    return $motivo;
                }

                $mb = self::mbRedondeado($bytes);
                if ($ip !== null) {
                    self::sumar(self::claveIp($ip), $mb, 3600);
                    self::sumar(self::claveDia(), $mb, 2 * 86400);
                }
                self::sumar(self::CLAVE_EN_VUELO, $bytes, 3600);
                if ($solicitud !== null) {
                    self::sumar(self::clavePendiente($solicitud), $bytes, 3600);
                }

                return new SubidaReservada($bytes, $ip, $solicitud, self::claveDia());
            });
        } catch (LockTimeoutException) {
            return 'El servidor está recibiendo otros archivos en este momento. Intenta de nuevo en unos segundos.';
        }
    }

    /** Cierra una reserva: siempre suelta lo «en vuelo» y lo pendiente; si no se guardó, devuelve la cuota. */
    public static function soltar(SubidaReservada $r, bool $guardado): void
    {
        try {
            Cache::lock('subidas:reserva', 15)->block(10, fn () => self::devolver($r, $guardado));
        } catch (LockTimeoutException) {
            // Sin candado se devuelve igual: peor sería dejar la cuota apartada una hora.
            self::devolver($r, $guardado);
        }
    }

    private static function devolver(SubidaReservada $r, bool $guardado): void
    {
        self::sumar(self::CLAVE_EN_VUELO, -$r->bytes, 3600);
        if ($r->solicitud !== null) {
            self::sumar(self::clavePendiente($r->solicitud), -$r->bytes, 3600);
        }
        if (! $guardado && $r->ip !== null) {
            $mb = self::mbRedondeado($r->bytes);
            self::sumar(self::claveIp($r->ip), -$mb, 3600);
            self::sumar($r->claveDia, -$mb, 2 * 86400);
        }
    }

    /** Las cuotas, en un solo lugar. Dentro de `reservar()` corre bajo candado. */
    private static function motivo(int $bytes, ?string $ip, ?int $bytesPrevios, ?string $solicitud): ?string
    {
        if ($motivo = self::sinEspacio($bytes + self::leer(self::CLAVE_EN_VUELO))) {
            return $motivo;
        }

        if ($bytesPrevios !== null) {
            $pendiente = $solicitud !== null ? self::leer(self::clavePendiente($solicitud)) : 0;
            $tope = max(1, (int) config('subidas.mb_por_solicitud', 4096)) * 1024 * 1024;
            if ($bytesPrevios + $pendiente + $bytes > $tope) {
                Log::warning('Subida rechazada: cuota de la solicitud', ['ip' => $ip, 'previos_mb' => intdiv($bytesPrevios + $pendiente, 1048576), 'archivo_mb' => intdiv($bytes, 1048576)]);

                return 'Esta solicitud ya junta '.self::mb($bytesPrevios + $pendiente).' de archivos y el máximo es '.self::mb($tope).'. Reduce los escaneos o lleva el resto a la clínica.';
            }
        }

        if ($ip !== null) {
            $tope = max(1, (int) config('subidas.mb_por_ip_hora', 4096));
            $llevaMb = self::leer(self::claveIp($ip));
            if ($llevaMb + self::mbRedondeado($bytes) > $tope) {
                Log::warning('Subida rechazada: cuota por IP', ['ip' => $ip, 'lleva_mb' => $llevaMb, 'archivo_mb' => intdiv($bytes, 1048576)]);

                return 'Se alcanzó el máximo de archivos que se pueden subir desde esta conexión en una hora. Intenta más tarde.';
            }

            $topeDia = max(1, (int) config('subidas.mb_por_dia_publico', 20480));
            $dia = self::leer(self::claveDia());
            if ($dia + self::mbRedondeado($bytes) > $topeDia) {
                Log::critical('Subida rechazada: tope diario de las puertas públicas', ['lleva_mb' => $dia, 'tope_mb' => $topeDia, 'archivo_mb' => intdiv($bytes, 1048576)]);

                return 'Hoy ya se recibió el máximo de archivos por esta vía. Intenta mañana o lleva tus documentos a la clínica.';
            }
        }

        return null;
    }

    /**
     * Para las pantallas internas (con sesión del personal): revisa el piso de disco, guarda en el
     * disco de adjuntos y, si algo falla, lo dice como error del campo. El disco local no lanza
     * excepción al fallar (throw=false): sin esta revisión la fila quedaría con la ruta vacía.
     */
    public static function guardar(UploadedFile $archivo, string $carpeta, string $campo = 'file'): string
    {
        if ($motivo = self::rechazo($archivo)) {
            throw ValidationException::withMessages([$campo => $motivo]);
        }

        $disco = (string) config('filesystems.uploads_disk', 'local');
        $ruta = $archivo->store($carpeta, $disco);
        if (! $ruta) {
            Log::error('No se pudo guardar un archivo subido', ['disco' => $disco, 'carpeta' => $carpeta]);
            throw ValidationException::withMessages([$campo => 'No se pudo guardar el archivo en el servidor. Intenta de nuevo; si sigue, avisa a sistemas.']);
        }

        return $ruta;
    }

    /** Solo se puede medir en un disco local; en GCS el espacio no es nuestro problema. */
    private static function sinEspacio(int $bytes): ?string
    {
        $nombre = (string) config('filesystems.uploads_disk', 'local');
        if (config("filesystems.disks.{$nombre}.driver") !== 'local') {
            return null;
        }

        try {
            $raiz = Storage::disk($nombre)->path('');
            $libre = @disk_free_space(is_dir($raiz) ? $raiz : dirname($raiz));
        } catch (\Throwable) {
            return null;
        }
        if ($libre === false) {
            return null;
        }

        $piso = max(0, (int) config('subidas.min_libre_gb', 50)) * 1024 ** 3;
        if ($libre - $bytes < $piso) {
            Log::critical('Disco de adjuntos casi lleno: se rechazó una subida', [
                'libre_gb' => round($libre / 1024 ** 3, 1),
                'piso_gb' => (int) config('subidas.min_libre_gb', 50),
                'archivo_mb' => intdiv($bytes, 1048576),
            ]);

            return 'El servidor no tiene espacio para recibir este archivo en este momento. Avisa a la clínica e intenta más tarde.';
        }

        return null;
    }

    private const CLAVE_EN_VUELO = 'subidas:en-vuelo-bytes';

    private static function claveIp(string $ip): string
    {
        return 'subidas-mb:'.$ip;
    }

    /** MB del día (hora de la aplicación) por todas las puertas públicas juntas. */
    private static function claveDia(): string
    {
        return 'subidas-dia-mb:'.now()->toDateString();
    }

    private static function clavePendiente(string $solicitud): string
    {
        return 'subidas-pendiente:'.hash('sha256', $solicitud);
    }

    /** Contador con su vencimiento propio: sumar no alarga la ventana que abrió el primero. */
    private static function leer(string $clave): int
    {
        $v = Cache::get($clave);

        return is_array($v) ? (int) ($v['n'] ?? 0) : 0;
    }

    private static function sumar(string $clave, int $cantidad, int $segundos): void
    {
        $v = Cache::get($clave);
        $hasta = is_array($v) && ($v['hasta'] ?? 0) > now()->getTimestamp() ? (int) $v['hasta'] : now()->getTimestamp() + $segundos;
        $n = max(0, (is_array($v) ? (int) ($v['n'] ?? 0) : 0) + $cantidad);
        Cache::put($clave, ['n' => $n, 'hasta' => $hasta], max(1, $hasta - now()->getTimestamp()));
    }

    /** Al menos 1 MB por archivo, para que mil archivos diminutos también cuenten. */
    private static function mbRedondeado(int $bytes): int
    {
        return max(1, (int) ceil($bytes / 1048576));
    }

    private static function mb(int $bytes): string
    {
        return $bytes >= 1024 ** 3 ? round($bytes / 1024 ** 3, 1).' GB' : (int) ceil($bytes / 1048576).' MB';
    }
}
