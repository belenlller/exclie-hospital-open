<?php

namespace App\Http\Controllers;

use App\Enums\PaymentMethod;
use App\Models\Payment;
use App\Models\Study;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

/**
 * Corte de caja por cajero (cada quien imprime el suyo). Admin/Administrativo/Recepción
 * pueden ver el de cualquier cajero y el CORTE MAESTRO (todos + todas las unidades).
 *
 * Los montos por forma de pago salen de `payment_tenders` (split real), NO del
 * `payment_method` dominante — para que el desglose efectivo/débito/crédito cuadre con caja.
 */
class CorteController extends Controller
{
    public function index(Request $request)
    {
        $logged = $request->user();
        $puedeVerTodos = Gate::allows('ver-corte-todos');

        $param = $request->query('usuario');
        $maestro = $puedeVerTodos && $param === 'maestro';

        $target = $logged;
        if (! $maestro && $param && $puedeVerTodos) {
            $otro = User::find((int) $param);
            if ($otro) {
                $target = $otro;
            }
        }
        $userId = $target->id;
        $hoy = Carbon::today();

        // C1 (revisión 2026-11-25): «ver el corte de otros y el maestro» es decisión del cliente,
        // pero DENTRO DE SU UNIDAD. Antes, con `ver-corte-todos`, el corte maestro traía los
        // cobros (con nombre de la paciente) de TODAS las unidades, y `?usuario=<id>` el de un
        // cajero de cualquier unidad. Mismo alcance que facturas y cobros (M4): quien ve todas
        // las unidades sigue viendo todo; quien no, solo la suya. El corte PROPIO no se recorta:
        // es su dinero, cobrado donde lo haya cobrado.
        $alcance = $logged->scopedBranch(null);
        $propio = ! $maestro && $target->id === $logged->id;
        $acotar = ! $propio && $alcance !== null;
        $unidadId = $alcance ?? ($target->branch_id ?? $logged->branch_id);

        // ---- Cobros del día (del cajero, o todos si maestro) ----
        $cobros = Payment::query()
            ->whereDate('created_at', $hoy)
            ->when(! $maestro, fn ($q) => $q->where('collected_by', $userId))
            ->when($acotar, fn ($q) => $q->where('branch_id', $alcance))
            ->with([
                'tenders',
                'collectedBy:id,name',
                'branch:id,name',
                'discountReason:id,name',
                'studies' => fn ($q) => $q->with([
                    'patient:id,first_name,paternal_last_name,maternal_last_name',
                    'payer:id,name',
                    'doctor:id,name',
                    'branch:id,name',
                    'studyTypes:id,name',
                    'costs',
                ]),
            ])
            ->orderBy('created_at')
            ->get();

        // ¿Qué pagos están facturados (CFDI timbrado)?
        $facturadoIds = $cobros->isEmpty() ? collect() : DB::table('invoice_payment')
            ->join('invoices', 'invoices.id', '=', 'invoice_payment.invoice_id')
            ->whereIn('invoice_payment.payment_id', $cobros->pluck('id'))
            ->where('invoices.status', 'stamped')
            ->pluck('invoice_payment.payment_id')
            ->flip();

        // ---- Detalle + acumuladores del resumen ----
        $detalle = [];
        $efectivo = $debito = $credito = 0.0;
        $facEfectivo = $facTarjeta = $porFacturar = 0.0;
        $descMonto = 0.0;
        $descCount = 0;
        $pagados = 0.0;
        $estudiosVistos = [];
        $porUnidad = [];

        foreach ($cobros as $p) {
            $facturado = $facturadoIds->has($p->id);
            $cambio = (float) ($p->change_given ?? 0);
            $pagados += (float) $p->total;

            // Desglose por forma de pago (tenders; el cambio sale del efectivo).
            $lineas = $p->tenders->isNotEmpty()
                ? $p->tenders->map(fn ($t) => ['method' => $t->method, 'amount' => (float) $t->amount])->all()
                : [['method' => $p->payment_method, 'amount' => (float) $p->total]];

            foreach ($lineas as $ln) {
                $amt = $ln['amount'];
                if ($ln['method'] === PaymentMethod::EFECTIVO->value) {
                    $amt -= $cambio;
                }
                if ($amt < 0) {
                    $amt = 0;
                }
                if ($ln['method'] === PaymentMethod::EFECTIVO->value) {
                    $efectivo += $amt;
                } elseif ($ln['method'] === PaymentMethod::TARJETA_DEBITO->value) {
                    $debito += $amt;
                } elseif ($ln['method'] === PaymentMethod::TARJETA_CREDITO->value) {
                    $credito += $amt;
                }
                if ($facturado) {
                    $ln['method'] === PaymentMethod::EFECTIVO->value ? $facEfectivo += $amt : $facTarjeta += $amt;
                } else {
                    $porFacturar += $amt;
                }
            }

            if ($p->discount_reason_id) {
                $descCount++;
                $descMonto += (float) $p->discount_amount;
            }

            $study = $p->studies->first();
            foreach ($p->studies as $s) {
                $estudiosVistos[$s->id] = true;
            }

            $unidadNom = $p->branch->name ?? '—';
            $porUnidad[$unidadNom] = ($porUnidad[$unidadNom] ?? 0) + (float) $p->total;

            $detalle[] = [
                'factura' => $facturado ? 'CFDI' : '—',
                'forma_pago' => $p->tenders->isNotEmpty()
                    ? $p->tenders->map(fn ($t) => PaymentMethod::tryFrom($t->method)?->label() ?? $t->method)->unique()->implode(' + ')
                    : (PaymentMethod::tryFrom($p->payment_method)?->label() ?? $p->payment_method),
                'paciente' => $this->nombrePaciente($study?->patient),
                'estudio' => $study ? $study->studyTypes->pluck('name')->implode(', ') : '',
                'unidad' => $unidadNom,
                'dependencia' => $study?->payer?->name ?? '—',
                'cantidad' => round((float) $p->total, 2),
                'descuento' => $this->descuentoTxt($p),
                'tipo_descuento' => $p->discountReason?->name ?? '—',
                'dr_envia' => $study?->doctor?->name ?? '—',
                'cobro' => $p->collectedBy->name ?? '',
            ];
        }

        // ---- Pendientes de pago (estudios del día sin cobro) ----
        $pendStudies = Study::query()
            ->whereDate('study_date', $hoy)
            ->whereDoesntHave('payments')
            ->when(! $maestro || $alcance !== null, fn ($q) => $q->where('branch_id', $unidadId))
            ->with([
                'patient:id,first_name,paternal_last_name,maternal_last_name',
                'payer:id,name',
                'doctor:id,name',
                'branch:id,name',
                'studyTypes:id,name',
                'costs',
            ])
            ->get();

        $pendientes = [];
        $pendTotal = 0.0;
        foreach ($pendStudies as $s) {
            // F2 · lo que se le va a cobrar: la cuenta con su IVA por tasa (paquete = lista × 1.16).
            $monto = app(\App\Services\StudyAccountService::class)->preview($s)['total'];
            $pendTotal += $monto;
            $pendientes[] = [
                'paciente' => $this->nombrePaciente($s->patient),
                'estudio' => $s->studyTypes->pluck('name')->implode(', '),
                'unidad' => $s->branch->name ?? '—',
                'dependencia' => $s->payer?->name ?? '—',
                'cantidad' => $monto,
                'dr_envia' => $s->doctor?->name ?? '—',
            ];
        }

        // ---- Selector: cajeros que cobraron hoy ----
        $cajeros = [];
        if ($puedeVerTodos) {
            $cajeros = Payment::query()
                ->whereDate('payments.created_at', $hoy)
                ->when($alcance !== null, fn ($q) => $q->where('payments.branch_id', $alcance))
                ->join('users', 'users.id', '=', 'payments.collected_by')
                ->distinct()
                ->orderBy('users.name')
                ->get(['users.id', 'users.name'])
                ->map(fn ($u) => ['id' => $u->id, 'name' => $u->name])
                ->all();
        }

        ksort($porUnidad);

        return Inertia::render('Corte', [
            'fecha' => $hoy->format('d/M/Y'),
            'esMaestro' => $maestro,
            'puedeVerTodos' => $puedeVerTodos,
            'nombreUsuario' => $maestro
                ? 'CORTE MAESTRO — Todos los cajeros · '.($alcance === null ? 'Todas las unidades' : 'Su unidad')
                : $target->name,
            'usuarioActual' => $maestro ? 'maestro' : $userId,
            'cajeros' => $cajeros,
            'detalle' => $detalle,
            'pendientes' => $pendientes,
            'porUnidad' => collect($porUnidad)->map(fn ($t, $n) => ['unidad' => $n, 'total' => round($t, 2)])->values()->all(),
            'resumen' => [
                'estudios_realizados' => count($estudiosVistos) + count($pendientes),
                'pagados' => round($pagados, 2),
                'efectivo' => round($efectivo, 2),
                'debito' => round($debito, 2),
                'credito' => round($credito, 2),
                'fac_efectivo' => round($facEfectivo, 2),
                'fac_tarjeta' => round($facTarjeta, 2),
                'por_facturar' => round($porFacturar, 2),
                'pendientes' => round($pendTotal, 2),
                'venta_dia' => round($pagados + $pendTotal, 2),
                'desc_monto' => round($descMonto, 2),
                'desc_count' => $descCount,
            ],
        ]);
    }

