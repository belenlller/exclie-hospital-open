<?php

namespace App\Models;

use App\Models\Concerns\Sealable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Nota clínica NOM-004 (historia clínica, evolución, interconsulta, referencia,
 * ingreso, egreso). Versionado patrón interpretations: vigente is_current=true,
 * históricas is_current=NULL. Finalizada (finalized_at) = inmutable: corregir
 * crea SIEMPRE una versión nueva.
 */
class ClinicalNote extends Model implements Sealable
{
    /**
     * Columnas que entran al sello (DocumentSealService) al finalizar. Fuente ÚNICA: la usan el
     * controlador al sellar y `seals:verify` al comparar el documento guardado con su sello.
     */
    public const SEALED_FIELDS = [
        'patient_id', 'study_id', 'user_id', 'type', 'content', 'version', 'approved_by',
    ];

    /** Payload del sello (contrato Sealable): lo usan el sellado y `seals:verify`. */
    public function sealPayload(): array
    {
        return $this->only(self::SEALED_FIELDS);
    }

    public const TYPES = [
        'historia_clinica' => 'Historia clínica',
        'evolucion' => 'Nota de evolución',
        'interconsulta' => 'Nota de interconsulta',
        'referencia_traslado' => 'Referencia / traslado',
        'ingreso' => 'Nota de ingreso',
        'egreso' => 'Nota de egreso / alta',
        // Notas quirúrgicas (NOM-004 §8): ligadas al procedimiento (study_id).
        'pre_operatoria' => 'Nota pre-operatoria',
        'post_operatoria' => 'Nota post-operatoria',
    ];

    /** Tipos que viven en la pantalla de Procedimientos (ligados a un estudio). */
    public const SURGICAL_TYPES = ['pre_operatoria', 'post_operatoria'];

    protected $fillable = [
        'patient_id', 'study_id', 'user_id', 'type', 'content', 'structured', 'note_group',
        'is_current', 'version', 'finalized_at', 'approved_by',
    ];

    protected function casts(): array
    {
        return [
            'finalized_at' => 'datetime',
            'structured' => 'array',
        ];
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** Usuario que APROBÓ/validó (puede diferir del autor). */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /**
     * AUTORÍA (NOM-004; M3, revisión 2026-11-23). Una nota la reescribe, la versiona o la
     * finaliza solo quien responde por ella:
     *  · un BORRADOR, su autor (`user_id`);
     *  · una FINALIZADA, su autor o quien la aprobó (`approved_by`), la misma regla que ya
     *    aplica la firma con e.firma (`StudyDocumentSnapshotter::authorizeAuthor`).
     * Quien no es autor no corrige la nota ajena: agrega la suya. Antes, guardar con el `note_id`
     * de otro médico reescribía su borrador y se quedaba con la autoría, y «Finalizar» firmaba
     * a nombre propio lo que había escrito otro.
     */
    public function isAuthoredBy(?User $user): bool
    {
        if (! $user) {
            return false;
        }
        $autores = [(int) $this->user_id];
        if ($this->finalized_at) {
            $autores[] = (int) $this->approved_by;
        }

        return in_array((int) $user->id, array_filter($autores), true);
    }
}
