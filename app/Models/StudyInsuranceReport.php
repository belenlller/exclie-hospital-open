<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StudyInsuranceReport extends Model
{
    protected $fillable = [
        'study_id', 'user_id', 'aseguradora_key', 'aseguradora_name',
        'pdf_path', 'pdf_filename', 'fields_total', 'fields_filled',
        'ai_model', 'input_tokens', 'output_tokens', 'mapped_fields',
    ];

    protected function casts(): array
    {
        return [
            'mapped_fields' => 'array',
        ];
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
