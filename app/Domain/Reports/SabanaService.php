<?php

namespace App\Domain\Reports;

use App\Enums\StudyStatus;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * SÁBANA — el ÚNICO motor de montos del módulo de reportes, portado del legacy
 * `ReporteController::sabanaAction()` (el MODELO está en las líneas 556-570 de
 * el código del sistema anterior).
 *
 * POR QUÉ EXISTE: antes, en la clínica, cada reporte inventaba su aritmética —
 * el de departamento sumaba `payment_categories.amount × 1.16`, el directivo dividía
 * `payments.total` entre los estudios del pago, rentabilidad tomaba el ingreso de
 * `study_costs.price` (catálogo, no caja) y la sábana usaba una cuarta fórmula. Cuatro
 * reportes del mismo periodo daban cuatro números distintos y ninguno cuadraba con el
 * cajón. Ahora todos los reportes de monto se AGREGAN de estas líneas, así que no pueden
 * discrepar — y hay una prueba que lo exige.
 *
 * MODELO (idéntico al legacy):
 *   · Universo: estudios NO cancelados del rango (espejo de la lista de trabajo).
 *     Aparecen PAGADOS y PENDIENTES.
 *   · Una línea por (estudio, servicio asignado) — la pivote `study_study_type` es la
 *     fuente de verdad de los servicios del estudio.
 *   · Monto del estudio:
 *       PAGADO    → lo REAL en caja: SUM(payments.total) del estudio (ya con descuentos e
 *                   IVA), repartido entre sus servicios en proporción a su precio.
 *       PENDIENTE → la CUENTA del estudio con su IVA por tasa (StudyAccountService): lo
 *                   mismo que le pedirá la caja (en desglosada, cargos vigentes + cafetería).
 *   · Subtotal/IVA de la línea (F2): si TODO el estudio va al 16 % (cobros viejos incluidos:
 *     renglón sin tasa = servicio al 16 %), subtotal = total ÷ 1.16 como siempre. Con tasas
 *     mezcladas (medicamentos 0 %) el subtotal del ESTUDIO es el neto real (cobrado: subtotal
 *     − descuento de sus pagos; pendiente: base de la cuenta) y se reparte igual que el total,
 *     con la última línea absorbiendo el redondeo.
 *   · La ÚLTIMA línea de cada estudio absorbe el redondeo, para que la suma de las líneas
 *     cuadre EXACTO con el comprobante (repartir centavos descuadra la caja).
 *
 * Precio de reparto: `study_costs.price` (precio pactado del estudio) → `price_list.price`
 * (catálogo por servicio/dependencia) → 0. NO se usa `payment_categories`: se deriva de
 * `study_costs` aplicando el MISMO factor de descuento a todas las líneas, así que las
 * proporciones son idénticas y es una fuente menos que mantener.
 *
 * Un pago puede cubrir varios estudios (pivote `payment_study`): su total se prorratea
 * entre ellos ANTES de repartirlo entre los servicios de cada uno.
 */
final class SabanaService
{
    private const IVA = 1.16;

    public function __construct(private readonly \App\Services\StudyAccountService $account) {}

    /**
     * Memoria por petición: productividad, departamentos, directivo, rentabilidad y
     * facturas piden la MISMA sábana. Sin esto se recalcularía cinco veces.
     *
     * @var array<string, array{lines: list<array<string,mixed>>, totals: array<string,mixed>}>
     */
    private array $memo = [];

    /**
     * @return array{lines: list<array<string,mixed>>, totals: array<string,mixed>}
     */
    public function build(ReportFilters $filters): array
    {
        return $this->memo[$filters->cacheKey()] ??= $this->compute($filters);
    }

