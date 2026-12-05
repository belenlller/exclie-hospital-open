<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Control postoperatorio programado (plan de seguimiento por servicio) + NPS del control. */
class Followup extends Model
{
    protected $fillable = [
        'study_id', 'patient_id', 'label', 'due_date', 'done_at',
        'score', 'feedback', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'due_date' => 'date',
            'done_at' => 'datetime',
            'score' => 'integer',
        ];
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }
}
