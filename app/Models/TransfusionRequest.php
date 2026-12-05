<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Solicitud de transfusión (B9): indicación clínica ligada a paciente/procedimiento. */
class TransfusionRequest extends Model
{
    public const URGENCIES = [
        'programada' => 'Programada',
        'urgente' => 'Urgente (< 3 h)',
        'inmediata' => 'Inmediata',
    ];

    public const STATUSES = [
        'solicitada' => 'Solicitada',
        'reservada' => 'Unidades reservadas',
        'transfundida' => 'Transfundida',
        'cancelada' => 'Cancelada',
    ];

    protected $fillable = [
        'patient_id', 'study_id', 'component', 'blood_type', 'units_requested',
        'urgency', 'reason', 'status', 'requested_by', 'transfused_at', 'notes',
    ];

    protected $casts = [
        'transfused_at' => 'datetime',
        'units_requested' => 'integer',
    ];

    protected $appends = ['component_label', 'status_label', 'urgency_label'];

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /** Procedimiento del que cuelga la solicitud, si lo tiene (alcance por unidad, M8). */
    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function units(): HasMany
    {
        return $this->hasMany(BloodUnit::class, 'transfusion_request_id');
    }

    public function getComponentLabelAttribute(): string
    {
        return BloodUnit::COMPONENTS[$this->component] ?? $this->component;
    }

    public function getStatusLabelAttribute(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    public function getUrgencyLabelAttribute(): string
    {
        return self::URGENCIES[$this->urgency] ?? $this->urgency;
    }
}
