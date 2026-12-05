<?php

namespace App\Models;

use App\Enums\ResultFlag;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Resultado de un analito dentro de un estudio, con VERSIONADO INMUTABLE
 * (verdad de dominio #3 + NOM-004 append-only). Espeja el patrón ya verificado de
 * `Interpretation`: una sola versión vigente por (`study_id`, `analyte_id`) — la
 * unicidad la garantiza el índice `(study_id, analyte_id, is_current)` con
 * `is_current` NULLABLE (MariaDB deja pasar múltiples NULL, un solo `true`).
 *
 * Corregir un valor NO edita la fila previa: `record()` sella la versión vigente
 * (`is_current = NULL`, NUNCA `false`) y crea una nueva. La bandera fuera-de-rango
 * NO se persiste: se DERIVA en `flag()` vía `Analyte::flagFor()` usando el sexo/edad
 * capturados al momento del resultado (nunca se cachea — verdad de dominio #3).
 *
 * M-008 Fase B (corte 1). La UI de captura con pintado de la bandera llega en un
 * corte posterior (fuera de alcance).
 */
class Result extends Model
{
    use HasFactory;

    protected $fillable = [
        'study_id',
        'analyte_id',
        'entered_by',
        'value_num',
        'value_text',
        'unit_ucum',
        'sex',
        'age_days',
        'measured_at',
        'notes',
        'is_current',
        'version',
    ];

    protected $casts = [
        'value_num' => 'decimal:6',
        'age_days' => 'integer',
        'measured_at' => 'datetime',
        'is_current' => 'boolean',
        'version' => 'integer',
    ];

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function analyte(): BelongsTo
    {
        return $this->belongsTo(Analyte::class);
    }

    /** Usuario que capturó el valor (puede ser null si se dio de baja). */
    public function enteredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'entered_by');
    }

    public function scopeCurrent(Builder $query): Builder
    {
        return $query->where('is_current', true);
    }

    /**
     * Registra un valor para un (estudio, analito) creando SIEMPRE una versión nueva
     * y sellando la vigente anterior — nunca edita el valor previo en sitio (verdad
     * de dominio #3 + NOM-004). Todo en una transacción con bloqueo para que dos
     * capturas simultáneas no dejen dos versiones vigentes.
     *
     * La versión previa se marca `is_current = NULL` (NUNCA `false`): `false`
     * rompería en silencio la unicidad del índice en MariaDB (§3).
     */
    public static function record(int $studyId, int $analyteId, array $attrs): self
    {
        return DB::transaction(function () use ($studyId, $analyteId, $attrs) {
            $previous = static::query()
                ->where('study_id', $studyId)
                ->where('analyte_id', $analyteId)
                ->where('is_current', true)
                ->lockForUpdate()
                ->first();

            $version = 1;

            if ($previous !== null) {
                // Sellar la versión anterior: solo se mueve el puntero de vigencia,
                // el valor clínico queda intacto (inmutabilidad NOM-004).
                $previous->update(['is_current' => null]);
                $version = $previous->version + 1;
            }

            return static::create(array_merge($attrs, [
                'study_id' => $studyId,
                'analyte_id' => $analyteId,
                'is_current' => true,
                'version' => $version,
            ]));
        });
    }

    /**
     * Punto de cableado de la captura: registra un valor para un estudio derivando
     * los insumos de la bandera —`sex` y `age_days`— del PACIENTE del estudio al
     * momento de la medición, y sellando quién capturó (`entered_by`). Es el único
     * lugar donde se traduce paciente→(sexo, edad); la UI y el endpoint HTTP futuros
     * llaman aquí en vez de duplicar el mapa (fuente de verdad única, §6).
     *
     * Los insumos derivados (sex/age_days/measured_at/entered_by) SOBREESCRIBEN lo que
     * venga en `$attrs`: el valor clínico lo pone el capturista, pero el sexo/edad los
     * fija el sistema desde el expediente para que la bandera histórica sea
     * reproducible y no manipulable desde el cliente. La versionación inmutable la
     * hereda de `record()` (verdad de dominio #3 + NOM-004).
     */
    public static function recordForStudy(
        Study $study,
        int $analyteId,
        array $attrs,
        ?User $enteredBy = null,
        DateTimeInterface|string|null $measuredAt = null,
    ): self {
        $measuredAt = $measuredAt !== null ? Carbon::parse($measuredAt) : Carbon::now();
        $patient = $study->patient;

        return static::record($study->id, $analyteId, array_merge($attrs, [
            // sexo/edad tomados del expediente AL MEDIR (no cacheamos la bandera, sí
            // sus insumos): edad de hoy ≠ edad al medir. Sin paciente → neutro/nulo.
            'sex' => $patient?->sexCode() ?? 'any',
            'age_days' => $patient?->ageInDaysAt($measuredAt),
            'measured_at' => $measuredAt,
            'entered_by' => $enteredBy?->id,
        ]));
    }

    /**
     * Bandera fuera-de-rango DERIVADA en tiempo de lectura (nunca cacheada, §3).
     * Usa el sexo/edad capturados al momento del resultado para que la bandera
     * histórica sea reproducible. Devuelve `null` si no hay valor numérico o no hay
     * rango aplicable (bandera desconocida, no NORMAL fabricado).
     */
    public function flag(): ?ResultFlag
    {
        if ($this->value_num === null || $this->age_days === null) {
            return null;
        }

        return $this->analyte?->flagFor(
            (float) $this->value_num,
            $this->sex,
            $this->age_days,
            $this->measured_at,
        );
    }

    /**
     * Descriptor de la bandera YA PINTADO en el backend (§6 — la etiqueta/símbolo/color
     * no se duplican en Vue). La bandera sigue derivándose en lectura (`flag()`), nunca
     * se cachea. Cuando no hay rango/valor aplicable la bandera es DESCONOCIDA: se pinta
     * `slate` con etiqueta explícita, no un `NORMAL` fabricado (honestidad clínica, §3).
     *
     * @return array{value: ?string, label: string, symbol: string, color: string, out_of_range: bool}
     */
    public function flagDescriptor(): array
    {
        $flag = $this->flag();

        if ($flag === null) {
            return [
                'value' => null,
                'label' => 'Sin referencia',
                'symbol' => '',
                'color' => 'slate',
                'out_of_range' => false,
            ];
        }

        return [
            'value' => $flag->value,
            'label' => $flag->label(),
            'symbol' => $flag->symbol(),
            'color' => $flag->color(),
            'out_of_range' => $flag->isOutOfRange(),
        ];
    }
}
