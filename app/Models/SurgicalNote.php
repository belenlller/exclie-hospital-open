<?php

namespace App\Models;

use App\Models\Concerns\Sealable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Nota quirúrgica estructurada (patrón Exclie + NOM-004 §8.8).
 * Una por procedimiento; finalizada = inmutable.
 */
class SurgicalNote extends Model implements Sealable
{
    /**
     * Columnas que entran al sello (DocumentSealService) al finalizar. Fuente ÚNICA: la usan el
     * controlador al sellar y `seals:verify` al comparar el documento guardado con su sello.
     */
    public const SEALED_FIELDS = [
        'study_id', 'surgeon_id', 'assistant_surgeon_id', 'second_assistant_surgeon_id',
        'anesthesiologist_id', 'instrumentista_id',
        'circulante_id', 'diagnosis_pre_op', 'diagnosis_post_op', 'operacion_planeada', 'operacion_realizada',
        'surgery_time', 'findings', 'procedure_description', 'wound_classification', 'smoking', 'alcoholism',
        'gauze_count', 'bleeding_ml',
        'pathology_specimens', 'incidents', 'plan_postoperatorio', 'pronostico',
        'surgery_urgency', 'vitals', 'instrument_count_complete', 'instrument_count_detail',
        'trans_studies', 'trans_studies_detail', 'approved_by',
    ];

    /** Campos que llegaron con F3c (HIS base, 2026-10-15): antes de esa fecha no existían. */
    private const LATER_FIELDS = [
        'surgery_urgency', 'vitals', 'instrument_count_complete', 'instrument_count_detail',
        'trans_studies', 'trans_studies_detail',
    ];

    /**
     * Payload del sello (contrato Sealable): lo usan el sellado y `seals:verify`.
     * Los campos de F3c vacíos se OMITEN (mismo patrón que AnesthesiaRecord::sealPayload): una
     * nota sellada antes de que existieran produce exactamente el hash de entonces.
     */
    public function sealPayload(): array
    {
        return collect($this->only(self::SEALED_FIELDS))
            ->reject(fn ($v, $k) => in_array($k, self::LATER_FIELDS, true)
                && ($v === null || $v === [] || $v === false))
            ->all();
    }

    protected $fillable = [
        'study_id', 'created_by',
        // Equipo quirúrgico por catálogo (hereda de la cirugía); columnas de texto = legado.
        'surgeon_id', 'assistant_surgeon_id', 'second_assistant_surgeon_id',
        'anesthesiologist_id', 'instrumentista_id', 'circulante_id',
        'surgeon', 'anesthesiologist', 'assistants',
        'diagnosis_pre_op', 'diagnosis_post_op', 'operacion_planeada', 'operacion_realizada',
        'surgery_time', 'findings', 'procedure_description', 'wound_classification', 'smoking', 'alcoholism',
        'gauze_count', 'bleeding_ml',
        'pathology_specimens', 'incidents', 'plan_postoperatorio', 'pronostico',
        // Nota postquirúrgica (p. 21): programada/urgencia, signos vitales, conteo de
        // instrumental y estudios transoperatorios.
        'surgery_urgency', 'vitals', 'instrument_count_complete', 'instrument_count_detail',
        'trans_studies', 'trans_studies_detail',
        'finalized_at', 'approved_by',
    ];

    /** Hoja Médica Quirúrgica B — clasificación de herida (limpia/limpia_contaminada/contaminada). */
    public const WOUND_CLASSIFICATIONS = [
        'limpia' => 'Cirugía limpia',
        'limpia_contaminada' => 'Cirugía limpia-contaminada',
        'contaminada' => 'Cirugía contaminada',
    ];

    public const URGENCY = ['programada' => 'Programada', 'urgencia' => 'Urgencia'];

    protected function casts(): array
    {
        return [
            'surgery_time' => 'integer',
            'bleeding_ml' => 'integer',
            'smoking' => 'boolean',
            'alcoholism' => 'boolean',
            'vitals' => 'array',
            'instrument_count_complete' => 'boolean',
            'trans_studies' => 'boolean',
            'finalized_at' => 'datetime',
        ];
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function surgeonRef(): BelongsTo
    {
        return $this->belongsTo(Surgeon::class, 'surgeon_id');
    }

    public function assistantSurgeon(): BelongsTo
    {
        return $this->belongsTo(Surgeon::class, 'assistant_surgeon_id');
    }

    public function secondAssistantSurgeon(): BelongsTo
    {
        return $this->belongsTo(Surgeon::class, 'second_assistant_surgeon_id');
    }

    public function anesthesiologistRef(): BelongsTo
    {
        return $this->belongsTo(Anesthesiologist::class, 'anesthesiologist_id');
    }

    public function instrumentista(): BelongsTo
    {
        return $this->belongsTo(Nurse::class, 'instrumentista_id');
    }

    public function circulante(): BelongsTo
    {
        return $this->belongsTo(Nurse::class, 'circulante_id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Usuario que APROBÓ/validó (puede diferir del autor). */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /**
     * AUTORÍA del borrador (NOM-004; revisión 2026-11-25, modelo `ClinicalNote::isAuthoredBy`).
     * La nota quirúrgica es UNA por procedimiento: la reescribe y la finaliza quien la empezó
     * (`created_by`). Antes cualquier médico que alcanzara el procedimiento reescribía el
     * borrador ajeno y lo finalizaba quedando como quien la aprobó. Una nota sin autor
     * (nueva, o anterior a la columna) no tiene a quién proteger.
     */
    public function isAuthoredBy(?User $user): bool
    {
        if (! $user) {
            return false;
        }

        return ! $this->exists || $this->created_by === null || (int) $this->created_by === (int) $user->id;
    }
}