    /**
     * @return array{lines: list<array<string,mixed>>, totals: array<string,mixed>}
     */
    private function compute(ReportFilters $filters): array
    {
        $rows = $this->spine($filters);

        if ($rows->isEmpty()) {
            return ['lines' => [], 'totals' => $this->emptyTotals()];
        }

        $studyIds = $rows->pluck('study_id')->unique()->values()->all();
        $paidByStudy = $this->paidByStudy($studyIds);
        $paidNet = $this->paidNetByStudy($studyIds);
        $pendingAccount = $this->pendingAccounts(array_values(array_diff($studyIds, array_keys($paidByStudy))));
        $folioByStudy = $this->folioByStudy($studyIds);

        // Peso y nº de líneas por estudio (para el reparto proporcional).
        $rawByLine = [];
        $sumRaw = [];
        $lineCount = [];
        foreach ($rows as $i => $r) {
            $raw = (float) ($r->study_price ?? 0);
            if ($raw <= 0) {
                $raw = (float) ($r->list_price ?? 0);
            }
            $rawByLine[$i] = $raw;
            $sumRaw[$r->study_id] = ($sumRaw[$r->study_id] ?? 0) + $raw;
            $lineCount[$r->study_id] = ($lineCount[$r->study_id] ?? 0) + 1;
        }

        $lines = [];
        $seen = [];
        $distributed = [];
        $distributedNet = [];
        $totals = $this->emptyTotals();

        foreach ($rows as $i => $r) {
            $sid = (int) $r->study_id;
            $isPaid = array_key_exists($sid, $paidByStudy);
            $seen[$sid] = ($seen[$sid] ?? 0) + 1;
            $isLast = $seen[$sid] === $lineCount[$sid];

            // Monto objetivo del ESTUDIO: lo real en caja si está pagado; catálogo si no.
            $target = $isPaid
                ? round((float) $paidByStudy[$sid], 2)
                : $pendingAccount[$sid]['total'];
            // Neto (s/IVA) del estudio y si todo va al 16 % (entonces manda ÷ 1.16 de siempre).
            $net = $isPaid ? $paidNet[$sid]['net'] : $pendingAccount[$sid]['net'];
            $uniforme = $isPaid ? $paidNet[$sid]['uniforme'] : $pendingAccount[$sid]['uniforme'];
            // Paquete sin renglón de costo con precio: la caja lo reconstruye de la lista al
            // cobrar (defensa del cobro en $0), así que la cuenta por cobrar es la lista × 1.16.
            if (! $isPaid && ! $pendingAccount[$sid]['desglosada'] && $target <= 0 && $sumRaw[$sid] > 0) {
                $target = round((float) $sumRaw[$sid] * self::IVA, 2);
                $uniforme = true;
            }

            $total = $sumRaw[$sid] > 0
                ? round($target * ($rawByLine[$i] / $sumRaw[$sid]), 2)
                : round($target / max($lineCount[$sid], 1), 2);

            $distributed[$sid] = ($distributed[$sid] ?? 0) + $total;
            if ($isLast) {
                // La última línea absorbe el redondeo: Σ líneas == comprobante, al centavo.
                $total = round($total + ($target - $distributed[$sid]), 2);
            }

            $mark = '';
            if ($isPaid && $target <= 0) {
                $mark = 'COBRO SIN IMPORTE';
            } elseif (! $isPaid && $target <= 0) {
                $mark = 'SIN PRECIO EN CATÁLOGO';
            }

            if ($uniforme) {
                $subtotal = round($total / self::IVA, 2);
            } else {
                $subtotal = $sumRaw[$sid] > 0
                    ? round($net * ($rawByLine[$i] / $sumRaw[$sid]), 2)
                    : round($net / max($lineCount[$sid], 1), 2);
                $distributedNet[$sid] = ($distributedNet[$sid] ?? 0) + $subtotal;
                if ($isLast) {
                    $subtotal = round($subtotal + (round($net, 2) - $distributedNet[$sid]), 2);
                }
            }
            $date = Carbon::parse($r->study_date);

            $lines[] = [
                'study_id' => $sid,
                'date' => $date->toDateString(),
                // Hora formateada en SERVIDOR: el cliente no reinterpreta zonas horarias
                // (Eloquent serializa a UTC y las 09:00 se pintarían 15:00).
                'time' => $date->format('H:i'),
                'folio' => $folioByStudy[$sid] ?? '',
                'patient' => $this->patientName($r),
                'study_type_id' => (int) $r->study_type_id,
                'service' => (string) $r->service,
                'modality_id' => $r->modality_id !== null ? (int) $r->modality_id : null,
                'modality' => $r->modality ?? '—',
                'branch' => $r->branch ?? '—',
                'payer' => $r->payer ?? '—',
                'surgeon' => $r->surgeon ?? '—',
                'operator' => $r->operator ?? '—',
                'doctor' => $r->doctor ?? '—',
                'study_status' => StudyStatus::tryFrom((int) $r->status)?->label() ?? '—',
                'doctor_fee' => round((float) ($r->doctor_fee ?? 0), 2),
                'technician_fee' => round((float) ($r->technician_fee ?? 0), 2),
                'material_cost' => round((float) ($r->material_cost ?? 0), 2),
                'price_subtotal' => $subtotal,
                'iva' => round($total - $subtotal, 2),
                'price_total' => $total,
                'status' => $isPaid ? 'Pagado' : 'Pendiente',
                'mark' => $mark,
            ];

            $totals['total'] += $total;
            $isPaid ? $totals['paid'] += $total : $totals['pending'] += $total;
            $totals['doctor_fees'] += (float) ($r->doctor_fee ?? 0);
            $totals['technician_fees'] += (float) ($r->technician_fee ?? 0);
            $totals['material_costs'] += (float) ($r->material_cost ?? 0);
        }

        $totals['lines'] = count($lines);
        $totals['studies'] = count($studyIds);
        foreach (['total', 'paid', 'pending', 'doctor_fees', 'technician_fees', 'material_costs'] as $k) {
            $totals[$k] = round($totals[$k], 2);
        }

        return ['lines' => $lines, 'totals' => $totals];
    }

