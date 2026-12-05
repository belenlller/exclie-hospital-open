<?php

namespace App\Domain\Reports;

use App\Enums\PaymentMethod;
use App\Enums\StudyStatus;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Request;

/**
 * Filtros comunes del módulo de Reportes (modelo legacy `/reporte`).
 *
 * El legacy armaba el WHERE concatenando strings (`ReporteController::getWhere()`, líneas
 * 422-524 del código del sistema anterior
 * ReporteController.php`) — inyección SQL de manual. Portar el MODELO del legacy no es
 * portar esa técnica: aquí los filtros son un value-object INMUTABLE que se aplica con el
 * query builder, siempre con parámetros LIGADOS.
 *
 * Adaptación de entidades legacy → la clínica (HIS ambulatorio):
 *   estudios         → studies
 *   tiposestudio     → study_types (servicio) / modalities (departamento)
 *   dependencias     → payers (dependencia / convenio)
 *   sucursales       → branches (unidad)
 *   MEDICOINT        → studies.radiologist_id (médico responsable: opera / interpreta)
 *   TECNICO          → studies.technician_id (técnico / operador)
 *   DOCTORENV        → studies.doctor_id (médico que envía, catálogo `doctors`)
 *
 * El alcance por UNIDAD nunca sale del request crudo: lo resuelve `User::scopedBranch()`
 * en el controlador (fuente única del scoping) y aquí se recibe ya decidido.
 */
final class ReportFilters
{
    /**
     * @param  int[]  $payerIds
     * @param  int[]  $studyTypeIds
     * @param  int[]  $modalityIds
     * @param  int[]  $surgeonIds
     * @param  int[]  $operatorIds
     * @param  int[]  $doctorIds
     * @param  int[]  $statuses
     * @param  string[]  $paymentMethods
     */
    public function __construct(
        public readonly string $startDate,
        public readonly string $endDate,
        public readonly ?int $branchId,
        public readonly array $payerIds = [],
        public readonly array $studyTypeIds = [],
        public readonly array $modalityIds = [],
        public readonly array $surgeonIds = [],
        public readonly array $operatorIds = [],
        public readonly array $doctorIds = [],
        public readonly array $statuses = [],
        public readonly array $paymentMethods = [],
        public readonly string $patientQuery = '',
    ) {}

    /**
     * Normaliza la petición. `$branchId` YA viene resuelto por el scoping del usuario
     * (`User::scopedBranch()`); este método NO vuelve a mirar `branch_id` del request.
     */
    public static function fromRequest(Request $request, ?int $branchId): self
    {
        $ints = static function ($value): array {
            $value = is_array($value) ? $value : ($value === null || $value === '' ? [] : [$value]);

            return array_values(array_unique(array_filter(array_map('intval', $value), fn ($v) => $v > 0)));
        };

        $validStatuses = array_map(fn (StudyStatus $s) => $s->value, StudyStatus::cases());

        $methods = $request->input('payment_method');
        $methods = is_array($methods) ? $methods : ($methods === null || $methods === '' ? [] : [$methods]);
        $methods = array_values(array_intersect(array_map('strval', $methods), PaymentMethod::values()));

        return new self(
            startDate: self::date($request->input('start_date'), Carbon::now()->startOfMonth()),
            endDate: self::date($request->input('end_date'), Carbon::now()->endOfMonth()),
            branchId: $branchId,
            payerIds: $ints($request->input('payer_id')),
            studyTypeIds: $ints($request->input('study_type_id')),
            modalityIds: $ints($request->input('modality_id')),
            surgeonIds: $ints($request->input('surgeon_id')),
            operatorIds: $ints($request->input('operator_id')),
            doctorIds: $ints($request->input('doctor_id')),
            statuses: array_values(array_intersect($ints($request->input('status')), $validStatuses)),
            paymentMethods: $methods,
            patientQuery: trim((string) $request->input('patient_q', '')),
        );
    }

