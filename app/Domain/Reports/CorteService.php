<?php

namespace App\Domain\Reports;

use App\Enums\PaymentMethod;
use App\Enums\StudyStatus;
use App\Models\Patient;
use App\Models\Payment;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * CORTE — portado del legacy `ReporteController::corteAction()` (líneas 181-289 de
 * el código del sistema anterior):
 * cobros por usuario × forma de pago, resumen por dependencia y clientes pendientes.
 *
 * El desglose por forma de pago sale de `payment_tenders` (el split REAL del cobro), no del
 * `payment_method` dominante — un cobro puede liquidarse con varias formas.
 *
 * COBRADO vs NO COBRADO: hay formas de pago con las que la VENTA es completa pero NO entra
 * dinero a la caja. Sumarlas al efectivo inflaba el cajón, así que se reportan aparte — ver
 * `NOT_COLLECTED_METHODS`.
 */
final class CorteService
{
    /**
     * Formas de pago que NO entran a caja: la venta cuenta, el dinero no.
     *
     * LISTA EXTENSIBLE — es el ÚNICO punto que hay que tocar para esto. La clave `puntos`
     * («Puntos (canje)» de la Tarjeta de Cliente Frecuente, M6 del paquete del 22-ago-2026)
     * ya está contemplada: en cuanto `PaymentMethod` la declare, el corte la desglosa sola
     * en «No cobrado», sin rediseñar nada. Una forma de pago futura se suma agregando su
     * clave aquí.
     *
     * @var string[]
     */
    public const NOT_COLLECTED_METHODS = [
        'cortesia',         // PaymentMethod::CORTESIA
        'credito_convenio', // PaymentMethod::CREDITO (pago posterior, convenios)
        'puntos',           // «Puntos (canje)» — pendiente de existir en PaymentMethod (M6)
    ];

