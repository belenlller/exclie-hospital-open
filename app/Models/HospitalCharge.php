<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Cargo hospitalario (uso de sala, monitoreo, hospitalización, bultos…): lo que la cuenta
 * cobra y no es insumo. Catálogo editable desde Catálogos; `price` es SIN IVA y `iva_rate`
 * es la tasa del cargo (por definir con la clínica, nace en 16 %).
 */
class HospitalCharge extends Model
{
    protected $fillable = ['name', 'price', 'iva_rate', 'notes', 'active', 'retired_at', 'sort'];

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'iva_rate' => 'decimal:4',
            'active' => 'boolean',
            'retired_at' => 'datetime',
            'sort' => 'integer',
        ];
    }

    /** Servicios cuya plantilla incluye este cargo. */
    public function studyTypes(): BelongsToMany
    {
        return $this->belongsToMany(StudyType::class, 'study_type_hospital_charges')
            ->withPivot('quantity')
            ->withTimestamps();
    }

    /** Solo lo que se ofrece en capturas nuevas (lo retirado sigue vivo en el histórico). */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('active', true)->whereNull('retired_at');
    }
}
