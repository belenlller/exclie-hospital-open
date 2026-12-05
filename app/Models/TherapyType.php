<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Tipo de terapia de rehabilitación (catálogo editable desde Catálogos).
 *
 * Qué terapias ofrece la casa es DATO del cliente, no código: por eso es catálogo y no un
 * enum. Un enum obligaría a tocar código —y desplegar— cada vez que el consultorio agregue
 * una técnica nueva.
 */
class TherapyType extends Model
{
    protected $fillable = ['name', 'description', 'default_minutes', 'sort', 'active', 'retired_at'];

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'default_minutes' => 'integer',
            'sort' => 'integer',
            'retired_at' => 'datetime',
        ];
    }

    public function sessions(): HasMany
    {
        return $this->hasMany(TherapySession::class);
    }

    /** Solo lo que se ofrece en capturas nuevas (lo retirado sigue vivo en el histórico). */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('active', true)->whereNull('retired_at');
    }
}
