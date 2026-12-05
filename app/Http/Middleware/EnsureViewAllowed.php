<?php

namespace App\Http\Middleware;

use App\Support\ViewAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuerza en backend el control de vistas por usuario/rol: si la vista está apagada para el
 * usuario (override, plantilla de rol o flag global), la ruta devuelve 404. Uso: `view:menu.agenda`.
 * Se monta SOBRE los Gates por rol (defensa en profundidad).
 *
 * Admite VARIAS llaves — `view:proc.laboratorios,menu.worklist` — para los endpoints que exponen
 * DOS pantallas distintas: basta con que el usuario vea UNA de ellas. Con una sola llave el
 * comportamiento es idéntico al anterior (las 16 rutas que ya lo usaban no cambian).
 */
class EnsureViewAllowed
{
    public function handle(Request $request, Closure $next, string ...$viewKeys): Response
    {
        foreach ($viewKeys as $key) {
            if (ViewAccess::allows($request->user(), $key)) {
                return $next($request);
            }
        }

        abort(404);
    }
}