    /**
     * ESPINA DORSAL: una fila por (estudio, servicio asignado) con su precio pactado y su
     * precio de catálogo por dependencia.
     */
    private function spine(ReportFilters $filters): Collection
    {
        $query = DB::table('study_study_type as sst')
            ->join('studies', 'studies.id', '=', 'sst.study_id')
            ->join('study_types as st', 'st.id', '=', 'sst.study_type_id')
            ->leftJoin('patients as pa', 'pa.id', '=', 'studies.patient_id')
            ->leftJoin('branches as br', 'br.id', '=', 'studies.branch_id')
            ->leftJoin('payers as py', 'py.id', '=', 'studies.payer_id')
            ->leftJoin('modalities as mo', 'mo.id', '=', 'st.modality_id')
            ->leftJoin('users as su', 'su.id', '=', 'studies.radiologist_id')
            // MÉDICO RESPONSABLE, segunda fuente: el cirujano de la cirugía ligada.
            //
            // En una clínica quirúrgica el responsable del procedimiento es quien opera, y ese
            // dato vive en el catálogo quirúrgico, que NO exige cuenta de usuario. Cuando el
            // cirujano no tiene cuenta, `studies.radiologist_id` queda nulo y toda la columna
            // salía «—» aunque cada cirugía tuviera cirujano: sábana, productividad,
            // rentabilidad y directivo agrupaban el mes entero bajo un solo renglón sin nombre.
            // El `unique(study_id|study_type_id)` del final protege de duplicar líneas si
            // alguna vez hubiera más de una cirugía por estudio.
            ->leftJoin('surgeries as sx', 'sx.study_id', '=', 'studies.id')
            ->leftJoin('surgeons as sgn', 'sgn.id', '=', 'sx.surgeon_id')
            ->leftJoin('users as op', 'op.id', '=', 'studies.technician_id')
            ->leftJoin('doctors as dr', 'dr.id', '=', 'studies.doctor_id')
            ->leftJoin('study_costs as sc', function ($j) {
                $j->on('sc.study_id', '=', 'sst.study_id')
                    ->on('sc.study_type_id', '=', 'sst.study_type_id');
            })
            ->leftJoin('price_list as pl', function ($j) {
                $j->on('pl.study_type_id', '=', 'sst.study_type_id')
                    ->on('pl.payer_id', '=', 'studies.payer_id');
            })
            // Universo del legacy: TODO menos los cancelados.
            ->where('studies.status', '!=', StudyStatus::CANCELADO->value)
            ->select(
                'studies.id as study_id',
                'studies.study_date',
                'studies.status',
                'sst.study_type_id',
                'st.name as service',
                'st.modality_id',
                'mo.name as modality',
                'br.name as branch',
                'py.name as payer',
                DB::raw('COALESCE(su.name, sgn.name) as surgeon'),
                'op.name as operator',
                'dr.name as doctor',
                'pa.first_name',
                'pa.paternal_last_name',
                'pa.maternal_last_name',
                'sc.price as study_price',
                'sc.doctor_fee',
                'sc.technician_fee',
                'sc.material_cost',
                'pl.price as list_price',
            )
            ->orderByDesc('studies.study_date')
            ->orderByDesc('studies.id')
            ->orderBy('sst.study_type_id');

        $filters->applyToStudies($query, 'studies', 'st');

        // Dedup por (estudio, servicio): el catálogo puede traer más de una fila para el
        // mismo par y multiplicaría las líneas (salvaguarda heredada del legacy).
        return $query->get()->unique(fn ($r) => $r->study_id.'|'.$r->study_type_id)->values();
    }

    /**
     * Cobrado real por estudio (c/IVA, con descuentos). Si un pago cubre varios estudios se
     * prorratea entre ellos para no inflar ninguno.
     *
     * @param  int[]  $studyIds
     * @return array<int,float>
     */
    private function paidByStudy(array $studyIds): array
    {
        return DB::table('payment_study as ps')
            ->join('payments as p', 'p.id', '=', 'ps.payment_id')
            ->joinSub(
                DB::table('payment_study')->select('payment_id', DB::raw('COUNT(*) as n'))->groupBy('payment_id'),
                'cnt',
                'cnt.payment_id',
                '=',
                'p.id'
            )
            ->whereIn('ps.study_id', $studyIds)
            ->groupBy('ps.study_id')
            ->select('ps.study_id', DB::raw('SUM(p.total / cnt.n) as paid'))
            ->pluck('paid', 'study_id')
            ->map(fn ($v) => (float) $v)
            ->all();
    }

