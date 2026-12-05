<?php

namespace App\Models;

use App\Models\Concerns\Sealable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Hoja de Ingreso/Admisión del procedimiento (NOM-004 + NOM-026).
 * Una por estudio; finalizada = inmutable (NOM-004 §5.11).
 */
class AdmissionRecord extends Model implements Sealable
{
    /**
     * Columnas que entran al sello (DocumentSealService) al finalizar. Fuente ÚNICA: la usan el
     * controlador al sellar y `seals:verify` al comparar el documento guardado con su sello.
     */
    public const SEALED_FIELDS = [
        'study_id', 'patient_id', 'admitted_at', 'admission_type', 'service',
        'responsible_name', 'companion_name', 'rights_card_given', 'privacy_notice_given',
        'admitted_by',
    ];

    /** Payload del sello (contrato Sealable): lo usan el sellado y `seals:verify`. */
    public function sealPayload(): array
    {
        return $this->only(self::SEALED_FIELDS);
    }

    public const ADMISSION_TYPES = [
        'programada' => 'Programada',
        'urgencia' => 'Urgencia',
    ];

    protected $fillable = [
        'study_id', 'patient_id', 'admitted_at', 'admission_type', 'service',
        'referring_doctor', 'responsible_name', 'responsible_relationship', 'responsible_phone', 'responsible_address',
        'companion_name', 'companion_phone', 'emergency_contact_name', 'emergency_contact_phone',
        'belongings', 'observations', 'rights_card_given', 'privacy_notice_given',
        'admitted_by', 'finalized_at',
        // versión inmutable del documento legal entregado (la fija el controlador, no el form).
        'privacy_notice_version_id', 'rights_card_version_id',
    ];

    protected function casts(): array
    {
        return [
            'admitted_at' => 'datetime',
            'finalized_at' => 'datetime',
            'rights_card_given' => 'boolean',
            'privacy_notice_given' => 'boolean',
        ];
    }

    public function privacyNoticeVersion(): BelongsTo
    {
        return $this->belongsTo(LegalDocumentVersion::class, 'privacy_notice_version_id');
    }

    public function rightsCardVersion(): BelongsTo
    {
        return $this->belongsTo(LegalDocumentVersion::class, 'rights_card_version_id');
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function admitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'admitted_by');
    }
}
