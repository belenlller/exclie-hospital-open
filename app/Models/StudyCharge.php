<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Renglón de la CUENTA DESGLOSADA de un procedimiento (F2): insumo, medicamento o cargo
 * hospitalario. Descripción, precio (sin IVA) y tasa son SNAPSHOT del momento en que se cargó.
 * No se borra: se anula con motivo. Las altas y anulaciones pasan SOLO por
 * `App\Services\StudyAccountService`, que valida que el estudio no esté pagado y deja bitácora.
 */
class StudyCharge extends Model
{
    public const KINDS = [
        'insumo' => 'Insumos y material',
        'medicamento' => 'Medicamentos',
        'cargo_hospitalario' => 'Cargos hospitalarios',
        'otro' => 'Otros',
    ];

    protected $fillable = [
        'study_id', 'kind', 'material_id', 'hospital_charge_id', 'description', 'quantity',
        'unit_price', 'iva_rate', 'source', 'created_by', 'voided_at', 'voided_by', 'void_reason',
    ];

    protected $casts = [
        'quantity' => 'decimal:2',
        'unit_price' => 'decimal:2',
        'iva_rate' => 'decimal:4',
        'voided_at' => 'datetime',
    ];

    /** Importe sin IVA del renglón. */
    public function amount(): float
    {
        return round((float) $this->quantity * (float) $this->unit_price, 2);
    }

    public function scopeVigentes(Builder $query): Builder
    {
        return $query->whereNull('voided_at');
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class);
    }

    public function hospitalCharge(): BelongsTo
    {
        return $this->belongsTo(HospitalCharge::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
