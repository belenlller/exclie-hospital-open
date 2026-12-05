<?php

namespace App\Models;

use App\Enums\ResultFlag;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Analito: la magnitud medible concreta que se reporta dentro de un estudio
 * (glucosa, hemoglobina, leucocitos…). Cuelga del catálogo `study_types` y porta
 * su vocabulario de interoperabilidad (LOINC + unidad UCUM, NOM-024/SIRES).
 *
 * Fase B del plan del LIS. El catálogo y la derivación de bandera por rango ya
 * viven aquí (`resolveRangeFor`/`flagFor`); la captura de resultados (modelo `Result`
 * con versionado inmutable) y su UI llegan en cortes posteriores.
 */
class Analyte extends Model
{
    use HasFactory;

    protected $fillable = [
        'study_type_id',
        'name',
        'code',
        'loinc_code',
        'unit_ucum',
        'decimals',
        'active',
    ];

    protected $casts = [
        'decimals' => 'integer',
        'active' => 'boolean',
    ];

    public function studyType(): BelongsTo
    {
        return $this->belongsTo(StudyType::class);
    }

    public function referenceRanges(): HasMany
    {
        return $this->hasMany(ReferenceRange::class);
    }

    public function results(): HasMany
    {
        return $this->hasMany(Result::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('active', true);
    }

    /**
     * Resuelve EL rango de referencia único que aplica a un (sexo, edad-en-días) a la
     * fecha `$asOf` (hoy por defecto). `applicableTo` puede devolver varios candidatos
     * (el sexo-específico y el neutro 'any' que cubren la misma banda); aquí se elige
     * el más específico de forma determinista:
     *   1. sexo-específico ('M'/'F') gana al neutro ('any');
     *   2. a igualdad, la banda de edad MÁS ESTRECHA gana (más adaptada a la edad);
     *   3. a igualdad, la vigencia MÁS RECIENTE (`effective_from` mayor) gana.
     * Devuelve `null` si no hay rango aplicable — comportamiento honesto: sin rango no
     * se fabrica bandera (paralelo a §3: la bandera se deriva, no se inventa).
     */
    public function resolveRangeFor(string $sex, int $ageDays, ?DateTimeInterface $asOf = null): ?ReferenceRange
    {
        $candidates = $this->referenceRanges()->applicableTo($sex, $ageDays, $asOf)->get();

        return $candidates
            ->sortBy(fn (ReferenceRange $r) => [
                $r->sex === 'any' ? 1 : 0,
                ($r->age_max_days ?? PHP_INT_MAX) - ($r->age_min_days ?? 0),
                -($r->effective_from?->getTimestamp() ?? 0),
            ])
            ->first();
    }

    /**
     * Punto de entrada de tiempo de reporte: deriva la bandera de un valor numérico
     * para un (sexo, edad) usando el rango resuelto. Devuelve `null` cuando NO hay
     * rango aplicable (bandera desconocida, no NORMAL) para no afirmar "en rango" sin
     * base. La bandera NUNCA se cachea: se recalcula aquí (verdad de dominio §3).
     */
    public function flagFor(int|float|string $value, string $sex, int $ageDays, ?DateTimeInterface $asOf = null): ?ResultFlag
    {
        return $this->resolveRangeFor($sex, $ageDays, $asOf)?->classify($value);
    }
}
