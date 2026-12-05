<?php

namespace App\Models;

use App\Models\Concerns\AppendOnlyClinicalRow;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Sonda o catéter instalado al paciente (p. 12): instalación y retiro. */
class NursingDevice extends Model
{
    use AppendOnlyClinicalRow;

    public const MUTABLE_AFTER_CREATE = ['removed_on', 'removed_by', 'voided_at', 'voided_by', 'void_reason'];

    public const KINDS = ['sonda' => 'Sonda', 'cateter' => 'Catéter'];

    protected $fillable = [
        'study_id', 'kind', 'description', 'installed_on', 'caliber', 'balloon', 'puncture_site',
        'removed_on', 'recorded_by', 'removed_by', 'voided_at', 'voided_by', 'void_reason',
    ];

    protected function casts(): array
    {
        return [
            'installed_on' => 'date',
            'removed_on' => 'date',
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
