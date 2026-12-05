<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Interconsulta: solicitud de valoración por otra especialidad sobre un
 * episodio. La respuesta es una ClinicalNote tipo 'interconsulta' finalizada
 * (NOM-004); aquí viven el ciclo, la prioridad y los tiempos.
 */
class Interconsultation extends Model
{
    public const STATUSES = [
        'solicitada' => 'Solicitada',
        'en_atencion' => 'En atención',
        'respondida' => 'Respondida',
        'cancelada' => 'Cancelada',
    ];

    public const PRIORITIES = [
        'ordinaria' => 'Ordinaria',
        'urgente' => 'Urgente',
    ];

    public const OPEN_STATUSES = ['solicitada', 'en_atencion'];

    protected $fillable = [
        'study_id', 'patient_id', 'specialty', 'priority', 'status', 'reason',
        'summary', 'requested_by', 'assigned_to', 'response_note_id',
        'requested_at', 'attended_at', 'responded_at', 'cancel_reason',
    ];

    protected function casts(): array
    {
        return [
            'requested_at' => 'datetime',
            'attended_at' => 'datetime',
            'responded_at' => 'datetime',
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

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function assignedTo(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function responseNote(): BelongsTo
    {
        return $this->belongsTo(ClinicalNote::class, 'response_note_id');
    }

    public function scopeOpen(Builder $q): Builder
    {
        return $q->whereIn('status', self::OPEN_STATUSES);
    }

    public function getFolioAttribute(): string
    {
        return 'ITC-' . str_pad((string) $this->id, 5, '0', STR_PAD_LEFT);
    }

    public function getStatusLabelAttribute(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    public function getPriorityLabelAttribute(): string
    {
        return self::PRIORITIES[$this->priority] ?? $this->priority;
    }

    /** Horas desde la solicitud hasta la respuesta (o hasta ahora si sigue abierta). */
    public function getElapsedHoursAttribute(): float
    {
        $until = $this->responded_at ?? (in_array($this->status, self::OPEN_STATUSES, true) ? now() : null);

        return $until ? round($this->requested_at->diffInMinutes($until) / 60, 1) : 0.0;
    }
}
