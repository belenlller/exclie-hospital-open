<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Checada CRUDA. Append-only: la verdad de la asistencia son estos renglones y
 * `attendance_days` se recalcula desde ellos.
 *
 * Corregir NUNCA edita un evento: se inserta uno `manual` con motivo y AuditLog. Un
 * registro que se puede editar sin rastro no prueba nada ante una inspección.
 */
class AttendanceEvent extends Model
{
    public const DIRECCIONES = ['in', 'out', 'unknown'];

    public const FUENTES = ['kiosk', 'adms', 'csv', 'manual'];

    protected $fillable = [
        'employee_id', 'device_id', 'branch_id', 'occurred_at', 'direction',
        'source', 'event_uid', 'external_id', 'motivo', 'raw', 'created_by',
    ];

    protected function casts(): array
    {
        return ['occurred_at' => 'datetime', 'raw' => 'array'];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(AttendanceDevice::class, 'device_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** Evento que llegó con un id de aparato que aún no está mapeado a nadie. */
    public function scopeHuerfanos($query)
    {
        return $query->whereNull('employee_id');
    }
}
