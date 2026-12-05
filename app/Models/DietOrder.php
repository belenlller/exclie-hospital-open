<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Orden de dieta del episodio (Study). Cambio de dieta = orden nueva; la
 * anterior se finaliza (historial NOM-004, nunca se edita la previa).
 * MEAL_SLOTS hereda los tiempos de comida del módulo de Nutrición del EMR.
 */
class DietOrder extends Model
{
    public const STATUSES = [
        'activa' => 'Activa',
        'suspendida' => 'Suspendida',
        'finalizada' => 'Finalizada',
    ];

    public const MEAL_SLOTS = [
        'desayuno' => 'Desayuno',
        'colacion_am' => 'Colación a.m.',
        'comida' => 'Comida',
        'colacion_pm' => 'Colación p.m.',
        'cena' => 'Cena',
    ];

    protected $fillable = [
        'study_id', 'patient_id', 'diet_type_id', 'status', 'restrictions',
        'indications', 'meal_plan', 'starts_at', 'ends_at', 'suspend_reason', 'ordered_by',
    ];

    protected function casts(): array
    {
        return [
            'meal_plan' => 'array',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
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

    public function dietType(): BelongsTo
    {
        return $this->belongsTo(DietType::class);
    }

    public function orderedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ordered_by');
    }

    public function scopeActive(Builder $q): Builder
    {
        return $q->where('status', 'activa');
    }

    public function getFolioAttribute(): string
    {
        return 'DIE-' . str_pad((string) $this->id, 5, '0', STR_PAD_LEFT);
    }

    public function getStatusLabelAttribute(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }
}
