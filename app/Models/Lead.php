<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Lead del embudo comercial (CRM ligero de cirugía electiva). */
class Lead extends Model
{
    public const SOURCES = ['whatsapp' => 'WhatsApp', 'instagram' => 'Instagram', 'facebook' => 'Facebook', 'referida' => 'Referida', 'web' => 'Sitio web', 'otro' => 'Otro'];

    public const STATUSES = [
        'nuevo' => 'Nuevo',
        'valoracion' => 'En valoración',
        'cotizada' => 'Cotizada',
        'agendada' => 'Agendada',
        'operada' => 'Operada',
        'no_convertida' => 'No convertida',
    ];

    protected $fillable = [
        'name', 'phone', 'source', 'study_type_id', 'status', 'notes',
        'next_action_at', 'converted_patient_id', 'created_by',
    ];

    protected function casts(): array
    {
        return ['next_action_at' => 'date'];
    }

    public function studyType(): BelongsTo
    {
        return $this->belongsTo(StudyType::class);
    }

    public function convertedPatient(): BelongsTo
    {
        return $this->belongsTo(Patient::class, 'converted_patient_id');
    }
}
