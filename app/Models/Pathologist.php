<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Médico patólogo (catálogo editable desde Catálogos). Histopatología lo sugiere al capturar;
 * el estudio guarda el NOMBRE, no una llave, para que lo impreso no cambie si se depura.
 */
class Pathologist extends Model
{
    protected $fillable = ['name', 'phone', 'notes', 'active', 'retired_at'];

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'retired_at' => 'datetime',
        ];
    }

    /** Solo lo que se ofrece en capturas nuevas. */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('active', true)->whereNull('retired_at');
    }
}
