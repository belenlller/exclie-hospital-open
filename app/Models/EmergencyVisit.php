<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Visita de URGENCIAS (B8): llegada → triage 5 niveles (colores tipo
 * Manchester/Triage MX) → atención → alta u hospitalización (conversión a
 * Study + cama, reusando el flujo existente del HIS). El descriptor del nivel
 * (etiqueta/color/tiempo objetivo) se pinta en el BACKEND (§6): Vue no duplica
 * el mapa clínico.
 */
class EmergencyVisit extends Model
{
    /** Niveles de triage: etiqueta, color y tiempo objetivo de atención. */
    public const TRIAGE = [
        1 => ['label' => 'Rojo · Resucitación', 'color' => 'rose', 'target' => 'Atención inmediata'],
        2 => ['label' => 'Naranja · Emergencia', 'color' => 'orange', 'target' => '≤ 10 minutos'],
        3 => ['label' => 'Amarillo · Urgencia', 'color' => 'amber', 'target' => '≤ 60 minutos'],
        4 => ['label' => 'Verde · Menos urgente', 'color' => 'emerald', 'target' => '≤ 2 horas'],
        5 => ['label' => 'Azul · No urgente', 'color' => 'sky', 'target' => '≤ 4 horas'],
    ];

    public const STATUSES = [
        'espera' => 'En espera',
        'atencion' => 'En atención',
        'observacion' => 'Observación',
        'ingreso' => 'Hospitalizado',
        'alta' => 'Alta',
    ];

    protected $fillable = [
        'patient_id', 'branch_id', 'arrived_at', 'chief_complaint',
        'triage_level', 'triage_at', 'triage_by',
        'vital_ta', 'vital_fc', 'vital_fr', 'vital_temp', 'vital_spo2',
        'status', 'attended_by', 'attention_started_at', 'discharged_at',
        'study_id', 'notes',
    ];

    protected $casts = [
        'arrived_at' => 'datetime',
        'triage_at' => 'datetime',
        'attention_started_at' => 'datetime',
        'discharged_at' => 'datetime',
        'triage_level' => 'integer',
        'vital_temp' => 'decimal:1',
    ];

    // Descriptores pintados server-side para la UI y el impreso.
    protected $appends = ['triage_info', 'status_label'];

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function triageBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'triage_by');
    }

    public function attendedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'attended_by');
    }

    public function getTriageInfoAttribute(): ?array
    {
        return $this->triage_level !== null
            ? array_merge(['level' => $this->triage_level], self::TRIAGE[$this->triage_level] ?? [])
            : null;
    }

    public function getStatusLabelAttribute(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }
}
