<?php

namespace App\Models;

use App\Models\Concerns\AppendOnlyClinicalRow;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Indicación médica intrahospitalaria (Hoja de Indicaciones, p. 25).
 *
 * Documento clínico firmado al registrarse: el médico que indica y el texto no cambian
 * nunca. Lo que sí avanza es su ciclo de vida, cada paso con autor y hora: enfermería se da
 * por ENTERADA, la APLICA, y el médico puede SUSPENDERLA con motivo. Suspender no borra: la
 * indicación sigue en la hoja, tachada, con quién y por qué.
 */
class MedicalOrder extends Model
{
    use AppendOnlyClinicalRow;

    public const MUTABLE_AFTER_CREATE = [
        'acknowledged_at', 'acknowledged_by', 'applied_at', 'applied_by', 'application_note',
        'suspended_at', 'suspended_by', 'suspension_reason',
    ];

    protected $fillable = [
        'study_id', 'patient_id', 'ordered_at', 'body', 'ordered_by', 'doctor_name', 'doctor_license',
        'acknowledged_at', 'acknowledged_by', 'applied_at', 'applied_by', 'application_note',
        'suspended_at', 'suspended_by', 'suspension_reason',
    ];

    protected function casts(): array
    {
        return [
            'ordered_at' => 'datetime',
            'acknowledged_at' => 'datetime',
            'applied_at' => 'datetime',
            'suspended_at' => 'datetime',
        ];
    }

    /** Anular no aplica a una indicación: se suspende. */
    public function isVoided(): bool
    {
        return false;
    }

    public function isSuspended(): bool
    {
        return $this->suspended_at !== null;
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function orderer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ordered_by');
    }

    public function acknowledger(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acknowledged_by');
    }

    public function applier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'applied_by');
    }

    public function suspender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'suspended_by');
    }
}
