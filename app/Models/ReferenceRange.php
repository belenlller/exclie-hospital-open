<?php

namespace App\Models;

use App\Enums\ResultFlag;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Rango de referencia por edad/sexo de un analito. Permite marcar un resultado
 * "fuera de rango" de forma DERIVADA en tiempo de reporte, sin hardcodear límites
 * ni cachear flags en el resultado (paralelo a la verdad de dominio del cobro).
 *
 * La edad se guarda en DÍAS para comparar sin ambigüedad; `null` en un extremo =
 * abierto. La vigencia (`effective_from`/`effective_to`) versiona los rangos.
 */
class ReferenceRange extends Model
{
    use HasFactory;

    protected $fillable = [
        'analyte_id',
        'sex',
        'age_min_days',
        'age_max_days',
        'low',
        'high',
        'unit_ucum',
        'effective_from',
        'effective_to',
        'active',
    ];

    protected $casts = [
        'age_min_days' => 'integer',
        'age_max_days' => 'integer',
        'low' => 'decimal:4',
        'high' => 'decimal:4',
        'effective_from' => 'date',
        'effective_to' => 'date',
        'active' => 'boolean',
    ];

    public function analyte(): BelongsTo
    {
        return $this->belongsTo(Analyte::class);
    }

    /**
     * Rangos aplicables a un sexo y edad (en días) dados: el rango específico del
     * sexo o el neutro ('any'), dentro de la banda de edad y de la VIGENCIA (a la
     * fecha `$asOf`, hoy por defecto). La vigencia se filtra de verdad —
     * `effective_from`/`effective_to` con `null` = extremo abierto— para que un rango
     * ya retirado (`effective_to` pasado) no vuelva a acotar.
     *
     * OJO: el scope puede devolver MÁS de un candidato (p. ej. el sexo-específico y el
     * neutro que cubren la misma banda). La elección del rango ÚNICO más específico y
     * la decisión final de fuera-de-rango se hacen en `Analyte::resolveRangeFor()` /
     * `flagFor()`; aquí solo se acotan los candidatos.
     */
    public function scopeApplicableTo(Builder $query, string $sex, int $ageDays, ?DateTimeInterface $asOf = null): Builder
    {
        $onDate = ($asOf ? Carbon::parse($asOf) : Carbon::now())->toDateString();

        return $query
            ->where('active', true)
            ->whereIn('sex', [$sex, 'any'])
            ->where(fn (Builder $q) => $q->whereNull('age_min_days')->orWhere('age_min_days', '<=', $ageDays))
            ->where(fn (Builder $q) => $q->whereNull('age_max_days')->orWhere('age_max_days', '>=', $ageDays))
            ->where(fn (Builder $q) => $q->whereNull('effective_from')->orWhere('effective_from', '<=', $onDate))
            ->where(fn (Builder $q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $onDate));
    }

    /**
     * Deriva la bandera de un valor numérico frente a este rango: BAJO si cae por
     * debajo de `low`, ALTO si supera `high`, NORMAL en medio. Un extremo `null` =
     * abierto por ese lado (no acota). El flag NUNCA se cachea en el resultado: se
     * recalcula aquí en tiempo de reporte (verdad de dominio del cobro/interpretación
     * vigente). La comparación es numérica: `low`/`high` vienen como
     * string por el cast `decimal:4`, por eso se castean a float.
     */
    public function classify(int|float|string $value): ResultFlag
    {
        $value = (float) $value;

        if ($this->low !== null && $value < (float) $this->low) {
            return ResultFlag::LOW;
        }

        if ($this->high !== null && $value > (float) $this->high) {
            return ResultFlag::HIGH;
        }

        return ResultFlag::NORMAL;
    }
}