    public function build(ReportFilters $filters): array
    {
        $payments = $this->payments($filters);
        $invoicedIds = $this->stampedPaymentIds($payments->pluck('id')->all());

        $byMethod = [];   // método => ['count' => n, 'total' => x]
        $byCashier = [];  // cajero => ['total','count','methods']
        $byBranch = [];
        $byPayer = [];    // dependencia => ['total','studies','patients']
        $detail = [];
        $grand = 0.0;
        $invoicedTotal = 0.0;
        $toInvoiceTotal = 0.0;
        $discountAmount = 0.0;
        $discountCount = 0;

        foreach ($payments as $p) {
            $total = round((float) $p->total, 2);
            $grand += $total;
            $isInvoiced = isset($invoicedIds[$p->id]);
            $isInvoiced ? $invoicedTotal += $total : $toInvoiceTotal += $total;

            if ($p->discount_reason_id && (float) $p->discount_amount > 0) {
                $discountCount++;
                $discountAmount += (float) $p->discount_amount;
            }

            $cashier = $p->collectedBy->name ?? '—';
            $branch = $p->branch->name ?? '—';

            $byCashier[$cashier] ??= ['cashier' => $cashier, 'count' => 0, 'total' => 0.0, 'methods' => []];
            $byCashier[$cashier]['count']++;
            $byCashier[$cashier]['total'] += $total;

            $byBranch[$branch] ??= ['branch' => $branch, 'count' => 0, 'total' => 0.0];
            $byBranch[$branch]['count']++;
            $byBranch[$branch]['total'] += $total;

            $tenderLines = $this->tenderLines($p);
            foreach ($tenderLines as $line) {
                $method = $line['method'];
                $byMethod[$method] ??= ['method' => $method, 'count' => 0, 'total' => 0.0];
                $byMethod[$method]['count']++;
                $byMethod[$method]['total'] += $line['amount'];

                $byCashier[$cashier]['methods'][$method] ??= ['method' => $method, 'count' => 0, 'total' => 0.0];
                $byCashier[$cashier]['methods'][$method]['count']++;
                $byCashier[$cashier]['methods'][$method]['total'] += $line['amount'];
            }

            // El pago puede cubrir varios estudios: se prorratea entre sus dependencias.
            $studies = $p->studies;
            $n = max($studies->count(), 1);
            foreach ($studies as $s) {
                $payer = $s->payer->name ?? '—';
                $byPayer[$payer] ??= ['payer' => $payer, 'studies' => 0, 'patients' => [], 'total' => 0.0];
                $byPayer[$payer]['studies']++;
                $byPayer[$payer]['patients'][$s->patient_id] = true;
                $byPayer[$payer]['total'] += $total / $n;
            }

            $study = $studies->first();
            $detail[] = [
                'payment_id' => (int) $p->id,
                'folio' => $p->receipt_folio ? (string) $p->receipt_folio : '—',
                // Fecha y hora formateadas en SERVIDOR (el corte se cuadra contra el cajón local).
                'date' => $p->created_at?->toDateTimeString(),
                'cashier' => $cashier,
                'branch' => $branch,
                'patient' => $this->patientName($study?->patient),
                'service' => $study ? $study->studyTypes->pluck('name')->implode(', ') : '',
                'payer' => $study?->payer?->name ?? '—',
                'method' => collect($tenderLines)
                    ->map(fn ($l) => PaymentMethod::labelFor($l['method']))->unique()->implode(' + '),
                'invoice' => $isInvoiced ? 'CFDI' : '—',
                'discount' => round((float) $p->discount_amount, 2),
                'discount_reason' => $p->discountReason?->name ?? '—',
                'total' => $total,
            ];
        }

        [$collected, $notCollected] = $this->splitMethods($byMethod);
        $pending = $this->pending($filters);

        $collectedTotal = round(array_sum(array_column($collected, 'total')), 2);
        $notCollectedTotal = round(array_sum(array_column($notCollected, 'total')), 2);
        $pendingTotal = round(array_sum(array_column($pending, 'total')), 2);

        return [
            'detail' => $detail,
            'byCashier' => array_values(array_map(function (array $c) {
                $c['total'] = round($c['total'], 2);
                $c['methods'] = array_values(array_map(fn ($m) => [
                    'method' => PaymentMethod::labelFor($m['method']) ?: $m['method'],
                    'count' => $m['count'],
                    'total' => round($m['total'], 2),
                    'collected' => ! in_array($m['method'], self::NOT_COLLECTED_METHODS, true),
                ], $c['methods']));

                return $c;
            }, $byCashier)),
            'collected' => $collected,
            'notCollected' => $notCollected,
            'byBranch' => array_values(array_map(fn ($b) => [...$b, 'total' => round($b['total'], 2)], $byBranch)),
            'byPayer' => array_values(array_map(fn ($r) => [
                'payer' => $r['payer'],
                'studies' => $r['studies'],
                'patients' => count($r['patients']),
                'total' => round($r['total'], 2),
            ], $byPayer)),
            'pending' => $pending,
            'totals' => [
                'payments' => $payments->count(),
                // INVARIANTE del corte: cobrado + no cobrado == total de los cobros.
                'collected' => $collectedTotal,
                'not_collected' => $notCollectedTotal,
                'total' => round($grand, 2),
                'invoiced' => round($invoicedTotal, 2),
                'to_invoice' => round($toInvoiceTotal, 2),
                'pending' => $pendingTotal,
                'sales' => round($grand + $pendingTotal, 2),
                'discount_count' => $discountCount,
                'discount_amount' => round($discountAmount, 2),
            ],
        ];
    }

