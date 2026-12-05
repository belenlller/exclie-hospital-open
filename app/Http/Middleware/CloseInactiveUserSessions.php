<?php

namespace App\Http\Middleware;

use App\Models\AuditLog;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Una cuenta DADA DE BAJA pierde la sesión que tenía abierta (revisión de seguridad
 * 2026-11-23).
 *
 * El login ya no deja entrar a `active = false` (AuthController), pero eso solo vigila la
 * puerta: quien tenía sesión abierta cuando el administrador lo dio de baja seguía
 * navegando, con todos sus permisos, hasta que la sesión venciera sola. Mismo patrón que
 * `CloseDemoSessionsWhenLive`: se cierra en la siguiente petición y queda en la bitácora.
 */
class CloseInactiveUserSessions
{
    public function handle(Request $request, Closure $next): Response
    {
        $usuario = $request->user();

        if ($usuario && $usuario->active === false) {
            AuditLog::create([
                'user_id' => $usuario->id,
                'action' => 'SESSION_CLOSED_INACTIVE_ACCOUNT',
                'description' => 'Se cerró la sesión de una cuenta dada de baja: '.$usuario->email,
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
                'email' => 'Su cuenta está dada de baja. Pida al administrador que la reactive.',
            ]);
        }

        return $next($request);
    }
}
