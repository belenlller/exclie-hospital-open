<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Adjunto del expediente: resultado de laboratorio, imagen u otro documento. */
class ClinicalFile extends Model
{
    /**
     * Orden con la que el paciente LLEGA (IMSS, aseguradora, envío de otro médico).
     * No inventa tabla: es un adjunto más del expediente, así la orden queda archivada
     * en el expediente del paciente y no colgada de una sola pantalla.
     * `clinical_files.kind` es string(20), no un enum (ver la migración
     * 2026_06_11_000030_create_expediente_tables.php): admite el valor sin migración.
     */
    public const KIND_SOLICITUD = 'solicitud';

    public const KINDS = [
        'laboratorio' => 'Laboratorio',
        'imagen' => 'Imagen',
        self::KIND_SOLICITUD => 'Orden de solicitud',
        'otro' => 'Otro documento',
    ];

    protected $fillable = [
        'patient_id', 'study_id', 'uploaded_by', 'kind', 'title',
        'file_path', 'mime', 'size',
    ];

    /** Etiqueta legible del tipo de adjunto (cae al valor crudo si es de un kind viejo). */
    public function kindLabel(): string
    {
        return self::KINDS[$this->kind] ?? (string) $this->kind;
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    /** Procedimiento al que se anexó (nullable: hay adjuntos del expediente sin estudio). */
    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