    /**
     * Pagos del periodo con los filtros aplicados. El rango del corte se mide sobre
     * `payments.created_at` (cuándo entró el dinero), como en el legacy, con `whereDate` en
     * AMBOS extremos: es un TIMESTAMP y el último día se perdería a partir de las 00:01.
     */
    private function payments(ReportFilters $filters): Collection
    {
        $query = DB::table('payments')
            ->whereDate('payments.created_at', '>=', $filters->startDate)
            ->whereDate('payments.created_at', '<=', $filters->endDate)
            ->when($filters->branchId, fn ($q, $b) => $q->where('payments.branch_id', $b))
            ->when($filters->paymentMethods, fn ($q) => $q->where(fn ($w) => $w
                ->whereExists(fn ($x) => $x->from('payment_tenders as pt_f')
                    ->whereColumn('pt_f.payment_id', 'payments.id')
                    ->whereIn('pt_f.method', $filters->paymentMethods))
                // Cobros viejos sin `payment_tenders`: caen al método dominante del pago.
                ->orWhere(fn ($x) => $x
                    ->whereIn('payments.payment_method', $filters->paymentMethods)
                    ->whereNotExists(fn ($y) => $y->from('payment_tenders as pt_g')
                        ->whereColumn('pt_g.payment_id', 'payments.id')))));

        $filters->applyStudyScopeToPayments($query);

        $ids = $query->orderBy('payments.created_at')->pluck('payments.id');

        if ($ids->isEmpty()) {
            return collect();
        }

        return Payment::query()
            ->whereIn('id', $ids)
            ->with([
                'tenders:id,payment_id,method,amount',
                'collectedBy:id,name',
                'branch:id,name',
                'discountReason:id,name',
                'studies:id,patient_id,payer_id',
                'studies.payer:id,name',
                'studies.patient:id,first_name,paternal_last_name,maternal_last_name',
                'studies.studyTypes:id,name',
            ])
            ->orderBy('created_at')
            ->get();
    }

    /**
     * Líneas de forma de pago de un cobro, ajustadas para que sumen EXACTO el total del
     * pago: el CAMBIO (efectivo entregado de más) se descuenta del efectivo — el dinero que
     * se devuelve no es venta — y cualquier diferencia restante se ajusta en la primera
     * línea. Sin este ajuste, «cobrado + no cobrado» no cuadraría con los cobros.
     *
     * @return list<array{method:string,amount:float}>
     */
    private function tenderLines(Payment $payment): array
    {
        $total = round((float) $payment->total, 2);

        $lines = $payment->tenders->isNotEmpty()
            ? $payment->tenders->map(fn ($t) => ['method' => (string) $t->method, 'amount' => round((float) $t->amount, 2)])->values()->all()
            : [['method' => (string) $payment->payment_method, 'amount' => $total]];

        $sum = round(array_sum(array_column($lines, 'amount')), 2);
        $excess = round($sum - $total, 2);

        if ($excess > 0) {
            // El cambio sale primero del efectivo; si no alcanza, de las demás líneas.
            $order = array_keys($lines);
            usort($order, fn ($a, $b) => ($lines[$b]['method'] === PaymentMethod::EFECTIVO->value ? 1 : 0)
                <=> ($lines[$a]['method'] === PaymentMethod::EFECTIVO->value ? 1 : 0));
            foreach ($order as $i) {
                if ($excess <= 0) {
                    break;
                }
                $take = min($lines[$i]['amount'], $excess);
                $lines[$i]['amount'] = round($lines[$i]['amount'] - $take, 2);
                $excess = round($excess - $take, 2);
            }
        } elseif ($excess < 0 && $lines) {
            // Datos antiguos con tenders que no cubren el total: se ajusta en la primera.
            $lines[0]['amount'] = round($lines[0]['amount'] - $excess, 2);
        }

        return array_values(array_filter($lines, fn ($l) => $l['amount'] > 0 || count($lines) === 1));
    }

