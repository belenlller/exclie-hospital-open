<?php

namespace App\Domain\Personal\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/**
 * CANDADOS DEL KIOSCO PÚBLICO — los tres, en un solo lugar.
 *
 * ── Por qué existe este archivo (y no vive dentro del controlador) ─────────────
 * `/checador` es una ruta SIN sesión que acepta un PIN de 4 dígitos: 10 000
 * combinaciones. En un clon hermano el único freno era un límite por
 * IP (20/60 s), y el auditor midió que eso se agota con paciencia y varias IPs. En
 * el clon hermano se aceptó porque es demo sin PHI; **aquí no**: esta instalación tiene personal
 * REAL y detrás del PIN está su registro de jornada.
 *
 * Tres capas, porque cada una tapa lo que la anterior deja pasar:
 *
 *   1. POR IP — frena el tanteo desde una máquina. Es lo único que traía el clon hermano.
 *      Se evade cambiando de IP, así que por sí sola no basta.
 *
 *   2. POR PIN, con bloqueo CRECIENTE — es el candado que el auditor exigió para
 *      este repo. El contador vive pegado al PIN, no a quien lo teclea: cambiar de
 *      IP ya no reinicia nada. Un PIN concreto atacado se apaga 1, 5, 30 y hasta
 *      120 minutos conforme falla. El acierto lo borra, para que quien de verdad se
 *      equivocó tres veces no arrastre castigo el resto del día.
 *
 *   3. POR UNIDAD — presupuesto de fallos del kiosco entero. Es lo único que estorba
 *      al atacante que ENUMERA (probar 0000, 0001, 0002… desde muchas IPs): ahí cada
 *      PIN falla UNA vez y la capa 2 nunca se entera. Cualquier checada correcta
 *      reinicia el presupuesto, así que el mostrador en uso normal no lo alcanza.
 *
 * ── Lo que este archivo NO puede arreglar ─────────────────────────────────────
 * Un PIN de 4 dígitos es débil por diseño: se teclea de pie, con guantes y con gente
 * detrás. La defensa de fondo NO es esta clase, es que `personal_enabled` nace
 * APAGADO en este repo y solo se enciende a mano el día que se instale el kiosco
 * físico. Con la bandera apagada la ruta no existe (404) y nada de esto corre.
 *
 * Los números viven en `config/jornada.php` para poder apretarlos sin desplegar.
 */
class KioskThrottle
{
    private const PREFIJO = 'checador';

    // ── Capa 1: por IP ────────────────────────────────────────────────────────

    public function ipExcedida(string $ip): bool
    {
        return RateLimiter::tooManyAttempts(
            $this->llaveIp($ip),
            (int) config('jornada.kiosco.ip_intentos', 20),
        );
    }

    public function registrarIntentoIp(string $ip): void
    {
        RateLimiter::hit($this->llaveIp($ip), (int) config('jornada.kiosco.ip_ventana_seg', 60));
    }

    // ── Capa 2: por PIN, con bloqueo creciente ────────────────────────────────

    /** Segundos que le quedan de castigo a ESTE PIN (0 = libre). */
    public function segundosBloqueoPin(string $pin, int $branchId): int
    {
        $hasta = (int) Cache::get($this->llavePin($pin, $branchId).':hasta', 0);

        return max(0, $hasta - now()->getTimestamp());
    }

    // ── Capa 3: por unidad ────────────────────────────────────────────────────

    /** Segundos que le quedan de enfriamiento al kiosco de la unidad (0 = libre). */
    public function segundosEnfriamientoUnidad(int $branchId): int
    {
        $hasta = (int) Cache::get($this->llaveUnidad($branchId).':hasta', 0);

        return max(0, $hasta - now()->getTimestamp());
    }

    // ── Registro del resultado del intento ────────────────────────────────────

    /**
     * PIN no reconocido. Sube el contador del PIN y el de la unidad, y aplica el
     * castigo del tramo alcanzado.
     */
    public function registrarFallo(string $pin, int $branchId): void
    {
        $memoria = (int) config('jornada.kiosco.pin_memoria_min', 360);
        $llave = $this->llavePin($pin, $branchId);

        $fallos = ((int) Cache::get($llave.':n', 0)) + 1;
        Cache::put($llave.':n', $fallos, now()->addMinutes($memoria));

        $castigo = $this->castigoPara($fallos);
        if ($castigo > 0) {
            Cache::put(
                $llave.':hasta',
                now()->addMinutes($castigo)->getTimestamp(),
                now()->addMinutes($castigo),
            );
        }

        $this->registrarFalloDeUnidad($branchId);
    }

    /**
     * Checada buena. Borra el castigo del PIN y reinicia el presupuesto de la unidad:
     * que alguien esté checando de verdad es la mejor señal de que el kiosco está en
     * uso legítimo y no bajo tanteo.
     */
    public function registrarAcierto(string $pin, int $branchId): void
    {
        $llave = $this->llavePin($pin, $branchId);
        Cache::forget($llave.':n');
        Cache::forget($llave.':hasta');
        Cache::forget($this->llaveUnidad($branchId).':n');
    }

    /**
     * Minutos de castigo que corresponden a N fallos: el tramo MÁS ALTO alcanzado.
     * Fuera de tabla (menos fallos que el primer umbral) no hay castigo — equivocarse
     * dos veces al teclear no puede dejar a nadie sin checar.
     */
    private function castigoPara(int $fallos): int
    {
        $minutos = 0;
        foreach ((array) config('jornada.kiosco.pin_bloqueo_por_fallos', []) as $umbral => $mins) {
            if ($fallos >= (int) $umbral) {
                $minutos = max($minutos, (int) $mins);
            }
        }

        return $minutos;
    }

    private function registrarFalloDeUnidad(int $branchId): void
    {
        $llave = $this->llaveUnidad($branchId);
        $ventana = (int) config('jornada.kiosco.unidad_ventana_min', 15);

        $fallos = ((int) Cache::get($llave.':n', 0)) + 1;
        Cache::put($llave.':n', $fallos, now()->addMinutes($ventana));

        if ($fallos >= (int) config('jornada.kiosco.unidad_fallos', 40)) {
            $enfriamiento = (int) config('jornada.kiosco.unidad_enfriamiento_min', 15);
            Cache::put(
                $llave.':hasta',
                now()->addMinutes($enfriamiento)->getTimestamp(),
                now()->addMinutes($enfriamiento),
            );
            // El presupuesto se reinicia junto con el enfriamiento: al reabrir, el
            // kiosco vuelve a tener margen completo para el personal que sí trabaja.
            Cache::forget($llave.':n');
        }
    }

    private function llaveIp(string $ip): string
    {
        return self::PREFIJO.':ip:'.$ip;
    }

    /**
     * El PIN NUNCA se usa en claro como llave de caché, ni con un hash pelón: 10 000
     * combinaciones se invierten en un instante y la caché de producción es una tabla
     * más de la base. Va por HMAC con la llave de la aplicación, que no vive ahí.
     */
    private function llavePin(string $pin, int $branchId): string
    {
        return self::PREFIJO.':pin:'.hash_hmac('sha256', $branchId.'|'.$pin, (string) config('app.key'));
    }

    private function llaveUnidad(int $branchId): string
    {
        return self::PREFIJO.':unidad:'.$branchId;
    }
}
