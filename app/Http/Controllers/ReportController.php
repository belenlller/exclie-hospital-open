<?php

namespace App\Http\Controllers;

use App\Domain\Loyalty\Services\LoyaltyService;
use App\Domain\Reports\CorteService;
use App\Domain\Reports\ReportFilters;
use App\Domain\Reports\SabanaService;
use App\Domain\Reports\TherapyWeeklyService;
use App\Enums\PaymentMethod;
use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Doctor;
use App\Models\Interpretation;
use App\Models\Invoice;
use App\Models\LoyaltyCard;
use App\Models\LoyaltyPointMovement;
use App\Models\Modality;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\ResidentProfile;
use App\Models\Study;
use App\Models\StudyType;
use App\Models\TherapyType;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * REPORTES — reescrito sobre el modelo del legacy `/reporte`
 * (el código del sistema anterior),
 * por dictado del responsable del producto: «los reportes que necesitamos en todos los sistemas son los
 * basados en el legacy /reporte» (paquete del 22-ago-2026, §M5).
 *
 * QUÉ CAMBIÓ. El motor anterior de la clínica mezclaba criterios: el reporte por
 * departamento sumaba `payment_categories.amount × 1.16`, el directivo dividía
 * `payments.total` entre los estudios del pago, rentabilidad tomaba el ingreso de
 * `study_costs.price` (catálogo, no caja) y la sábana usaba una cuarta fórmula. Cuatro
 * reportes del mismo periodo daban cuatro números distintos y ninguno cuadraba con el
 * cajón. Ahora hay UN motor (`SabanaService`) y los reportes de monto se AGREGAN de sus
 * líneas, así que no pueden discrepar.
 *
 * Nueve reportes, todos con los MISMOS filtros:
 *   sábana · corte · productividad · departamentos · directivo · facturas ·
 *   rentabilidad · residentes · sin médico que envía
 *
 * Los cinco de monto (sábana, productividad, departamentos, directivo, rentabilidad) salen
 * de `SabanaService`. El corte vive en `payments` (`CorteService`), facturas en `invoices`
 * y residentes en `interpretations` (Hospital Escuela: no es financiero). El de «sin médico
 * que envía» tampoco es de dinero: es un indicador de CALIDAD DE CAPTURA sobre `studies`
 * (el hueco es `doctor_id IS NULL`; ver `referringGapReport()`).
 *
 * El antiguo reporte «Pacientes vs Clientes» se absorbió en el de Facturación, que ya traía
 * el resumen por cliente receptor y ahora también el universo de pacientes atendidos: nada
 * se pierde y hay un reporte menos que mantener.
 */
class ReportController extends Controller
{
    /** Claves de reporte soportadas. El cliente manda la clave; el servidor calcula. */
    private const TYPES = [
        'sabana', 'corte', 'productividad', 'modalidad', 'directivo',
        'facturas', 'rentabilidad', 'residentes', 'sinmedico', 'puntos', 'terapias',
    ];

    /**
     * El único reporte que NO exige `ver-reportes`: lo ven admin, médico y enfermería por
     * decisión de producto (2026-08-28). Entra por `therapies()`, que fuerza el tipo.
     */
    private const TYPES_SIN_VER_REPORTES = ['terapias'];

    public function __construct(
        private readonly SabanaService $sabana,
        private readonly CorteService $corte,
        private readonly TherapyWeeklyService $terapias,
    ) {}

    public function index(Request $request): Response
    {
        [$tipo, $filters] = $this->resolve($request);

        return Inertia::render('Reports', [
            'tipo' => $tipo,
            'report' => $this->build($tipo, $filters, $request),
            'filters' => $filters->toArray(),
            'catalogs' => $this->catalogs(),
            // El selector de unidad solo es libre con el permiso «Ver todas las unidades».
            'branchLocked' => ! Auth::user()->seesAllBranches(),
        ]);
    }

    /**
     * REPORTE SEMANAL DE TERAPIAS — la segunda puerta del mismo motor.
     *
     * Existe porque su público NO es el de Reportes: admin, médico y enfermería (decisión de
     * el responsable del producto, 2026-08-28), mientras que `/reports` abre la sábana, el corte y la
     * rentabilidad — el dinero de la casa, que un médico no mira.
     *
     * Es la MISMA pantalla y el MISMO motor (no hay un segundo cálculo que pueda discrepar);
     * lo único que cambia es que el tipo viene forzado y la lista de tipos ofrecidos se
     * recorta a este. Así, un médico que escriba `?tipo=sabana` en esta URL sigue viendo
     * terapias: el tipo no se toma del request aquí.
     */
    public function therapies(Request $request): Response
    {
        $filters = ReportFilters::fromRequest($request, Auth::user()->scopedBranch($request->input('branch_id')));

        return Inertia::render('Reports', [
            'tipo' => 'terapias',
            'report' => $this->build('terapias', $filters, $request),
            // `therapy_type_id` no vive en ReportFilters (los otros diez reportes no saben qué
            // es una terapia): se devuelve aquí para que el `<select>` no se olvide al recargar.
            'filters' => $filters->toArray() + ['therapy_type_id' => (int) $request->input('therapy_type_id') ?: ''],
            'catalogs' => $this->catalogs(),
            'branchLocked' => ! Auth::user()->seesAllBranches(),
            // La pantalla es compartida; estos dos props son los que la acotan a este reporte
            // (selector de tipo recortado y rutas de recarga/exportación propias).
            'allowedTypes' => self::TYPES_SIN_VER_REPORTES,
            'basePath' => '/reportes/terapias',
        ]);
    }

    /** CSV del reporte semanal de terapias (mismos filtros, misma rama del export). */
    public function therapiesExport(Request $request): StreamedResponse
    {
        $filters = ReportFilters::fromRequest($request, Auth::user()->scopedBranch($request->input('branch_id')));

        return $this->streamCsv('terapias', $filters, $this->build('terapias', $filters, $request), $request);
    }

    /** Exporta el reporte vigente (mismos filtros) a CSV con descarga forzada. */
    public function export(Request $request): StreamedResponse
    {
        [$tipo, $filters] = $this->resolve($request);

        return $this->streamCsv($tipo, $filters, $this->build($tipo, $filters, $request), $request);
    }