    private function nombrePaciente($pac): string
    {
        if (! $pac) {
            return '';
        }

        return trim(($pac->paternal_last_name ?? '').' '.($pac->maternal_last_name ?? '').' '.($pac->first_name ?? ''));
    }

    /**
     * El descuento del cobro, como porcentaje del importe antes de descontar.
     *
     * `discount_amount` guarda SIEMPRE pesos: cuando la cajera captura un porcentaje, el POS
     * lo convierte y almacena el resultado (`PaymentController::store`); `discount_type` sólo
     * recuerda cómo lo expresó. La columna del corte se llama «% Desc.» y aquí se imprimía
     * `discount_amount` con un «%» pegado: un descuento de $3,800 salía como «3,800 %»
     *. Un corte de caja con un porcentaje imposible es un corte que nadie firma.
     *
     * Se calcula contra `subtotal`, que es la base ANTES del descuento, y se muestran las dos
     * cifras: el porcentaje que la columna promete y los pesos que de verdad se descontaron.
     */
    private function descuentoTxt(Payment $p): string
    {
        $pesos = (float) $p->discount_amount;

        if ($pesos <= 0) {
            return '—';
        }

        $base = (float) $p->subtotal;
        $importe = '$'.number_format($pesos, 2);

        if ($base <= 0) {
            return $importe;
        }

        $porcentaje = rtrim(rtrim(number_format($pesos / $base * 100, 2), '0'), '.');

        return "{$porcentaje}% ({$importe})";
    }
}
