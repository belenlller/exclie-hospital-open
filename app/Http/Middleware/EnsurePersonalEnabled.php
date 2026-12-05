<?php

namespace App\Http\Middleware;

use App\Models\Setting;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuerza en backend el feature flag `personal_enabled`: con el módulo de Personal
 * apagado, sus rutas devuelven 404 aunque se escriban a mano. Ocultar el ítem del
 * menú no es un candado — y aquí detrás hay datos laborales de terceros (NSS, CURP,
 * incapacidades) y una ruta PÚBLICA (el kiosco).
 *
 * ⚠️ Este es el candado que decide si `/checador` existe. En este repo la bandera
 * nace APAGADA y NINGÚN seeder la enciende: se prende a mano desde Configuración el
 * día que se instale el kiosco en el mostrador. (En un clon hermano el seeder
 * la prendía y el kiosco quedó público en producción; ahí es demo sin PHI, aquí no.)
 */
class EnsurePersonalEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless((bool) Setting::get('personal_enabled', false), 404);

        return $next($request);
    }
}
