<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * LÍMITE DE INTENTOS DEL LOGIN DEL PERSONAL (`POST /login`).
 *
 * ── Por qué existe ────────────────────────────────────────────────────────────
 * Era la única ruta pública que recibe una credencial sin ningún freno: el kiosco
 * (`KioskThrottle`), el portal, el registro y la recuperación de contraseña ya lo
 * tenían. Detrás del login está el expediente con PHI, y las cuentas de demostración
 * tienen una contraseña que ya estuvo publicada. Sin límite, adivinar
 * contraseñas solo cuesta tiempo de CPU del servidor.
 *
 * Dos capas, contadas SOLO con intentos fallidos (entrar bien no consume nada):
 *
 *   1. POR CORREO + IP, con bloqueo CRECIENTE — frena a quien insiste con una cuenta
 *      desde una máquina: 1, 5 y hasta 15 minutos conforme falla. El acierto lo borra,
 *      así quien se equivocó tres veces no arrastra castigo. La llave lleva la IP a
 *      propósito: si fuera solo el correo, cualquiera podría dejar fuera al
 *      administrador con cinco intentos malos desde su casa.
 *
 *   2. POR IP — presupuesto de fallos de una máquina con CUALQUIER correo. Es lo único
 *      que estorba al que rocía una contraseña conocida sobre muchas cuentas: ahí cada
 *      correo falla una vez y la capa 1 no se entera. El acierto NO lo reinicia: la
 *      contraseña de las cuentas demo es pública, y con ella se podría reiniciar el
 *      contador a voluntad.
 *
 * ── Lo que esta clase NO puede arreglar ───────────────────────────────────────
 * Un ataque repartido entre muchas IPs contra una sola cuenta. Taparlo exige un
 * candado por cuenta sin IP, y ese candado es justo el que permite dejar fuera a
 * cualquiera; se prefirió no tenerlo. La defensa de fondo son contraseñas que no
 * estén publicadas (D-HIS-ACCESOS / `clinic_live`).
 *
 * La IP es `$request->ip()`, que detrás del nginx frontal resuelve la del cliente
 * (`trustProxies(at: '*')` en `bootstrap/app.php`). Los números viven en
 * `config/auth.php` (`login_throttle`) para poder apretarlos sin tocar código.
 *
 * Porte del HIS base hecho en la revisión
 * de seguridad del 23-nov-2026: en este clon `POST /login` no tenía ningún freno.
 */
class LoginThrottle
{
    /**
     * Cada puerta lleva su propio juego de contadores: el login del personal (`login`) y el del
     * portal del paciente (`portal`, revisión 2026-11-25). Fallar en una no castiga la otra y los
     * números (`config/auth.php`) son los mismos.
     */
    public function __construct(private readonly string $prefijo = 'login') {}

    /** Límite del login del portal del paciente (`POST /portal/entrar`): correo + IP, como el del personal. */
    public static function portal(): self
    {
        return new self('portal');
    }

    /** Segundos que faltan para que este correo, desde esta IP, pueda volver a intentar (0 = libre). */
    public function segundosDeEspera(string $email, string $ip): int
    {
        $hasta = max(
            (int) Cache::get($this->llaveCorreo($email, $ip).':hasta', 0),
            (int) Cache::get($this->llaveIp($ip).':hasta', 0),
        );

        return max(0, $hasta - now()->getTimestamp());
    }

    /**
     * Intento fallido. Sube los dos contadores y aplica el castigo que corresponda.
     *
     * @return string|null Descripción del bloqueo que ESTE fallo acaba de abrir (para la
     *                     bitácora), o null si no abrió ninguno.
     */
    public function registrarFallo(string $email, string $ip): ?string
    {
        $bloqueos = array_filter([
            $this->falloPorCorreo($email, $ip),
            $this->falloPorIp($ip),
        ]);

        return $bloqueos ? implode(' ', $bloqueos) : null;
    }

    /** Entró bien: se borra el castigo de ESTE correo desde ESTA IP. El de la IP se queda. */
    public function registrarAcierto(string $email, string $ip): void
    {
        $llave = $this->llaveCorreo($email, $ip);
        Cache::forget($llave.':n');
        Cache::forget($llave.':hasta');
    }

    /** Mensaje para el formulario. Es el mismo exista o no la cuenta: no revela correos. */
    public static function mensaje(int $segundos): string
    {
        $minutos = max(1, (int) ceil($segundos / 60));

        return 'Demasiados intentos fallidos. Espere '.$minutos.' '.($minutos === 1 ? 'minuto' : 'minutos')
            .' y vuelva a intentar.';
    }

    private function falloPorCorreo(string $email, string $ip): ?string
    {
        $llave = $this->llaveCorreo($email, $ip);
        $memoria = (int) config('auth.login_throttle.correo_memoria_min', 60);

        $fallos = ((int) Cache::get($llave.':n', 0)) + 1;
        Cache::put($llave.':n', $fallos, now()->addMinutes($memoria));

        $castigo = $this->castigoPara($fallos);
        if ($castigo === 0) {
            return null;
        }

        Cache::put($llave.':hasta', now()->addMinutes($castigo)->getTimestamp(), now()->addMinutes($castigo));

        return "Correo bloqueado {$castigo} min desde esta IP tras {$fallos} fallos.";
    }

    private function falloPorIp(string $ip): ?string
    {
        $llave = $this->llaveIp($ip);
        $ventana = (int) config('auth.login_throttle.ip_ventana_min', 10);

        $fallos = ((int) Cache::get($llave.':n', 0)) + 1;
        Cache::put($llave.':n', $fallos, now()->addMinutes($ventana));

        if ($fallos < (int) config('auth.login_throttle.ip_fallos', 30)) {
            return null;
        }

        $bloqueo = (int) config('auth.login_throttle.ip_bloqueo_min', 10);
        Cache::put($llave.':hasta', now()->addMinutes($bloqueo)->getTimestamp(), now()->addMinutes($bloqueo));
        // El presupuesto se reinicia junto con el bloqueo: al reabrir, la IP vuelve a tener margen completo.
        Cache::forget($llave.':n');

        return "IP bloqueada {$bloqueo} min tras {$fallos} fallos con distintos correos.";
    }

    /**
     * Minutos de castigo para N fallos: el tramo MÁS ALTO alcanzado. Por debajo del primer
     * umbral no hay castigo — equivocarse dos veces al teclear no puede dejar a nadie fuera.
     */
    private function castigoPara(int $fallos): int
    {
        $minutos = 0;
        foreach ((array) config('auth.login_throttle.correo_bloqueo_por_fallos', []) as $umbral => $mins) {
            if ($fallos >= (int) $umbral) {
                $minutos = max($minutos, (int) $mins);
            }
        }

        return $minutos;
    }

    /**
     * Ni el correo ni la IP van en claro como llave: la caché de producción es una tabla
     * más de la base. HMAC con la llave de la aplicación, igual que el PIN del kiosco.
     */
    private function llaveCorreo(string $email, string $ip): string
    {
        $correo = Str::lower(trim($email));

        return $this->prefijo.':correo:'.hash_hmac('sha256', $correo.'|'.$ip, (string) config('app.key'));
    }

    private function llaveIp(string $ip): string
    {
        return $this->prefijo.':ip:'.hash_hmac('sha256', $ip, (string) config('app.key'));
    }
}
