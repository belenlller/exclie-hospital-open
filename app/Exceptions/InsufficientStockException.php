<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Se pidió consumir más de lo que hay en el almacén de la unidad.
 *
 * Existe para que el rechazo sea EXPLÍCITO. La conducta anterior era recortar en
 * silencio (`max(0, …)`): el usuario veía «guardado», el almacén se quedaba en
 * cero y al corregir la línea el sistema devolvía más piezas de las que habían
 * salido. Un error que no se dice se convierte en existencias inventadas.
 *
 * Lleva el detalle por renglón (producto, pedido, disponible) para que el
 * mensaje diga qué falta y cuánto hay, no solo que «algo» falló.
 */
class InsufficientStockException extends RuntimeException
{
    /**
     * @param  array<int, array{material_id: int, name: string, requested: float, available: float}>  $faltantes
     */
    public function __construct(public readonly array $faltantes)
    {
        parent::__construct(self::redactar($faltantes));
    }

    /** @param array<int, array{name: string, requested: float, available: float}> $faltantes */
    private static function redactar(array $faltantes): string
    {
        $detalle = collect($faltantes)
            ->map(fn ($f) => sprintf(
                '%s (se piden %s, hay %s)',
                $f['name'],
                rtrim(rtrim(number_format($f['requested'], 2, '.', ''), '0'), '.'),
                rtrim(rtrim(number_format($f['available'], 2, '.', ''), '0'), '.'),
            ))
            ->implode('; ');

        return 'No hay existencia suficiente para registrar el consumo: ' . $detalle
            . '. Registre primero la entrada de stock o corrija la cantidad; no se guardó nada.';
    }
}
