<?php

namespace App\Models;

use App\Models\Concerns\AppendOnlyClinicalRow;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Solución parenteral o hemoderivado (p. 12; sección «Soluciones» del kárdex p. 13). */
class NursingSolution extends Model
{
    use AppendOnlyClinicalRow;

    /** El término se registra una vez, cuando acaba la infusión. */
    public const MUTABLE_AFTER_CREATE = ['ended_at', 'voided_at', 'voided_by', 'void_reason'];

    public const KINDS = ['solucion' => 'Solución parenteral', 'hemoderivado' => 'Hemoderivado'];

    protected $fillable = [
        'study_id', 'kind', 'prescription', 'dose', 'started_at', 'ended_at', 'schedule',
        'recorded_by', 'voided_at', 'voided_by', 'void_reason',
    ];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
            'voided_at' => 'datetime',
        ];
    }

    public function scopeValid(Builder $q): Builder
    {
        return $q->whereNull('voided_at');
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