    /**
     * Fecha normalizada a `Y-m-d`. Lo que no parsea cae al default: una fecha basura del
     * cliente no puede llegar al SQL ni reventar el reporte.
     */
    private static function date(mixed $value, Carbon $default): string
    {
        if (! is_string($value) || $value === '') {
            return $default->toDateString();
        }

        try {
            return Carbon::parse($value)->toDateString();
        } catch (\Throwable) {
            return $default->toDateString();
        }
    }

    public function from(): string
    {
        return $this->startDate.' 00:00:00';
    }

    public function to(): string
    {
        return $this->endDate.' 23:59:59';
    }

    /**
     * Los mismos filtros SIN el de «médico que envía».
     *
     * Lo usa el reporte «Sin médico que envía», cuyo universo es por definición
     * `studies.doctor_id IS NULL`: combinarlo con un `WHERE doctor_id IN (...)` daría
     * SIEMPRE cero filas, y la pantalla saldría vacía sin decir por qué — administración
     * leería «ya no hay huecos» cuando lo único que pasó es que traía un médico
     * seleccionado del reporte anterior. Se descarta aquí, explícito y probado, en vez de
     * dejar que el silencio mienta.
     */
    public function withoutDoctorFilter(): self
    {
        return new self(
            startDate: $this->startDate,
            endDate: $this->endDate,
            branchId: $this->branchId,
            payerIds: $this->payerIds,
            studyTypeIds: $this->studyTypeIds,
            modalityIds: $this->modalityIds,
            surgeonIds: $this->surgeonIds,
            operatorIds: $this->operatorIds,
            doctorIds: [],
            statuses: $this->statuses,
            paymentMethods: $this->paymentMethods,
            patientQuery: $this->patientQuery,
        );
    }

    /**
     * Aplica al universo de ESTUDIOS: rango por `studies.study_date`, unidad y filtros de
     * catálogo. NO filtra cancelados: eso lo pone cada reporte (la sábana siempre).
     *
     * El rango va con `whereDate` en AMBOS extremos: `studies.study_date` es DATETIME y un
     * `<= 'YYYY-MM-DD'` a secas perdería todo lo del último día después de medianoche.
     *
     * `$typeAlias` es el alias con el que la consulta YA trae `study_types` (la sábana lo
     * hace por la pivote); si es null, servicio y departamento se resuelven con EXISTS.
     */
    public function applyToStudies(QueryBuilder $query, string $studies = 'studies', ?string $typeAlias = null): QueryBuilder
    {
        $query->whereDate("{$studies}.study_date", '>=', $this->startDate)
            ->whereDate("{$studies}.study_date", '<=', $this->endDate);

        if ($this->branchId) {
            $query->where("{$studies}.branch_id", $this->branchId);
        }
        if ($this->payerIds) {
            $query->whereIn("{$studies}.payer_id", $this->payerIds);
        }
        if ($this->surgeonIds) {
            $query->whereIn("{$studies}.radiologist_id", $this->surgeonIds);
        }
        if ($this->operatorIds) {
            $query->whereIn("{$studies}.technician_id", $this->operatorIds);
        }
        if ($this->doctorIds) {
            $query->whereIn("{$studies}.doctor_id", $this->doctorIds);
        }
        if ($this->statuses) {
            $query->whereIn("{$studies}.status", $this->statuses);
        }

        if ($this->studyTypeIds) {
            $typeAlias
                ? $query->whereIn("{$typeAlias}.id", $this->studyTypeIds)
                : $query->whereExists(fn ($q) => $q->from('study_study_type as sft_f')
                    ->whereColumn('sft_f.study_id', "{$studies}.id")
                    ->whereIn('sft_f.study_type_id', $this->studyTypeIds));
        }

        if ($this->modalityIds) {
            $typeAlias
                ? $query->whereIn("{$typeAlias}.modality_id", $this->modalityIds)
                : $query->whereExists(fn ($q) => $q->from('study_study_type as sfm_f')
                    ->join('study_types as st_f', 'st_f.id', '=', 'sfm_f.study_type_id')
                    ->whereColumn('sfm_f.study_id', "{$studies}.id")
                    ->whereIn('st_f.modality_id', $this->modalityIds));
        }

        if ($this->patientQuery !== '') {
            $like = $this->like();
            $query->whereExists(fn ($q) => $q->from('patients as pt_f')
                ->whereColumn('pt_f.id', "{$studies}.patient_id")
                ->where(fn ($w) => $w
                    ->where('pt_f.first_name', 'like', $like)
                    ->orWhere('pt_f.paternal_last_name', 'like', $like)
                    ->orWhere('pt_f.maternal_last_name', 'like', $like)));
        }

        return $query;
    }

