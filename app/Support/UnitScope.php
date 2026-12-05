<?php

namespace App\Support;

use Illuminate\Support\Facades\Auth;

/**
 * Candado de UNIDAD para las escrituras (revisión de seguridad 2026-11-25).
 *
 * Las pantallas de Inventario, CEYE, camas y compras ya LISTAN por la unidad de quien opera
 * (`User::scopedBranch()`), pero las escrituras tomaban la unidad (o el registro) tal como
 * llegaba en la petición: una persona de una unidad daba entradas de almacén, recibía órdenes
 * de compra o cerraba cargas de esterilización de otra cambiando un número. Aquí se comprueba
 * con la MISMA fuente única del alcance: quien ve todas las unidades pasa; quien no, solo en
 * la suya (y sin unidad asignada, en ninguna).
 */
final class UnitScope
{
    /** 403 si la unidad no está en el alcance del usuario autenticado. Null = registro sin unidad (compartido). */
    public static function autorizar(int|string|null $branchId, string $mensaje = 'Ese registro es de otra unidad.'): void
    {
        if ($branchId === null || $branchId === '') {
            return;
        }

        $alcance = Auth::user()?->scopedBranch(null);
        abort_unless($alcance === null || $alcance === (int) $branchId, 403, $mensaje);
    }
}
