<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Estudio o análisis que el paciente subió desde el portal (disco privado de subidas). */
class PatientRegistrationFile extends Model
{
    public const KINDS = [
        'laboratorio' => 'Análisis de laboratorio',
        'imagen' => 'Estudio de imagen',
        'otro' => 'Otro documento',
    ];

    protected $fillable = [
        'patient_registration_id', 'kind', 'title', 'file_path', 'original_name', 'mime', 'size', 'clinical_file_id',
    ];

    public function registration(): BelongsTo
    {
        return $this->belongsTo(PatientRegistration::class, 'patient_registration_id');
    }

    public function forScreen(): array
    {
        return [
            'id' => $this->id,
            'kind' => $this->kind,
            'kind_label' => self::KINDS[$this->kind] ?? $this->kind,
            'title' => $this->title,
            'original_name' => $this->original_name,
            'size' => $this->size,
            'uploaded_at' => $this->created_at?->format('d/m/Y H:i'),
            'in_record' => (bool) $this->clinical_file_id,
        ];
    }
}
