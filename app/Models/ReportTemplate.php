<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Plantilla de reporte de interpretación (global institucional o personal del médico). */
class ReportTemplate extends Model
{
    protected $fillable = [
        'name', 'scope', 'user_id', 'study_type_id', 'modality_id',
        'tecnica', 'body', 'impresion', 'active',
    ];

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function studyType(): BelongsTo
    {
        return $this->belongsTo(StudyType::class);
    }
}
