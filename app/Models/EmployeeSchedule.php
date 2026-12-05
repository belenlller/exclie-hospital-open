<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Asignación de horario CON VIGENCIA. Cambiar de horario abre un renglón nuevo en
 * vez de pisar el anterior: sin historial, recalcular un mes pasado usaría el
 * horario de hoy y el reporte a la autoridad mentiría.
 */
class EmployeeSchedule extends Model
{
    protected $fillable = ['employee_id', 'template_id', 'vigente_desde', 'vigente_hasta'];

    protected function casts(): array
    {
        return ['vigente_desde' => 'date', 'vigente_hasta' => 'date'];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(ScheduleTemplate::class, 'template_id');
    }
}
