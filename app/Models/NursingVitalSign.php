<?php

namespace App\Models;

use App\Models\Concerns\AppendOnlyClinicalRow;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Toma de signos vitales de la gráfica horaria del Registro Clínico de Enfermería (p. 12). */
class NursingVitalSign extends Model
{
    use AppendOnlyClinicalRow;

    public const MUTABLE_AFTER_CREATE = ['voided_at', 'voided_by', 'void_reason'];

    protected $fillable = [
        'study_id', 'taken_at', 'fc', 'temp', 'ta_sys', 'ta_dia', 'fr', 'spo2', 'glucose',
        'weight', 'height', 'pain', 'pain_area', 'recorded_by', 'voided_at', 'voided_by', 'void_reason',
    ];

    protected function casts(): array
    {
        return [
            'taken_at' => 'datetime',
            'voided_at' => 'datetime',
            'temp' => 'float',
            'weight' => 'float',
            'height' => 'float',
        ];
    }

    public function scopeValid(Builder $q): Builder
    {
        return $q->whereNull('voided_at');
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function taText(): ?string
    {
        return $this->ta_sys ? $this->ta_sys . '/' . ($this->ta_dia ?? '—') : null;
    }
}