    /**
     * Separa el desglose por forma de pago en COBRADO (entra a caja) y NO COBRADO (cortesía,
     * crédito de convenio y —cuando exista— canje de puntos).
     *
     * @return array{0:list<array<string,mixed>>,1:list<array<string,mixed>>}
     */
    private function splitMethods(array $byMethod): array
    {
        $collected = [];
        $notCollected = [];

        foreach ($byMethod as $method => $row) {
            $out = [
                'method' => $method,
                'label' => PaymentMethod::labelFor($method) ?: $method,
                'count' => $row['count'],
                'total' => round($row['total'], 2),
            ];
            in_array($method, self::NOT_COLLECTED_METHODS, true)
                ? $notCollected[] = $out
                : $collected[] = $out;
        }

        usort($collected, fn ($a, $b) => $b['total'] <=> $a['total']);
        usort($notCollected, fn ($a, $b) => $b['total'] <=> $a['total']);

        return [$collected, $notCollected];
    }

    /**
     * Clientes pendientes de pago: estudios del rango (no cancelados) SIN ningún cobro,
     * valuados con su CUENTA c/IVA por tasa (F2) — la cuenta por cobrar del periodo.
     */
    private function pending(ReportFilters $filters): array
    {
        $query = DB::table('studies')
            ->leftJoin('patients as pa', 'pa.id', '=', 'studies.patient_id')
            ->leftJoin('branches as br', 'br.id', '=', 'studies.branch_id')
            ->leftJoin('payers as py', 'py.id', '=', 'studies.payer_id')
            ->leftJoin('doctors as dr', 'dr.id', '=', 'studies.doctor_id')
            ->where('studies.status', '!=', StudyStatus::CANCELADO->value)
            ->whereNotExists(fn ($q) => $q->from('payment_study as ps_p')->whereColumn('ps_p.study_id', 'studies.id'))
            ->select(
                'studies.id as study_id',
                'studies.study_date',
                'pa.first_name',
                'pa.paternal_last_name',
                'pa.maternal_last_name',
                'br.name as branch',
                'py.name as payer',
                'dr.name as doctor',
            )
            ->orderByDesc('studies.study_date');

        $filters->applyToStudies($query);

        // F2 · La cuenta por cobrar es la CUENTA del estudio con su IVA por tasa (paquete =
        // study_costs × 1.16 como siempre; desglosada = cargos vigentes + cafetería).
        $rows = $query->get();
        $account = app(\App\Services\StudyAccountService::class);
        $totales = \App\Models\Study::with(['costs.studyType', 'studyTypes'])->whereIn('id', $rows->pluck('study_id'))->get()
            ->mapWithKeys(fn ($st) => [(int) $st->id => $account->preview($st)['total']]);

        return $rows->map(fn ($r) => [
            'study_id' => (int) $r->study_id,
            'date' => Carbon::parse($r->study_date)->toDateString(),
            'patient' => $this->patientNameFromRow($r),
            'branch' => $r->branch ?? '—',
            'payer' => $r->payer ?? '—',
            'doctor' => $r->doctor ?? '—',
            'total' => (float) ($totales[(int) $r->study_id] ?? 0),
        ])->all();
    }

    /**
     * @param  int[]  $paymentIds
     * @return array<int,bool>
     */
    private function stampedPaymentIds(array $paymentIds): array
    {
        if (! $paymentIds) {
            return [];
        }

        return DB::table('invoice_payment')
            ->join('invoices', 'invoices.id', '=', 'invoice_payment.invoice_id')
            ->whereIn('invoice_payment.payment_id', $paymentIds)
            ->where('invoices.status', 'stamped')
            ->pluck('invoice_payment.payment_id')
            ->flip()
            ->map(fn () => true)
            ->all();
    }

    private function patientName(?Patient $patient): string
    {
        if (! $patient) {
            return '—';
        }

        return trim(implode(' ', array_filter([
            $patient->paternal_last_name,
            $patient->maternal_last_name,
            $patient->first_name,
        ]))) ?: '—';
    }

    private function patientNameFromRow(object $row): string
    {
        return trim(implode(' ', array_filter([
            $row->paternal_last_name ?? null,
            $row->maternal_last_name ?? null,
            $row->first_name ?? null,
        ]))) ?: '—';
    }
}
