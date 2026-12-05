<?php

namespace App\Enums;

/**
 * Cómo se consume un producto: la distinción que el inventario no sabía hacer.
 *
 * El inventario cuenta CANTIDADES (`material_stock`), y eso solo funciona con lo
 * fungible: una gasa es intercambiable con cualquier otra. Pero la unidad no tiene
 * «5 pinzas», tiene cinco pinzas concretas, cada una con su cuenta de usos, su paso
 * por CEYE y su propio retiro.
 *
 * El enum decide tres cosas:
 *  1. Qué se rastrea pieza por pieza (`llevaPiezas()`).
 *  2. Qué exige capturar un máximo de usos (`exigeMaximoDeUsos()`).
 *  3. **Cuánto le toca a un procedimiento** (`costoPorUso()`): cobrar un kit
 *     reutilizable completo en cada costeo, como si se tirara, infla el costo de
 *     insumos varias veces. Uno de vida finita cuesta la parte proporcional; uno
 *     indefinido no es insumo, es activo fijo.
 *
 */
enum ReuseType: string
{
    /** Se usa y se acabó: la gasa, la jeringa, el medicamento. */
    case DESECHABLE = 'desechable';

    /** Pasa por CEYE, pero aguanta un número finito de veces. */
    case REUTILIZABLE_LIMITADO = 'reutilizable_limitado';

    /** Pasa por CEYE siempre: pinzas, mango de bisturí, laringoscopio. Activo fijo. */
    case REUTILIZABLE = 'reutilizable';

    public function label(): string
    {
        return match ($this) {
            self::DESECHABLE => 'Desechable (un solo uso)',
            self::REUTILIZABLE_LIMITADO => 'Reutilizable con vida finita',
            self::REUTILIZABLE => 'Reutilizable (sin límite)',
        };
    }

    public function hint(): string
    {
        return match ($this) {
            self::DESECHABLE => 'Se consume y no regresa. Se controla por cantidad.',
            self::REUTILIZABLE_LIMITADO => 'Pasa por CEYE y aguanta un número finito de usos. Cada pieza se registra por separado.',
            self::REUTILIZABLE => 'Pasa por CEYE indefinidamente. Es activo fijo: no suma al costo de insumos del procedimiento.',
        };
    }

    /** ¿Se rastrea pieza por pieza, con su código e historia propia? */
    public function llevaPiezas(): bool
    {
        return $this !== self::DESECHABLE;
    }

    /** ¿Tiene sentido capturar cuántos usos aguanta? Solo en el de vida finita. */
    public function exigeMaximoDeUsos(): bool
    {
        return $this === self::REUTILIZABLE_LIMITADO;
    }

    /**
     * Lo que le toca a UN procedimiento del costo de compra de este producto.
     *
     * Desechable: todo. Limitado: costo ÷ usos máximos. Reutilizable: cero.
     */
    public function costoPorUso(float $costo, ?int $usosMaximos): float
    {
        return match ($this) {
            self::DESECHABLE => round($costo, 2),
            self::REUTILIZABLE => 0.0,
            self::REUTILIZABLE_LIMITADO => $usosMaximos !== null && $usosMaximos > 0
                ? round($costo / $usosMaximos, 2)
                // Sin máximo capturado NO se inventa una vida útil: se cobra completo
                // (el comportamiento anterior) y el hueco se nota en el costeo.
                : round($costo, 2),
        };
    }

    /** Para los selects de pantalla (fuente única: la pantalla no repite reglas). */
    public static function catalog(): array
    {
        return array_map(fn (self $t) => [
            'value' => $t->value,
            'label' => $t->label(),
            'hint' => $t->hint(),
            'lleva_piezas' => $t->llevaPiezas(),
            'exige_maximo' => $t->exigeMaximoDeUsos(),
        ], self::cases());
    }
}
