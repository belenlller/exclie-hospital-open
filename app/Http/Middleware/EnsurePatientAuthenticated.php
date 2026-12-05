<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/** Rutas privadas del portal del paciente: sin sesión `patient`, a su propio login. */
class EnsurePatientAuthenticated
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! Auth::guard('patient')->check()) {
            if ($request->expectsJson()) {
                return response()->json(['message' => 'Tu sesión terminó. Vuelve a entrar.'], 401);
            }

            return redirect()->guest(route('portal.login'));
        }

        return $next($request);
    }
}
