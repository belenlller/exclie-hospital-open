<?php

namespace App\Support;

use App\Models\AccessProfile;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\Mime\Address;

/**
 * Lo que una cuenta de DEMOSTRACIÓN puede sacar del sistema (revisión de seguridad 2026-11-23, A3).
 *
 * Con los accesos rápidos encendidos, cualquiera en internet entra a la demo como Administrador o
 * Admisión. Dentro solo hay datos ficticios, pero dos cosas salen: el correo (reenviar un CFDI
 * aceptaba cualquier destinatario, y desde la cuenta de facturación de la casa) y las llamadas a
 * la IA, que se pagan. Aquí se acotan con el mismo patrón que el modo demo de la e.firma: solo
 * cuentas `is_demo`, solo con la base en demostración (ClinicMode). Una cuenta real, o cualquier
 * cuenta con `clinic_live` encendido, no pasa por aquí.
 *
 * Los límites viven en `config/demo.php` (variables `DEMO_MAIL_ALLOWED`, `DEMO_AI_PER_IP_HOUR`,
 * `DEMO_AI_PER_DAY`).
 */
final class DemoOutbound
{
    /** ¿Esta persona está usando una cuenta de demostración en una base de demostración? */
    public static function aplica(?User $user): bool
    {
        return (bool) $user?->is_demo && ClinicMode::esDemostracion();
    }

    /**
     * Lo que una cuenta de DEMOSTRACIÓN no hace con las cuentas de la casa (revisión 2026-11-25).
     *
     * El acceso rápido «Administrador» lo abre cualquiera en internet. Con él, Configuración →
     * Usuarios dejaba dar de alta cuentas NO demo (que siguen entrando cuando los accesos se
     * cierran y no pasan por los cupos de correo e IA de esta clase), ponerle contraseña a
     * cualquiera —la propia incluida, que es justo lo que no debe cambiar— o mover de perfil y
     * de permisos la cuenta real del administrador. Dentro de la demo se puede seguir
     * ajustando lo que es de la demo: otra cuenta `is_demo`, sin tocar su contraseña.
     *
     * Devuelve el mensaje del rechazo, o null si se permite.
     */
    public static function bloqueoDeCuentas(?User $actor, mixed $destinoId, bool $poneContrasena, ?string $nuevoCorreo = null): ?string
    {
        if (! self::aplica($actor)) {
            return null;
        }
        if ($destinoId === null || $destinoId === '') {
            return 'Las cuentas de demostración no dan de alta usuarios.';
        }
        if ($poneContrasena) {
            return 'Las cuentas de demostración no cambian contraseñas.';
        }
        $destino = User::find((int) $destinoId);
        if (! $destino?->is_demo) {
            return 'Las cuentas de demostración solo ajustan otras cuentas de demostración.';
        }
        // El correo de una cuenta demo es el que abre su acceso rápido (mismo criterio que
        // `SettingsController::updateProfile`).
        if ($nuevoCorreo !== null && mb_strtolower(trim($nuevoCorreo)) !== mb_strtolower((string) $destino->email)) {
            return 'Las cuentas de demostración no cambian el correo de otra cuenta de demostración.';
        }

        return null;
    }

    /**
     * Perfiles de acceso que una cuenta de DEMOSTRACIÓN no cambia (revisión 2026-11-25, D1).
     *
     * Con el acceso rápido «Administrador», Perfiles de acceso dejaba cambiar capacidades,
     * desactivar o borrar el perfil con el que entran las cuentas de la casa: quitarle todo al
     * perfil «Médico» dejaba sin sistema a cada médico real con ese perfil. Dentro de la demo se
     * sigue pudiendo armar y ajustar un perfil PROPIO (no de fábrica y usado solo por cuentas
     * demo); los siete de fábrica y los que usa una cuenta real no se tocan.
     *
     * Devuelve el mensaje del rechazo, o null si se permite.
     */
    public static function bloqueoDePerfil(?User $actor, AccessProfile $perfil): ?string
    {
        if (! self::aplica($actor)) {
            return null;
        }
        if ($perfil->is_system) {
            return 'Las cuentas de demostración no cambian los perfiles de fábrica. Cree un perfil nuevo para probar.';
        }
        if ($perfil->users()->where('is_demo', false)->exists()) {
            return 'Las cuentas de demostración no cambian un perfil que usan cuentas de la casa.';
        }

        return null;
    }

