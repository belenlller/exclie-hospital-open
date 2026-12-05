<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiUsageLog extends Model
{
    protected $fillable = [
        'user_id',
        'branch_id',
        'patient_id',
        'ai_model_id',
        'feature',
        'input_tokens',
        'output_tokens',
        'credits_input',
        'credits_output',
        'cost_usd',
        'context',
        'response_ms',
        'is_error',
    ];

    protected function casts(): array
    {
        return [
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'total_tokens' => 'integer',
            'credits_input' => 'decimal:4',
            'credits_output' => 'decimal:4',
            'credits_total' => 'decimal:4',
            'cost_usd' => 'decimal:6',
            'response_ms' => 'integer',
            'is_error' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** Paciente cuyo PHI se transfirió al proveedor de IA en esta llamada (null si no aplica o fue borrado). */
    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function aiModel(): BelongsTo
    {
        return $this->belongsTo(AiModel::class);
    }

    public function scopeForFeature(Builder $query, string $feature): Builder
    {
        return $query->where('feature', $feature);
    }

    public function scopeForUser(Builder $query, int $userId): Builder
    {
        return $query->where('user_id', $userId);
    }

    /** Trazabilidad LFPDPPP: todas las transferencias de PHI de un paciente a un proveedor de IA. */
    public function scopeForPatient(Builder $query, int $patientId): Builder
    {
        return $query->where('patient_id', $patientId);
    }

    public function scopeErrors(Builder $query): Builder
    {
        return $query->where('is_error', true);
    }
}
