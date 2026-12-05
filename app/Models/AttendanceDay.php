<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Día DERIVADO de los eventos. Se puede borrar entero y reconstruir; nada escribe
 * aquí a mano. Si esta tabla y `attendance_events` discrepan, mandan los EVENTOS.
 */
class AttendanceDay extends Model
{
    public const STATUS = ['ok', 'retardo', 'falta', 'incompleto', 'incidencia', 'descanso', 'pendiente', 'presente'];

    protected $fillable = [
        'employee_id', 'branch_id', 'fecha', 'entrada', 'salida',
        'minutos_trabajados', 'minutos_extra', 'retardo_min', 'status',
        'incidence_id', 'calculated_at',
    ];

    protected function casts(): array
    {
        return [
            'fecha' => 'date',
            'entrada' => 'datetime',
            'salida' => 'datetime',
            'calculated_at' => 'datetime',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function incidence(): BelongsTo
    {
        return $this->belongsTo(Incidence::class);
    }
}