    /**
     * Ajustes de TODA la casa que una cuenta de DEMOSTRACIÓN no cambia (revisión 2026-11-25, D2):
     * plantillas de permisos por rol y tablero por rol (los heredan las cuentas reales de ese
     * rol), los documentos de la empresa (constancia fiscal, cuenta bancaria, licencias: pueden
     * ser reales y borrarlos borra el archivo) y declarar «datos reales» (no tiene vuelta atrás
     * desde la pantalla y apaga la demo para todos).
     *
     * Devuelve el mensaje del rechazo, o null si se permite.
     */
    public static function bloqueoDeConfiguracion(?User $actor, string $que): ?string
    {
        return self::aplica($actor)
            ? "En la demostración, las cuentas de prueba no cambian {$que}."
            : null;
    }

    /** ¿Una cuenta de demostración puede mandar correo a esta dirección? (lista `DEMO_MAIL_ALLOWED`). */
    public static function correoPermitido(string $email): bool
    {
        $email = mb_strtolower(trim($email));
        $arroba = strrpos($email, '@');
        if ($arroba === false) {
            return false;
        }
        $dominio = substr($email, $arroba + 1);

        foreach ((array) config('demo.mail_allowed', []) as $permitido) {
            $permitido = ltrim(mb_strtolower(trim((string) $permitido)), '@');
            if ($permitido !== '' && ($permitido === $email || $permitido === $dominio)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Red de seguridad para TODO correo que se dispare durante la petición de una cuenta de
     * demostración (CFDI, resultados, órdenes de compra): si algún destinatario no está en la
     * lista permitida, el correo no sale y queda asiento en la bitácora. Devolver false cancela
     * el envío (contrato de `MessageSending` en Laravel).
     */
    public static function contenerCorreo(MessageSending $event): ?bool
    {
        $usuario = Auth::guard('web')->user();
        if (! $usuario instanceof User || ! self::aplica($usuario)) {
            return null;
        }

        $mensaje = $event->message;
        $destinos = array_map(
            fn (Address $a) => $a->getAddress(),
            array_merge($mensaje->getTo(), $mensaje->getCc(), $mensaje->getBcc()),
        );
        $fuera = array_values(array_filter($destinos, fn (string $d) => ! self::correoPermitido($d)));
        if ($fuera === []) {
            return null;
        }

        $dominios = array_values(array_unique(array_map(fn (string $d) => substr($d, (int) strrpos($d, '@') + 1), $fuera)));
        AuditLog::create([
            'user_id' => $usuario->id,
            'action' => 'DEMO_MAIL_BLOCKED',
            'description' => 'Correo no enviado: la cuenta de demostración no puede escribir a '.implode(', ', $dominios).'.',
            'ip_address' => request()?->ip(),
            'user_agent' => request()?->userAgent(),
        ]);

        return false;
    }

    /**
     * Cupo de llamadas a la IA de las cuentas de demostración: por IP y hora, y para toda la
     * demo por día. Devuelve el mensaje para la pantalla si ya se agotó; si no, cuenta la llamada
     * y devuelve null.
     */
    public static function consumirIa(Request $request): ?string
    {
        $porIp = 'demo-ia:ip:'.sha1((string) $request->ip());
        $porDia = 'demo-ia:dia:'.now()->toDateString();
        $limiteIp = (int) config('demo.ai_per_ip_hour', 20);
        $limiteDia = (int) config('demo.ai_per_day', 150);

        // Con límite 0 `tooManyAttempts` todavía deja pasar la primera llamada: se corta antes.
        if ($limiteIp <= 0 || $limiteDia <= 0
            || RateLimiter::tooManyAttempts($porIp, $limiteIp) || RateLimiter::tooManyAttempts($porDia, $limiteDia)) {
            return 'En la demostración las funciones de inteligencia artificial tienen un cupo limitado y ya se agotó. Intente más tarde.';
        }

        RateLimiter::hit($porIp, 3600);
        RateLimiter::hit($porDia, 86400);

        return null;
    }
}