    /**
     * F2 · Neto cobrado por estudio (subtotal − descuento de sus pagos, prorrateado igual que el
     * total) y si TODOS sus renglones van al 16 % (un renglón viejo sin tasa cuenta como 16 %).
     *
     * @param  int[]  $studyIds
     * @return array<int, array{net: float, uniforme: bool}>
     */
    private function paidNetByStudy(array $studyIds): array
    {
        $net = DB::table('payment_study as ps')
            ->join('payments as p', 'p.id', '=', 'ps.payment_id')
            ->joinSub(
                DB::table('payment_study')->select('payment_id', DB::raw('COUNT(*) as n'))->groupBy('payment_id'),
                'cnt', 'cnt.payment_id', '=', 'p.id'
            )
            ->whereIn('ps.study_id', $studyIds)
            ->groupBy('ps.study_id')
            ->select('ps.study_id', DB::raw('SUM((p.subtotal - p.discount_amount) / cnt.n) as net'))
            ->pluck('net', 'study_id');

        // Estudios con algún renglón cobrado a una tasa distinta de 16 %.
        $mixtos = DB::table('payment_study as ps')
            ->join('payment_categories as pc', 'pc.payment_id', '=', 'ps.payment_id')
            ->whereIn('ps.study_id', $studyIds)
            ->whereNotNull('pc.iva_rate')
            ->where('pc.iva_rate', '!=', 0.16)
            ->where('pc.amount', '>', 0)
            ->distinct()
            ->pluck('ps.study_id')
            ->map(fn ($v) => (int) $v)
            ->all();

        $out = [];
        foreach ($net as $sid => $v) {
            $out[(int) $sid] = ['net' => (float) $v, 'uniforme' => ! in_array((int) $sid, $mixtos, true)];
        }

        return $out;
    }

    /**
     * F2 · Cuenta por cobrar de los estudios SIN pago: la misma que armará la caja.
     *
     * @param  int[]  $studyIds
     * @return array<int, array{total: float, net: float, uniforme: bool}>
     */
    private function pendingAccounts(array $studyIds): array
    {
        $out = [];
        foreach (\App\Models\Study::with(['costs.studyType', 'studyTypes'])->whereIn('id', $studyIds)->get() as $study) {
            $p = $this->account->preview($study);
            $tasas = collect($p['breakdown'])->pluck('rate')->map(fn ($r) => \App\Support\Iva::key((float) $r))->unique();
            $out[(int) $study->id] = [
                'total' => $p['total'],
                'net' => $p['subtotal'],
                'uniforme' => $tasas->isEmpty() || $tasas->values()->all() === ['0.1600'],
                'desglosada' => $p['billing_mode'] === 'desglosada',
            ];
        }

        return $out;
    }

    /**
     * Folio de la nota de venta por estudio (trazabilidad del impreso: todo cobro impreso
     * lleva folio — transversal obligatorio del auditor).
     *
     * @param  int[]  $studyIds
     * @return array<int,string>
     */
    private function folioByStudy(array $studyIds): array
    {
        return DB::table('payment_study as ps')
            ->join('payments as p', 'p.id', '=', 'ps.payment_id')
            ->whereIn('ps.study_id', $studyIds)
            ->whereNotNull('p.receipt_folio')
            ->groupBy('ps.study_id')
            ->select('ps.study_id', DB::raw('MAX(p.receipt_folio) as folio'))
            ->pluck('folio', 'study_id')
            ->map(fn ($v) => (string) $v)
            ->all();
    }

    private function patientName(object $row): string
    {
        $apellidos = trim(implode(' ', array_filter([
            $row->paternal_last_name ?? null,
            $row->maternal_last_name ?? null,
        ])));
        $nombre = trim((string) ($row->first_name ?? ''));

        return trim(implode(', ', array_filter([$apellidos, $nombre]))) ?: '—';
    }

    private function emptyTotals(): array
    {
        return [
            'lines' => 0,
            'studies' => 0,
            'total' => 0.0,
            'paid' => 0.0,
            'pending' => 0.0,
            'doctor_fees' => 0.0,
            'technician_fees' => 0.0,
            'material_costs' => 0.0,
        ];
    }
}
