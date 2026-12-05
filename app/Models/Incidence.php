<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Ausencia justificada en un rango de fechas. MANDA sobre la falta al calcular el día. */
class Incidence extends Model
{
    protected $fillable = ['employee_id', 'type_id', 'desde', 'hasta', 'folio', 'notas', 'created_by'];

    protected function casts(): array
    {
        return ['desde' => 'date', 'hasta' => 'date'];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function type(): BelongsTo
    {
        return $this->belongsTo(IncidenceType::class, 'type_id');
    }

    /**
     * Incidencia que cubre una fecha dada.
     *
     * `whereDate` y no `where`: el cast `date` guarda "2026-08-24 00:00:00" y comparar
     * en crudo falla justo en los BORDES del rango —el primer y el último día de unas
     * vacaciones saldrían como falta—.
     */
    public function scopeCubre($query, string $fecha)
    {
        return $query->whereDate('desde', '<=', $fecha)->whereDate('hasta', '>=', $fecha);
    }
}