    /**
     * Arma la respuesta CSV (encabezados + stream). Una sola implementación para las dos puertas.
     *
     * Revisión 2026-11-25:
     *  · cada celda pasa por `CsvCell::safe()`: un nombre de paciente que empiece con `=` (el
     *    pre-registro del portal es público) se abría en Excel como FÓRMULA;
     *  · la descarga deja asiento en `audit_log`: es un documento con nombres y teléfonos de
     *    pacientes que SALE del sistema, igual que el impreso del libro de controlados o el
     *    registro de jornada (antes los CSV de Reportes no dejaban rastro).
     */
    private function streamCsv(string $tipo, ReportFilters $filters, array $report, Request $request): StreamedResponse
    {
        $filename = "reporte_{$tipo}_{$filters->startDate}_{$filters->endDate}.csv";

        \App\Models\AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'REPORT_EXPORTED',
            'description' => "Exportación CSV del reporte «{$tipo}» del {$filters->startDate} al {$filters->endDate}"
                .($filters->branchId ? " (unidad #{$filters->branchId})" : ' (todas las unidades)'),
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        $callback = function () use ($tipo, $report) {
            $file = fopen('php://output', 'w');
            // BOM para que Excel reconozca UTF-8 (acentos correctos).
            fwrite($file, "\xEF\xBB\xBF");
            foreach ($this->csvRows($tipo, $report) as $row) {
                fputcsv($file, \App\Support\CsvCell::row($row));
            }
            fclose($file);
        };

        return response()->stream($callback, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
            'Pragma' => 'no-cache',
        ]);
    }

    /**
     * Normaliza tipo y filtros. La UNIDAD no se toma del request crudo: la resuelve
     * `User::scopedBranch()` (fuente única del scoping — quien no ve todas queda casado a
     * la suya, y sin unidad asignada no ve nada; nunca «todas» por accidente).
     *
     * @return array{0:string,1:ReportFilters}
     */
    private function resolve(Request $request): array
    {
        $tipo = (string) $request->input('tipo', 'sabana');
        if (! in_array($tipo, self::TYPES, true)) {
            $tipo = 'sabana';
        }

        $branchId = Auth::user()->scopedBranch($request->input('branch_id'));

        return [$tipo, ReportFilters::fromRequest($request, $branchId)];
    }

    /**
     * SEGUNDO TOQUE del tipo nuevo: su brazo en el `match`. (Los otros dos son la clave en
     * `TYPES` y su rama en `csvRows()`; olvidar el tercero hace que el export caiga al layout
     * de otro reporte — ya pasó dos veces en la familia.)
     *
     * `$request` llega para el único filtro que es propio de un reporte y no vive en
     * `ReportFilters`: el tipo de terapia.
     */
    private function build(string $tipo, ReportFilters $filters, ?Request $request = null): array
    {
        return match ($tipo) {
            'corte' => $this->corte->build($filters),
            // Revisión 2026-11-25: el reporte de terapias lo abren médico y enfermería, y traía
            // nombre, TELÉFONO y notas de TODAS las sesiones de la unidad. Ahora, las sesiones de
            // los procedimientos que esa persona alcanza (`StudyPolicy::constrain`: el médico de
            // planta, los suyos) más las que ella misma dio como terapeuta.
            'terapias' => $this->terapias->build(
                $filters,
                (int) $request?->input('therapy_type_id') ?: null,
                Auth::user(),
            ),
            'productividad' => $this->productivityReport($filters),
            'modalidad' => $this->modalityReport($filters),
            'directivo' => $this->executiveReport($filters),
            'facturas' => $this->invoiceReport($filters),
            'rentabilidad' => $this->profitabilityReport($filters),
            'residentes' => $this->residentReport($filters),
            'sinmedico' => $this->referringGapReport($filters),
            'puntos' => $this->loyaltyLiabilityReport(),
            default => $this->sabana->build($filters),
        };
    }

    /**
     * PASIVO DE PUNTOS — lo que la casa le debe a sus clientes (décimo reporte).
     *
     * A 1 punto = $1 (`LoyaltyService::POINT_VALUE`), el saldo vivo del programa es un
     * compromiso real: si todos vinieran mañana a canjear, es lo que habría que honrar.
     * Los puntos se otorgaban y se canjeaban, pero nadie miraba el total.
     *
     * NO LLEVA LOS FILTROS DE FECHA de los otros nueve reportes, a propósito: un pasivo
     * es un saldo AL DÍA DE HOY, no de un rango — recortarlo por periodo daría una cifra
     * que PARECE un pasivo y no lo es. El desglose por mes sí es histórico, y ahí se ve
     * el ritmo al que se otorgan y se usan. Por eso ignora `$filters` (incluida la
     * unidad: la tarjeta es del paciente, no de la sucursal donde cobró).
     *
     * Un cliente que ya gastó todo deja de ser pasivo aunque conserve su tarjeta: se
     * filtra por SALDO > 0, no por tener tarjeta.
     *
     * @return array<string,mixed>
     */
    private function loyaltyLiabilityReport(): array
    {
        $liability = (float) LoyaltyPointMovement::sum('points');

        // Saldo por cliente: se agrega sobre TODOS los movimientos (con signo) y se
        // filtra en HAVING a los positivos. Un cliente en cero no es pasivo.
        $balances = LoyaltyPointMovement::query()
            ->join('loyalty_cards', 'loyalty_cards.id', '=', 'loyalty_point_movements.loyalty_card_id')
            ->join('patients', 'patients.id', '=', 'loyalty_cards.patient_id')
            ->groupBy('patients.id', 'patients.first_name', 'patients.paternal_last_name', 'patients.maternal_last_name')
            ->havingRaw('SUM(loyalty_point_movements.points) > 0')
            ->orderByRaw('SUM(loyalty_point_movements.points) DESC')
            ->selectRaw('patients.id as patient_id,
                         patients.first_name, patients.paternal_last_name, patients.maternal_last_name,
                         SUM(loyalty_point_movements.points) as balance,
                         MAX(loyalty_point_movements.occurred_on) as last_movement')
            ->get();

        $mesExpr = self::monthSqlExpr(DB::connection()->getDriverName());

        $porMes = LoyaltyPointMovement::query()
            ->whereNotNull('occurred_on')
            ->groupBy('mes')
            ->orderByDesc('mes')
            ->limit(24)
            ->selectRaw("{$mesExpr} as mes,
                         SUM(CASE WHEN points > 0 THEN points ELSE 0 END) as otorgados,
                         SUM(CASE WHEN points < 0 THEN points ELSE 0 END) as usados,
                         COUNT(*) as movimientos")
            ->get();

        return [
            'liability' => round($liability, 2),
            'point_value' => LoyaltyService::POINT_VALUE,
            'cards_total' => LoyaltyCard::count(),
            'cards_active' => LoyaltyCard::where('active', true)->count(),
            'clients_with_balance' => $balances->count(),
            'by_month' => $porMes->map(fn ($m) => [
                'month' => $m->mes,
                'label' => $this->monthLabel($m->mes),
                'granted' => round((float) $m->otorgados, 2),
                'used' => round((float) $m->usados, 2),
                'net' => round((float) $m->otorgados + (float) $m->usados, 2),
                'movements' => (int) $m->movimientos,
            ])->values()->all(),
            'top' => $balances->take(25)->map(fn ($b) => [
                'patient_id' => $b->patient_id,
                'name' => trim("{$b->first_name} {$b->paternal_last_name} {$b->maternal_last_name}"),
                'balance' => round((float) $b->balance, 2),
                'last_movement' => $b->last_movement ? substr((string) $b->last_movement, 0, 10) : null,
            ])->values()->all(),
        ];
    }

    /**
     * Expresión SQL «año-mes» POR DRIVER, decidida ANTES de ejecutar y no asumida.
     *
     * Dev local es SQLite (`strftime`) y la nube es MySQL (`DATE_FORMAT`): una consulta
     * escrita para uno de los dos no truena en las pruebas, truena en el despliegue con
     * un 500. Vive aparte de `loyaltyLiabilityReport()` para que la prueba pueda pedir
     * las DOS variantes sin necesitar un MySQL levantado.
     *
     * Tampoco se concatena con `||`: en MySQL `||` es OR LÓGICO y devolvería 0/1. Aquí
     * no hay concatenación en absoluto — la función de formato hace todo el trabajo.
     */
    private static function monthSqlExpr(string $driver): string
    {
        return $driver === 'sqlite'
            ? "strftime('%Y-%m', occurred_on)"
            : "DATE_FORMAT(occurred_on, '%Y-%m')";
    }

    /**
     * PRODUCTIVIDAD (legacy `productividadAction`, líneas 80-162) — por MÉDICO RESPONSABLE
     * (quien opera o interpreta; `studies.radiologist_id`) y por TÉCNICO / OPERADOR
     * (`studies.technician_id`), con sus honorarios.
     */
    private function productivityReport(ReportFilters $filters): array
    {
        $lines = $this->sabana->build($filters)['lines'];
        $surgeons = $this->groupBy($lines, 'surgeon', 'doctor_fee');

        return [
            'surgeons' => $surgeons,
            'operators' => $this->groupBy($lines, 'operator', 'technician_fee'),
            'chart' => $this->chart($surgeons),
        ];
    }

    /**
     * DEPARTAMENTOS (legacy `modalidadesAction`, líneas 291-327) — el equivalente
     * hospitalario de la modalidad radiológica es el DEPARTAMENTO (`modalities`).
     */
    private function modalityReport(ReportFilters $filters): array
    {
        $rows = $this->groupBy($this->sabana->build($filters)['lines'], 'modality');

        return ['rows' => $rows, 'chart' => $this->chart($rows)];
    }

    /**
     * DIRECTIVO (legacy `directivoAction`, líneas 335-377) — por servicio con honorarios y
     * montos, más los resúmenes por dependencia/convenio y por unidad.
     */
    private function executiveReport(ReportFilters $filters): array
    {
        $lines = $this->sabana->build($filters)['lines'];
        $rows = $this->groupBy($lines, 'service');

        return [
            'rows' => $rows,
            'byPayer' => $this->groupBy($lines, 'payer'),
            'byBranch' => $this->groupBy($lines, 'branch'),
            'chart' => $this->chart($rows),
            'totals' => [
                'amount' => round(array_sum(array_column($rows, 'amount')), 2),
                'doctor_fees' => round(array_sum(array_column($rows, 'doctor_fees')), 2),
                'technician_fees' => round(array_sum(array_column($rows, 'technician_fees')), 2),
            ],
        ];
    }

    /**
     * RENTABILIDAD (propio de esta instalación, conservado del motor anterior pero RE-ANCLADO a la
     * sábana). Antes tomaba el ingreso de `study_costs.price` — catálogo, no caja — y por
     * eso no cuadraba con ningún otro reporte. Ahora el ingreso son las mismas líneas de la
     * sábana; el costo directo sigue siendo honorarios + material de `study_costs`.
     *
     * El margen se calcula sobre el ingreso NETO (s/IVA): el IVA no es del hospital.
     */
    private function profitabilityReport(ReportFilters $filters): array
    {
        $lines = $this->sabana->build($filters)['lines'];

        $summarize = function (array $rows): array {
            $neto = round(array_sum(array_column($rows, 'net')), 2);
            $costo = round(array_sum(array_column($rows, 'costo')), 2);

            return [
                'ingreso' => round(array_sum(array_column($rows, 'amount')), 2),
                'ingreso_neto' => $neto,
                'costo' => $costo,
                'utilidad' => round($neto - $costo, 2),
                'margen' => $neto > 0 ? round(($neto - $costo) / $neto * 100, 1) : 0.0,
            ];
        };

        $byKey = function (string $key) use ($lines): array {
            $rows = $this->groupBy($lines, $key);
            $rows = array_map(function ($r) {
                $costo = round($r['doctor_fees'] + $r['technician_fees'] + $r['material_costs'], 2);

                return [
                    'name' => $r['name'],
                    'studies' => $r['studies'],
                    'services' => $r['services'],
                    'amount' => $r['amount'],
                    'net' => $r['net'],
                    'costo' => $costo,
                    'utilidad' => round($r['net'] - $costo, 2),
                    'margen' => $r['net'] > 0 ? round(($r['net'] - $costo) / $r['net'] * 100, 1) : 0.0,
                ];
            }, $rows);
            usort($rows, fn ($a, $b) => $b['utilidad'] <=> $a['utilidad']);

            return $rows;
        };

        $byDoctor = $byKey('surgeon');

        return [
            'summary' => $summarize($byDoctor),
            'byDoctor' => $byDoctor,
            'byProcedure' => $byKey('service'),
        ];
    }

    /**
     * FACTURAS (legacy `facturasAction`, líneas 767-984) — listado de CFDI del periodo con
     * su estado y el resumen por cliente receptor. El periodo es FISCAL: se mide por la
     * fecha de timbrado (`stamped_at`), con respaldo en `created_at` para las que aún no se
     * timbran.
     *
     * Absorbe el antiguo reporte «Pacientes vs Clientes»: `patients_total` es el universo de
     * pacientes atendidos en el periodo contra los clientes a los que se les timbró.
     */
    private function invoiceReport(ReportFilters $filters): array
    {
        $invoices = Invoice::query()
            ->whereRaw('COALESCE(stamped_at, created_at) BETWEEN ? AND ?', [$filters->from(), $filters->to()])
            ->when($filters->branchId, fn ($q, $b) => $q->where('branch_id', $b))
            ->when($filters->payerIds, fn ($q) => $q->whereIn('payer_id', $filters->payerIds))
            ->with(['client:id,legal_name,tax_id', 'payer:id,name', 'branch:id,name'])
            ->withCount('studies')
            ->orderByDesc('id')
            ->get();

        $statusLabel = fn (?string $s) => match ($s) {
            'stamped' => 'Timbrada',
            'canceled' => 'Cancelada',
            'error' => 'Error',
            'draft' => 'Borrador',
            default => $s ?? '—',
        };

        $rows = $invoices->map(fn ($i) => [
            'id' => (int) $i->id,
            'serie_folio' => trim(($i->series ?? '').' '.($i->folio ?? '')) ?: '—',
            'uuid' => $i->uuid ?? '',
            'date' => ($i->stamped_at ?? $i->created_at)?->toDateString(),
            'type' => $i->type ?? '—',
            'client' => $i->client?->legal_name ?? '—',
            'tax_id' => $i->client?->tax_id ?? '',
            'payer' => $i->payer?->name ?? '—',
            'branch' => $i->branch?->name ?? '—',
            'studies_count' => (int) $i->studies_count,
            'subtotal' => round((float) $i->subtotal, 2),
            'tax' => round((float) $i->tax, 2),
            'total' => round((float) $i->total, 2),
            'status' => $statusLabel($i->status),
        ])->all();

        $canceled = $invoices->where('status', 'canceled');
        $issued = $invoices->where('status', '!=', 'canceled');

        $byClient = $invoices->groupBy('client_id')->map(fn ($group) => [
            'client' => $group->first()->client?->legal_name ?? '—',
            'tax_id' => $group->first()->client?->tax_id ?? '',
            'invoices_count' => $group->count(),
            'studies_count' => (int) $group->sum('studies_count'),
            'total' => round((float) $group->sum('total'), 2),
        ])->sortByDesc('total')->values()->all();

        // Pacientes atendidos en el periodo (universo de la sábana, sin cancelados).
        $patientsTotal = count(array_unique(array_map(
            fn ($l) => $l['patient'],
            $this->sabana->build($filters)['lines']
        )));

        return [
            'rows' => $rows,
            'byClient' => $byClient,
            'totals' => [
                'issued_count' => $issued->count(),
                'issued_amount' => round((float) $issued->sum('total'), 2),
                'canceled_count' => $canceled->count(),
                'canceled_amount' => round((float) $canceled->sum('total'), 2),
                'patients_total' => $patientsTotal,
                'clients_total' => count($byClient),
            ],
        ];
    }

    /**
     * RESIDENTES (Hospital Escuela) — propio de esta instalación, se conserva tal cual: KPIs
     * educativos por residente (volumen, calificaciones, tasa de corrección, tiempos). No es
     * un reporte de dinero, así que no pasa por el motor de la sábana.
     */
    private function residentReport(ReportFilters $filters): array
    {
        $from = $filters->from();
        $to = $filters->to();

        $profiles = ResidentProfile::with('user:id,name')->where('active', true)->get();

        $rows = $profiles->map(function ($p) use ($from, $to) {
            $practices = Interpretation::where('user_id', $p->user_id)
                ->where('kind', 'practica')
                ->whereBetween('created_at', [$from, $to])
                ->get(['id', 'grade', 'draft_seconds']);

            $grades = $practices->whereNotNull('grade')->pluck('grade')->sort()->values();
            $median = null;
            if ($grades->count()) {
                $mid = intdiv($grades->count(), 2);
                $median = $grades->count() % 2 ? $grades[$mid] : round(($grades[$mid - 1] + $grades[$mid]) / 2, 1);
            }
            $corrections = Interpretation::where('kind', 'oficial')
                ->whereIn('practice_source_id', $practices->pluck('id'))->count();
            $secs = $practices->whereNotNull('draft_seconds')->pluck('draft_seconds');

            return [
                'name' => $p->user?->name,
                'grade_level' => $p->grade,
                'program' => $p->program,
                'volume' => $practices->count(),
                'graded' => $grades->count(),
                'avg' => $grades->count() ? round($grades->avg(), 1) : null,
                'median' => $median,
                'min' => $grades->min(),
                'max' => $grades->max(),
                'excelente' => $grades->filter(fn ($g) => $g >= 90)->count(),
                'aprobado' => $grades->filter(fn ($g) => $g >= 60 && $g < 90)->count(),
                'reprobado' => $grades->filter(fn ($g) => $g < 60)->count(),
                'correction_rate' => $practices->count() ? round($corrections / $practices->count() * 100, 1) : 0,
                'avg_minutes' => $secs->count() ? round($secs->avg() / 60, 1) : null,
            ];
        })->filter(fn ($r) => $r['volume'] > 0 || $r['graded'] > 0)
            ->sortByDesc('volume')->values();

        return [
            'title' => 'Reporte de Residentes — Hospital Escuela',
            'period' => "{$filters->startDate} a {$filters->endDate}",
            'rows' => $rows->all(),
            'totals' => [
                'residentes' => $rows->count(),
                'practicas' => $rows->sum('volume'),
                'calificadas' => $rows->sum('graded'),
                'promedio_global' => $rows->whereNotNull('avg')->count()
                    ? round($rows->whereNotNull('avg')->avg('avg'), 1)
                    : null,
            ],
        ];
    }

    /**
     * SIN MÉDICO QUE ENVÍA (legacy `sinmedicoAction`) — el reporte que caza el registro que
     * quedó a medias.
     *
     * QUÉ MIDE. Un procedimiento sin médico que envía es un ingreso que se abrió de prisa:
     * nadie sabe quién refirió al paciente, la clínica no puede medir de dónde le viene la
     * demanda ni a qué consultorio agradecerle, y el expediente queda con el hueco que la
     * NOM-004 espera lleno (§5.9, quién solicita la atención). No es un reporte de dinero:
     * mide la CALIDAD DE CAPTURA de recepción.
     *
     * EL HUECO ES `IS NULL`, NO UN ID-COMODÍN. El legacy de CR marcaba «sin médico»
     * sembrando dos médicos-fantasma en el catálogo y consultando `DOCTORENV IN (221,828)`
     * — con los ids QUEMADOS en el código. Eso muere el día que alguien renumere el
     * catálogo, y de paso esos fantasmas contaminan cualquier reporte por médico. Aquí
     * `studies.doctor_id` es nullable (`2026_06_03_000010_create_studies_table.php:19`), el
     * alta de recepción lo deja vacío a propósito (`WorklistController.php:376`) y el hueco
     * se dice como es: `whereNull('studies.doctor_id')`. En este archivo NO hay ni debe
     * haber un solo id de médico escrito. «A QUIEN CORRESPONDA» en la clínica es lo que los
     * impresos PINTAN cuando el FK viene nulo (`print/procedure/request-form.blade.php:16`),
     * no un renglón del catálogo — la vía por la que el defecto del legacy podría regresar
     * es que alguien lo dé de alta como doctor, y por eso hay prueba de que un doctor con
     * ese nombre NO cuenta como hueco.
     *
     * QUIÉN GOBIERNA, decidido y documentado. En la clínica conviven TRES capturas de «quién
     * refiere», y solo una es dato:
     *   · `studies.doctor_id` → catálogo `doctors` (FK por procedimiento, `Study.php:69`)
     *     — **gobierna**. Es lo único estructurado: se agrupa, se cuenta y se le pueden
     *     pagar honorarios (la sábana ya lo saca como «Médico que envía»).
     *   · `admission_records.referring_doctor` (texto libre por procedimiento,
     *     `AdmissionRecord.php:21`) — NO gobierna. Es lo que la Hoja de Ingreso trae escrito
     *     a mano; dos capturas del mismo médico no se agrupan («Dr. Ejemplo» / «EJEMPLO J.»).
     *   · `patients.referred_by` (texto libre del EXPEDIENTE, `Patient.php:35`, migrado del
     *     `REFERIDO` legacy) — NO gobierna y además es de otro nivel: dice cómo llegó el
     *     paciente al hospital alguna vez, no quién ordenó ESTE procedimiento.
     * Los dos textos viajan en la fila como PISTA: cuando están llenos, recepción tiene ahí
     * el nombre para cerrar el hueco sin llamar a nadie. Tenerlos NO saca al procedimiento
     * del reporte.
     *
     * CANCELADOS: SE INCLUYEN A PROPÓSITO, y no por copiar el filtro de la sábana (que sí
     * los excluye, `SabanaService::spine()`). Un hueco es hueco aunque el procedimiento se
     * cancele: el registro incompleto ya se creó y quien lo mide es la recepción, no la
     * caja. Para que nadie se confunda, cada fila trae su estado a la vista y los totales
     * dicen cuántos de ellos están cancelados. Si algún día se quisiera excluirlos, es el
     * filtro de estado explícito de la pantalla, no un `where` escondido aquí.
     */
    private function referringGapReport(ReportFilters $filters): array
    {
        $query = Study::query()
            ->whereNull('studies.doctor_id')
            ->with([
                'patient:id,first_name,paternal_last_name,maternal_last_name,phone_primary,referred_by',
                'branch:id,name',
                'payer:id,name',
                'studyTypes:id,name',
                'technician:id,name',
                'admissionRecord:id,study_id,referring_doctor',
            ])
            ->orderByDesc('study_date')
            ->orderByDesc('id');

        // Los MISMOS filtros del módulo (rango con `whereDate` en ambos extremos, unidad ya
        // resuelta por el scoping, dependencia, servicio, departamento, paciente) menos el
        // de médico que envía, contradictorio aquí. Compartir `applyToStudies()` ES la
        // garantía de que la pantalla y el CSV miran el mismo universo.
        $filters->withoutDoctorFilter()->applyToStudies($query->getQuery());

        $rows = $query->get()->map(fn (Study $s) => [
            'id' => (int) $s->id,
            'date' => $s->study_date?->toDateString(),
            // Hora formateada en SERVIDOR (igual que la sábana): el cliente no reinterpreta zonas.
            'time' => $s->study_date?->format('H:i'),
            'status' => $s->status?->label() ?? '—',
            'canceled' => $s->status === StudyStatus::CANCELADO,
            'patient_id' => (int) $s->patient_id,
            'patient' => $this->patientName($s->patient),
            'phone' => (string) ($s->patient?->phone_primary ?? ''),
            'branch' => $s->branch?->name ?? '—',
            'payer' => $s->payer?->name ?? '—',
            'service' => $s->studyTypes->pluck('name')->implode(', ') ?: '—',
            'operator' => $s->technician?->name ?? '—',
            // Lo que recepción tecleó al no tener el médico. Vacío = ni eso se capturó.
            'reason' => trim((string) ($s->placeholder_reason ?? '')),
            // Pistas, no datos: ninguna gobierna (ver el bloque «QUIÉN GOBIERNA» de arriba).
            'admission_referrer' => trim((string) ($s->admissionRecord?->referring_doctor ?? '')),
            'patient_referrer' => trim((string) ($s->patient?->referred_by ?? '')),
        ])->values()->all();

        // RESUMEN POR MES, el más reciente primero: la lectura útil no es el renglón suelto
        // sino la TENDENCIA — ¿el hueco crece o se está cerrando?
        // Se agrupa en PHP a propósito: `strftime` (SQLite) y `DATE_FORMAT` (MySQL) no son
        // la misma función, y un mes armado en SQL sería un 500 que solo aparece en PROD.
        $byMonth = collect($rows)
            ->groupBy(fn (array $r) => $r['date'] ? substr($r['date'], 0, 7) : '—')
            ->map(fn ($group, string $period) => [
                'period' => $period,
                'label' => $this->monthLabel($period),
                'total' => $group->count(),
                'with_reason' => $group->filter(fn ($r) => $r['reason'] !== '')->count(),
                'without_reason' => $group->filter(fn ($r) => $r['reason'] === '')->count(),
            ])
            ->sortKeysDesc()
            ->values()
            ->all();

        $withReason = count(array_filter($rows, fn ($r) => $r['reason'] !== ''));

        return [
            'rows' => $rows,
            'byMonth' => $byMonth,
            // La gráfica va al revés que la tabla: cronológica de izquierda a derecha, que
            // es como se lee una tendencia. Acotada a 12 meses como el resto del módulo.
            'chart' => array_map(
                fn (array $m) => ['label' => $m['label'], 'value' => $m['total'], 'amount' => 0],
                array_reverse(array_slice($byMonth, 0, 12))
            ),
            'totals' => [
                'total' => count($rows),
                'with_reason' => $withReason,
                'without_reason' => count($rows) - $withReason,
                'patients' => count(array_unique(array_column($rows, 'patient_id'))),
                'canceled' => count(array_filter($rows, fn ($r) => $r['canceled'])),
                'months' => count($byMonth),
            ],
        ];
    }

    /** «2026-08» → «Agosto 2026». La etiqueta se arma en el SERVIDOR, no en la vista. */
    private function monthLabel(string $period): string
    {
        static $meses = [
            '01' => 'Enero', '02' => 'Febrero', '03' => 'Marzo', '04' => 'Abril',
            '05' => 'Mayo', '06' => 'Junio', '07' => 'Julio', '08' => 'Agosto',
            '09' => 'Septiembre', '10' => 'Octubre', '11' => 'Noviembre', '12' => 'Diciembre',
        ];

        if (! preg_match('/^(\d{4})-(\d{2})$/', $period, $m)) {
            return 'Sin fecha';
        }

        return ($meses[$m[2]] ?? $m[2]).' '.$m[1];
    }

    /** Apellidos, Nombre — el mismo orden con el que la sábana pinta al paciente. */
    private function patientName(?Patient $patient): string
    {
        if (! $patient) {
            return '—';
        }

        $apellidos = trim(implode(' ', array_filter([
            $patient->paternal_last_name,
            $patient->maternal_last_name,
        ])));

        return trim(implode(', ', array_filter([$apellidos, trim((string) $patient->first_name)]))) ?: '—';
    }

    /**
     * Agrega las líneas de la sábana por una de sus columnas. Devuelve estudios y pacientes
     * DISTINTOS, servicios (líneas), monto y honorarios — el mismo juego de columnas que el
     * legacy sacaba con `count()`/`sum()` en cada reporte.
     *
     * Aquí está la garantía de que los reportes cuadren: TODOS suman `price_total` de las
     * mismas líneas, así que sus totales son el total de la sábana por construcción.
     *
     * @param  list<array<string,mixed>>  $lines
     */
    private function groupBy(array $lines, string $key, ?string $feeColumn = null): array
    {
        $buckets = [];
        foreach ($lines as $l) {
            $name = $l[$key] ?: '—';
            $buckets[$name] ??= [
                'name' => $name, 'services' => 0, 'studies' => [], 'amount' => 0.0, 'net' => 0.0,
                'paid' => 0.0, 'pending' => 0.0, 'doctor_fees' => 0.0, 'technician_fees' => 0.0,
                'material_costs' => 0.0,
            ];
            $buckets[$name]['services']++;
            $buckets[$name]['studies'][$l['study_id']] = true;
            $buckets[$name]['amount'] += $l['price_total'];
            $buckets[$name]['net'] += $l['price_subtotal'];
            $l['status'] === 'Pagado'
                ? $buckets[$name]['paid'] += $l['price_total']
                : $buckets[$name]['pending'] += $l['price_total'];
            $buckets[$name]['doctor_fees'] += $l['doctor_fee'];
            $buckets[$name]['technician_fees'] += $l['technician_fee'];
            $buckets[$name]['material_costs'] += $l['material_cost'];
        }

        $rows = array_values(array_map(fn ($b) => [
            'name' => $b['name'],
            'services' => $b['services'],
            'studies' => count($b['studies']),
            'amount' => round($b['amount'], 2),
            'net' => round($b['net'], 2),
            'paid' => round($b['paid'], 2),
            'pending' => round($b['pending'], 2),
            'doctor_fees' => round($b['doctor_fees'], 2),
            'technician_fees' => round($b['technician_fees'], 2),
            'material_costs' => round($b['material_costs'], 2),
            'fees' => round($feeColumn === 'technician_fee' ? $b['technician_fees'] : $b['doctor_fees'], 2),
        ], $buckets));

        usort($rows, fn ($a, $b) => [$b['studies'], $b['amount']] <=> [$a['studies'], $a['amount']]);

        return $rows;
    }

    /** Serie para la gráfica de barras (label/value), acotada a 12 categorías. */
    private function chart(array $rows): array
    {
        return array_map(
            fn ($r) => ['label' => $r['name'], 'value' => $r['studies'], 'amount' => $r['amount']],
            array_slice($rows, 0, 12)
        );
    }

    /** Catálogos para los filtros comunes (legacy `reporteAction`, líneas 43-78). */
    private function catalogs(): array
    {
        return [
            'branches' => Branch::orderBy('name')->get(['id', 'name']),
            'payers' => Payer::where('active', true)->orderBy('name')->get(['id', 'name']),
            'studyTypes' => StudyType::where('active', true)->orderBy('name')->get(['id', 'name']),
            'modalities' => Modality::orderBy('name')->get(['id', 'name']),
            'doctors' => Doctor::where('active', true)->orderBy('name')->get(['id', 'name']),
            // Médico responsable (opera / interpreta) y técnico / operador.
            'surgeons' => User::whereIn('role', [UserRole::MEDICO, UserRole::CIRUJANO, UserRole::RADIOLOGO_MAESTRO])
                ->where('active', true)->orderBy('name')->get(['id', 'name']),
            'operators' => User::where('role', UserRole::TECNICO)->where('active', true)->orderBy('name')->get(['id', 'name']),
            'statuses' => array_map(fn (StudyStatus $s) => ['value' => $s->value, 'label' => $s->label()], StudyStatus::cases()),
            'paymentMethods' => PaymentMethod::options(),
            // Filtro propio del reporte semanal de terapias (los demás no lo usan).
            'therapyTypes' => TherapyType::active()->orderBy('sort')->orderBy('name')->get(['id', 'name']),
        ];
    }

    /**
     * Aplana el reporte a filas CSV (encabezados + datos) según el tipo.
     *
     * UNA RAMA POR TIPO, sin `default` silencioso: si algún día se agrega una clave a
     * `TYPES` y se olvida su rama, esto revienta en las pruebas en vez de exportar el layout
     * de otro reporte (el agujero que hay que no repetir).
     *
     * @return iterable<array<int,string|int|float>>
     */
    private function csvRows(string $tipo, array $report): iterable
    {
        return match ($tipo) {
            'sabana' => $this->csvSabana($report),
            'corte' => $this->csvCorte($report),
            'productividad' => $this->csvProductividad($report),
            'modalidad' => $this->csvModalidad($report),
            'directivo' => $this->csvDirectivo($report),
            'facturas' => $this->csvFacturas($report),
            'rentabilidad' => $this->csvRentabilidad($report),
            'residentes' => $this->csvResidentes($report),
            'sinmedico' => $this->csvSinMedico($report),
            'puntos' => $this->csvPuntos($report),
            'terapias' => $this->csvTerapias($report),
        };
    }

    /** Importe con dos decimales y punto — formato que Excel lee sin pelear. */
    private function n(mixed $value): string
    {
        return number_format((float) $value, 2, '.', '');
    }

    private function csvSabana(array $report): iterable
    {
        yield ['ID Estudio', 'Fecha', 'Hora', 'Folio', 'Paciente', 'Servicio', 'Departamento', 'Unidad',
            'Dependencia', 'Médico que envía', 'Médico responsable', 'Técnico / operador', 'Estado',
            'Hon. médico', 'Hon. técnico', 'Material', 'Precio s/IVA', 'IVA', 'Precio c/IVA',
            'Estatus de pago', 'Marca'];
        foreach ($report['lines'] as $l) {
            yield [$l['study_id'], $l['date'], $l['time'], $l['folio'], $l['patient'], $l['service'],
                $l['modality'], $l['branch'], $l['payer'], $l['doctor'], $l['surgeon'], $l['operator'],
                $l['study_status'], $this->n($l['doctor_fee']), $this->n($l['technician_fee']),
                $this->n($l['material_cost']), $this->n($l['price_subtotal']), $this->n($l['iva']),
                $this->n($l['price_total']), $l['status'], $l['mark']];
        }
        $t = $report['totals'];
        yield [];
        yield ['TOTAL c/IVA', '', '', '', '', '', '', '', '', '', '', '', '', '', '', '', '', '', $this->n($t['total'])];
        yield ['Pagado (caja)', '', '', '', '', '', '', '', '', '', '', '', '', '', '', '', '', '', $this->n($t['paid'])];
        yield ['Pendiente (por cobrar)', '', '', '', '', '', '', '', '', '', '', '', '', '', '', '', '', '', $this->n($t['pending'])];
    }

    private function csvCorte(array $report): iterable
    {
        yield ['COBRADO — entra a caja'];
        yield ['Forma de pago', 'Cobros', 'Total'];
        foreach ($report['collected'] as $r) {
            yield [$r['label'], $r['count'], $this->n($r['total'])];
        }
        yield ['Subtotal cobrado', '', $this->n($report['totals']['collected'])];
        yield [];
        yield ['NO COBRADO — venta completa, sin dinero en caja'];
        yield ['Forma de pago', 'Cobros', 'Total'];
        foreach ($report['notCollected'] as $r) {
            yield [$r['label'], $r['count'], $this->n($r['total'])];
        }
        yield ['Subtotal no cobrado', '', $this->n($report['totals']['not_collected'])];
        yield [];
        yield ['TOTAL DE COBROS', $report['totals']['payments'], $this->n($report['totals']['total'])];
        yield [];
        yield ['Cajero', 'Forma de pago', 'Cobros', 'Total'];
        foreach ($report['byCashier'] as $c) {
            foreach ($c['methods'] as $m) {
                yield [$c['cashier'], $m['method'], $m['count'], $this->n($m['total'])];
            }
            yield [$c['cashier'].' — TOTAL', '', $c['count'], $this->n($c['total'])];
        }
        yield [];
        yield ['Dependencia / Convenio', 'Pacientes', 'Estudios', 'Total'];
        foreach ($report['byPayer'] as $r) {
            yield [$r['payer'], $r['patients'], $r['studies'], $this->n($r['total'])];
        }
        yield [];
        yield ['PENDIENTES DE PAGO'];
        yield ['ID Estudio', 'Fecha', 'Paciente', 'Unidad', 'Dependencia', 'Médico que envía', 'Importe c/IVA'];
        foreach ($report['pending'] as $r) {
            yield [$r['study_id'], $r['date'], $r['patient'], $r['branch'], $r['payer'], $r['doctor'], $this->n($r['total'])];
        }
        yield ['Total pendiente', '', '', '', '', '', $this->n($report['totals']['pending'])];
        yield ['VENTA DEL PERIODO (cobros + pendientes)', '', '', '', '', '', $this->n($report['totals']['sales'])];
    }

    private function csvProductividad(array $report): iterable
    {
        yield ['Médico responsable', 'Estudios', 'Servicios', 'Monto c/IVA', 'Honorarios'];
        foreach ($report['surgeons'] as $r) {
            yield [$r['name'], $r['studies'], $r['services'], $this->n($r['amount']), $this->n($r['fees'])];
        }
        yield [];
        yield ['Técnico / operador', 'Estudios', 'Servicios', 'Monto c/IVA', 'Honorarios'];
        foreach ($report['operators'] as $r) {
            yield [$r['name'], $r['studies'], $r['services'], $this->n($r['amount']), $this->n($r['fees'])];
        }
    }

    private function csvModalidad(array $report): iterable
    {
        yield ['Departamento', 'Estudios', 'Servicios', 'Monto c/IVA', 'Pagado', 'Pendiente'];
        foreach ($report['rows'] as $r) {
            yield [$r['name'], $r['studies'], $r['services'], $this->n($r['amount']), $this->n($r['paid']), $this->n($r['pending'])];
        }
    }

    private function csvDirectivo(array $report): iterable
    {
        yield ['Servicio', 'Estudios', 'Servicios', 'Hon. médico', 'Hon. técnico', 'Monto c/IVA'];
        foreach ($report['rows'] as $r) {
            yield [$r['name'], $r['studies'], $r['services'], $this->n($r['doctor_fees']), $this->n($r['technician_fees']), $this->n($r['amount'])];
        }
        yield ['TOTAL', '', '', $this->n($report['totals']['doctor_fees']), $this->n($report['totals']['technician_fees']), $this->n($report['totals']['amount'])];
        yield [];
        yield ['Dependencia / Convenio', 'Estudios', 'Monto c/IVA'];
        foreach ($report['byPayer'] as $r) {
            yield [$r['name'], $r['studies'], $this->n($r['amount'])];
        }
        yield [];
        yield ['Unidad', 'Estudios', 'Monto c/IVA'];
        foreach ($report['byBranch'] as $r) {
            yield [$r['name'], $r['studies'], $this->n($r['amount'])];
        }
    }

    private function csvFacturas(array $report): iterable
    {
        yield ['ID', 'Serie-Folio', 'UUID', 'Fecha', 'Tipo', 'Cliente', 'RFC', 'Dependencia', 'Unidad',
            'Estudios', 'Subtotal', 'IVA', 'Total', 'Estado'];
        foreach ($report['rows'] as $r) {
            yield [$r['id'], $r['serie_folio'], $r['uuid'], $r['date'], $r['type'], $r['client'], $r['tax_id'],
                $r['payer'], $r['branch'], $r['studies_count'], $this->n($r['subtotal']), $this->n($r['tax']),
                $this->n($r['total']), $r['status']];
        }
        yield [];
        yield ['Emitidas', $report['totals']['issued_count'], $this->n($report['totals']['issued_amount'])];
        yield ['Canceladas', $report['totals']['canceled_count'], $this->n($report['totals']['canceled_amount'])];
        yield ['Pacientes atendidos', $report['totals']['patients_total'], ''];
        yield ['Clientes facturados', $report['totals']['clients_total'], ''];
        yield [];
        yield ['Cliente receptor', 'RFC', 'Facturas', 'Estudios', 'Total'];
        foreach ($report['byClient'] as $r) {
            yield [$r['client'], $r['tax_id'], $r['invoices_count'], $r['studies_count'], $this->n($r['total'])];
        }
    }

    private function csvRentabilidad(array $report): iterable
    {
        $s = $report['summary'];
        yield ['Resumen', 'Ingreso c/IVA', 'Ingreso s/IVA', 'Costo directo', 'Utilidad', 'Margen %'];
        yield ['Global', $this->n($s['ingreso']), $this->n($s['ingreso_neto']), $this->n($s['costo']), $this->n($s['utilidad']), $s['margen']];
        yield [];
        yield ['Médico responsable', 'Estudios', 'Ingreso c/IVA', 'Ingreso s/IVA', 'Costo', 'Utilidad', 'Margen %'];
        foreach ($report['byDoctor'] as $r) {
            yield [$r['name'], $r['studies'], $this->n($r['amount']), $this->n($r['net']), $this->n($r['costo']), $this->n($r['utilidad']), $r['margen']];
        }
        yield [];
        yield ['Servicio / procedimiento', 'Cantidad', 'Ingreso c/IVA', 'Ingreso s/IVA', 'Costo', 'Utilidad', 'Margen %'];
        foreach ($report['byProcedure'] as $r) {
            yield [$r['name'], $r['services'], $this->n($r['amount']), $this->n($r['net']), $this->n($r['costo']), $this->n($r['utilidad']), $r['margen']];
        }
    }

    private function csvResidentes(array $report): iterable
    {
        yield ['Residente', 'Grado', 'Programa', 'Volumen', 'Calificadas', 'Promedio', 'Mediana',
            'Mín', 'Máx', 'Excelente(>=90)', 'Aprobado(60-89)', 'Reprobado(<60)', 'Tasa corrección %', 'Tiempo prom (min)'];
        foreach ($report['rows'] as $r) {
            yield [$r['name'], $r['grade_level'], $r['program'], $r['volume'], $r['graded'],
                $r['avg'] ?? '', $r['median'] ?? '', $r['min'] ?? '', $r['max'] ?? '',
                $r['excelente'], $r['aprobado'], $r['reprobado'], $r['correction_rate'], $r['avg_minutes'] ?? ''];
        }
        yield [];
        yield ['Residentes', $report['totals']['residentes']];
        yield ['Prácticas', $report['totals']['practicas']];
        yield ['Calificadas', $report['totals']['calificadas']];
        yield ['Promedio global', $report['totals']['promedio_global'] ?? ''];
    }

    /**
     * SU PROPIO layout — la TERCERA PATA del tipo nuevo. Integrar un reporte al motor son
     * tres toques: la clave en `TYPES`, el brazo en el `match` de `build()` y esta rama. En
     * el sistema hermano se hicieron los dos primeros y el export de este reporte caía al
     * layout de FACTURAS, buscando claves que este arreglo no tiene. Como `csvRows()` no
     * tiene `default`, olvidarla revienta la prueba en vez de exportar el reporte de otro.
     */
    private function csvSinMedico(array $report): iterable
    {
        yield ['ID Procedimiento', 'Fecha', 'Hora', 'Estado', 'Expediente', 'Paciente', 'Teléfono',
            'Unidad', 'Dependencia', 'Servicio', 'Técnico / operador', 'Motivo capturado',
            'Refiere (texto de la hoja de ingreso)', 'Referido por (expediente)'];
        foreach ($report['rows'] as $r) {
            yield [$r['id'], $r['date'], $r['time'], $r['status'], $r['patient_id'], $r['patient'],
                $r['phone'], $r['branch'], $r['payer'], $r['service'], $r['operator'],
                $r['reason'] !== '' ? $r['reason'] : 'SIN MOTIVO CAPTURADO',
                $r['admission_referrer'], $r['patient_referrer']];
        }
        yield [];
        yield ['RESUMEN POR MES (más reciente primero)'];
        yield ['Mes', 'Sin médico', 'Con motivo', 'Sin motivo'];
        foreach ($report['byMonth'] as $m) {
            yield [$m['label'], $m['total'], $m['with_reason'], $m['without_reason']];
        }
        yield [];
        yield ['Procedimientos sin médico que envía', $report['totals']['total']];
        yield ['Con motivo capturado', $report['totals']['with_reason']];
        yield ['Sin motivo capturado', $report['totals']['without_reason']];
        yield ['Pacientes distintos', $report['totals']['patients']];
        yield ['De ellos, cancelados (se incluyen a propósito)', $report['totals']['canceled']];
    }

    /**
     * SU PROPIO layout — la tercera pata del tipo nuevo (clave + brazo del `match` + esta
     * rama). El encabezado dice AL DÍA DE HOY porque este reporte no tiene rango: un CSV
     * de pasivo sin esa aclaración se archiva como si fuera del periodo filtrado.
     */
    private function csvPuntos(array $report): iterable
    {
        yield ['PASIVO DEL PROGRAMA DE PUNTOS — AL DÍA DE HOY (este reporte NO tiene rango de fechas)'];
        yield ['Pasivo total (puntos)', $this->n($report['liability'])];
        yield ['Equivalente en pesos (1 punto = $'.number_format($report['point_value'], 2).')',
            $this->n($report['liability'] * $report['point_value'])];
        yield ['Clientes con saldo', $report['clients_with_balance']];
        yield ['Tarjetas emitidas', $report['cards_total']];
        yield ['Tarjetas activas', $report['cards_active']];
        yield [];
        yield ['CLIENTES CON SALDO (mayor primero)'];
        yield ['Expediente', 'Paciente', 'Saldo (pts)', 'Último movimiento'];
        foreach ($report['top'] as $r) {
            yield [$r['patient_id'], $r['name'], $this->n($r['balance']), $r['last_movement'] ?? ''];
        }
        yield [];
        yield ['HISTÓRICO POR MES (más reciente primero)'];
        yield ['Mes', 'Otorgados', 'Usados', 'Neto', 'Movimientos'];
        foreach ($report['by_month'] as $m) {
            yield [$m['label'], $this->n($m['granted']), $this->n($m['used']), $this->n($m['net']), $m['movements']];
        }
    }

    /**
     * SU PROPIO layout — la TERCERA PATA del tipo nuevo (clave en `TYPES` + brazo del `match`
     * + esta rama). Sin ella, `csvRows()` no tiene `default` y la prueba truena en vez de
     * exportar el layout de facturas buscando claves que este arreglo no tiene.
     *
     * El CSV sale en el mismo orden en que se lee el reporte: primero el resumen semanal (la
     * pregunta de la clínica: cuántas asistieron), luego qué terapia se dio, y al final la
     * agenda renglón por renglón. Las columnas dicen CITADAS y ASISTIERON por separado: quien
     * archive este CSV tiene que poder distinguirlas seis meses después.
     */
    private function csvTerapias(array $report): iterable
    {
        $t = $report['totals'];
        yield ['REPORTE SEMANAL DE TERAPIAS DE REHABILITACIÓN'];
        yield ['Periodo', $report['period']];
        yield ['Sesiones citadas', $t['sessions']];
        yield ['Sesiones que sí se dieron (asistencias)', $t['attended']];
        yield ['Inasistencias', $t['missed']];
        yield ['Pacientes distintas que asistieron', $t['patients']];
        yield ['Pacientes distintas citadas', $t['patients_scheduled']];
        yield ['Tipos de terapia impartidos', $t['types']];
        yield ['% de asistencia', $t['attendance_rate']];
        yield [];
        yield ['POR SEMANA (más reciente primero)'];
        yield ['Semana', 'Del', 'Al', 'Citadas', 'Asistieron', 'Faltaron', 'Pacientes distintas', 'Terapias que se dieron'];
        foreach ($report['byWeek'] as $w) {
            $detalle = implode(' · ', array_map(fn ($x) => "{$x['name']}: {$x['attended']}", $w['types']));
            yield [$w['label'], $w['week_start'], $w['week_end'], $w['sessions'], $w['attended'],
                $w['missed'], $w['patients'], $detalle];
        }
        yield [];
        yield ['QUÉ TERAPIA SE DIO'];
        yield ['Tipo de terapia', 'Citadas', 'Asistieron', 'Faltaron', 'Pacientes distintas'];
        foreach ($report['byType'] as $r) {
            yield [$r['name'], $r['sessions'], $r['attended'], $r['missed'], $r['patients']];
        }
        yield [];
        yield ['AGENDA DEL PERIODO (cronológica)'];
        yield ['Fecha', 'Hora', 'Expediente', 'Paciente', 'Teléfono', 'Terapia', 'Sesión',
            'Asistió', 'Terapeuta', 'Unidad', 'Procedimiento', 'Notas'];
        foreach ($report['rows'] as $r) {
            yield [$r['date'], $r['time'], $r['patient_id'], $r['patient'], $r['phone'], $r['therapy'],
                $r['session_number'], $r['attended'] ? 'Sí' : 'No', $r['therapist'], $r['branch'],
                $r['study_id'], $r['notes']];
        }
    }
}
