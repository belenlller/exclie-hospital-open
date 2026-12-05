<?php

namespace App\Http\Middleware;

use App\Models\AuditLog;
use App\Support\ClinicMode;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Cierra las sesiones de las cuentas de DEMOSTRACIÓN cuando la clínica ya tiene datos reales.
 *
 * M-019 hizo que esas cuentas dejaran de autenticar en `AuthController::login()`. Pero eso
 * solo vigila la puerta de entrada: quien ya estaba dentro —una pestaña abierta, o la cookie
 * «recordarme» de `admin@his.test`, cuya contraseña viaja en el bundle público del login—
 * seguía trabajando con PHI real después de encender el interruptor. Esta es la otra mitad:
 * en cada petición, si la cuenta es de demostración y la base es real, se cierra la sesión.
 */
class CloseDemoSessionsWhenLive
{
    public function handle(Request $request, Closure $next): Response
    {
        $usuario = $request->user();

        if ($usuario?->is_demo && ClinicMode::esReal()) {
            AuditLog::create([
                'user_id' => $usuario->id,
                'action' => 'SESSION_CLOSED_DEMO_ACCOUNT',
                'description' => 'Se cerró la sesión de una cuenta de demostración en una base con datos reales: '.$usuario->email,
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            if ($request->expectsJson()) {
                abort(401);
            }

            return redirect('/login')->withErrors([
                'email' => 'Esta cuenta era de demostración y quedó cerrada al pasar el sistema a uso real. Pida su cuenta al administrador.',
            ]);
        }

        return $next($request);
    }
}
