<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Solicitud de Estudio Histopatológico + trazabilidad de la muestra. */
class PathologyStudy extends Model
{
    public const TYPES = [
        'transoperatorio' => 'Trans-operatorio',
        'definitivo' => 'Definitivo',
    ];

    public const STATUSES = [
        'solicitado' => 'Solicitado',
        'en_proceso' => 'En proceso',
        'resultado_recibido' => 'Resultado recibido',
    ];

    protected $fillable = [
        'study_id', 'patient_id', 'pathologist_name', 'diagnosis', 'specimen', 'observations',
        'sample_date', 'type', 'status', 'result', 'requested_by', 'registered_by',
    ];

    protected $appends = ['folio'];

    protected function casts(): array
    {
        return ['sample_date' => 'date'];
    }

    /** Folio de la etiqueta de muestra patológica (No. de Registro). No se persiste por separado. */
    public function getFolioAttribute(): string
    {
        return 'PAT-' . str_pad((string) $this->id, 4, '0', STR_PAD_LEFT);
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

    public function registrar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registered_by');
    }
}
