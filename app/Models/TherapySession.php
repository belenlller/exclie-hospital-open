<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Sesión de terapia de rehabilitación, colgada del PROCEDIMIENTO de la paciente.
 *
 * No existe una sesión sin expediente: la paciente de rehabilitación es la misma paciente
 * post-quirúrgica (decisión de producto, 2026-08-28), y por eso `study_id` es obligatorio.
 *
 * CITADA ≠ ASISTIÓ. `scheduled_at` es la cita; `attended_at` es la asistencia. El reporte
 * semanal cuenta lo segundo, y por eso son dos columnas y no un booleano con fecha implícita.
 */
class TherapySession extends Model
{
    protected $fillable = [
        'study_id', 'patient_id', 'therapy_type_id', 'session_number',
        'scheduled_at', 'attended_at', 'notes', 'therapist_user_id', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'scheduled_at' => 'datetime',
            'attended_at' => 'datetime',
            'session_number' => 'integer',
        ];
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function therapyType(): BelongsTo
    {
        return $this->belongsTo(TherapyType::class);
    }

    public function therapist(): BelongsTo
    {
        return $this->belongsTo(User::class, 'therapist_user_id');
    }

    /**
     * Sesiones del rango, con `whereDate` en LOS DOS extremos.
     *
     * `whereBetween` sobre un DATETIME deja fuera todo lo del último día después de las
     * 00:00: una sesión de las 10 a.m. del viernes desaparecería del reporte de la semana
     * que termina ese viernes. Es el error que la casa ya pagó una vez.
     */
    public function scopeInRange(Builder $query, string $from, string $to): Builder
    {
        return $query->whereDate('scheduled_at', '>=', $from)
            ->whereDate('scheduled_at', '<=', $to);
    }

    /** Solo las que realmente se dieron. */
    public function scopeAttended(Builder $query): Builder
    {
        return $query->whereNotNull('attended_at');
    }
}
