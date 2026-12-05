<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Consumo real de un insumo en un estudio/procedimiento (descuenta stock).
 *
 * Dos cantidades que NO son la misma y por eso se guardan aparte:
 *   · `quantity` — lo que dice el expediente que se usó (lo clínico).
 *   · `applied_quantity` — lo que de verdad se descontó de `material_stock`.
 *
 * Coinciden siempre que el consumo entra por la pantalla, porque ahí se rechaza
 * lo que excede la existencia. Difieren cuando una REPARACIÓN aplica una línea
 * vieja que ya no alcanza a cubrirse. Las correcciones se calculan contra
 * `applied_quantity`: es la única forma de devolver exactamente lo que salió.
 * NULL = línea anterior a la columna (se lee como `quantity`).
 */
class StudyMaterialConsumption extends Model
{
    protected $fillable = ['study_id', 'material_id', 'quantity', 'applied_quantity', 'recorded_by'];

    protected $casts = [
        'quantity' => 'decimal:2',
        'applied_quantity' => 'decimal:2',
    ];

    /** Lo que efectivamente se movió del almacén por esta línea. */
    public function appliedQuantity(): float
    {
        return $this->applied_quantity === null
            ? (float) $this->quantity
            : (float) $this->applied_quantity;
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class);
    }
}