    /**
     * Aplica los filtros de catálogo del ESTUDIO a una consulta de PAGOS (el corte vive en
     * `payments`, no en `studies`): se exige que el pago toque al menos un estudio que
     * cumpla los filtros. Si no hay filtros de estudio, la consulta se deja intacta.
     */
    public function applyStudyScopeToPayments(QueryBuilder $query, string $payments = 'payments'): QueryBuilder
    {
        $needsStudyScope = $this->payerIds || $this->studyTypeIds || $this->modalityIds
            || $this->surgeonIds || $this->operatorIds || $this->doctorIds
            || $this->statuses || $this->patientQuery !== '';

        if (! $needsStudyScope) {
            return $query;
        }

        return $query->whereExists(function ($q) use ($payments) {
            $q->from('payment_study as ps_f')
                ->join('studies as s_f', 's_f.id', '=', 'ps_f.study_id')
                ->whereColumn('ps_f.payment_id', "{$payments}.id");

            if ($this->payerIds) {
                $q->whereIn('s_f.payer_id', $this->payerIds);
            }
            if ($this->surgeonIds) {
                $q->whereIn('s_f.radiologist_id', $this->surgeonIds);
            }
            if ($this->operatorIds) {
                $q->whereIn('s_f.technician_id', $this->operatorIds);
            }
            if ($this->doctorIds) {
                $q->whereIn('s_f.doctor_id', $this->doctorIds);
            }
            if ($this->statuses) {
                $q->whereIn('s_f.status', $this->statuses);
            }
            if ($this->studyTypeIds) {
                $q->whereExists(fn ($x) => $x->from('study_study_type as sft_p')
                    ->whereColumn('sft_p.study_id', 's_f.id')
                    ->whereIn('sft_p.study_type_id', $this->studyTypeIds));
            }
            if ($this->modalityIds) {
                $q->whereExists(fn ($x) => $x->from('study_study_type as sfm_p')
                    ->join('study_types as st_p', 'st_p.id', '=', 'sfm_p.study_type_id')
                    ->whereColumn('sfm_p.study_id', 's_f.id')
                    ->whereIn('st_p.modality_id', $this->modalityIds));
            }
            if ($this->patientQuery !== '') {
                $like = $this->like();
                $q->whereExists(fn ($x) => $x->from('patients as pt_p')
                    ->whereColumn('pt_p.id', 's_f.patient_id')
                    ->where(fn ($w) => $w
                        ->where('pt_p.first_name', 'like', $like)
                        ->orWhere('pt_p.paternal_last_name', 'like', $like)
                        ->orWhere('pt_p.maternal_last_name', 'like', $like)));
            }
        });
    }

    /** Patrón LIKE con los comodines del usuario escapados (no son operadores). */
    private function like(): string
    {
        return '%'.str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $this->patientQuery).'%';
    }

    /** Clave estable de estos filtros — memoiza el motor dentro de una misma petición. */
    public function cacheKey(): string
    {
        return md5(serialize($this->toArray()));
    }

    /** Los filtros tal cual, para devolvérselos a la vista (Inertia). */
    public function toArray(): array
    {
        return [
            'start_date' => $this->startDate,
            'end_date' => $this->endDate,
            'branch_id' => $this->branchId,
            'payer_id' => $this->payerIds,
            'study_type_id' => $this->studyTypeIds,
            'modality_id' => $this->modalityIds,
            'surgeon_id' => $this->surgeonIds,
            'operator_id' => $this->operatorIds,
            'doctor_id' => $this->doctorIds,
            'status' => $this->statuses,
            'payment_method' => $this->paymentMethods,
            'patient_q' => $this->patientQuery,
        ];
    }
}
