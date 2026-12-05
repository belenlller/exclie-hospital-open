<?php

namespace App\Http\Controllers;

use App\Domain\Billing\Services\ReceiptFolioService;
use App\Domain\Loyalty\Services\LoyaltyService;
use App\Enums\PaymentMethod;
use App\Models\AuditLog;
use App\Models\IncomeEntry;
use App\Models\Payment;
use App\Models\PaymentCategory;
use App\Models\Study;
use App\Models\StudyCost;
use App\Services\StudyAccountService;
use App\Support\Iva;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class PaymentController extends Controller
{
    /**
     * Nota de venta / recibo imprimible de un pago.
     *
     * Toda cifra proviene de los montos ya persistidos server-side (payments,
     * payment_categories). NO se recalcula nada: la verdad del cobro vive en BD.
     *
     * Pagos migrados del legacy (sin folio): se les asigna el folio consecutivo
     * bajo demanda la primera vez que se pide su recibo (ReceiptFolioService).
     */
    public function receipt($id, ReceiptFolioService $folios, LoyaltyService $loyalty)
    {
        $payment = Payment::with([
            'branch',
            'collectedBy',
            'categories.studyType',
            'studies.patient',
            'studies.doctor', // médico tratante (lo imprime el recibo legacy)
            'tenders', // formas de pago (split)
        ])->findOrFail($id);

        // Alcance por UNIDAD (M4, revisión de seguridad 2026-11-23): el recibo lleva paciente,
        // médico y montos, y se pedía por id con solo el gate `cobrar`. Mismo criterio que
        // `StudyPolicy` y `User::scopedBranch()`: sin «ver todas las unidades», solo la propia.
        $usuario = request()->user();
        abort_unless(
            $usuario->seesAllBranches() || (int) $payment->branch_id === (int) ($usuario->branch_id ?? -1),
            403,
        );

        // Folio de nota de venta: asignación transaccional, idempotente.
        $folios->ensureFolio($payment);

        // Desglose de servicios: cada payment_category es una línea (P.Unit s/IVA).
        // Cant = 1 por categoría (el legacy cobra por estudio/categoría individual).
        $lines = $payment->categories->map(function ($cat) {
            return [
                'concept' => $cat->studyType?->name ?? 'Servicio',
                'unit_price' => (float) $cat->amount, // s/IVA, ya con descuento prorrateado
                'quantity' => 1,
                'amount' => (float) $cat->amount,
            ];
        });

        // F2 · Cobro con detalle por renglón: se agrupa (Servicios / Insumos / Medicamentos /
        // Cargos hospitalarios) con cantidad y precio unitario ANTES del descuento, así la suma
        // de importes es el subtotal del cobro. Un cobro anterior a F2 se imprime como siempre.
        $groups = null;
        if ($payment->categories->contains(fn ($c) => $c->kind !== null)) {
            $orden = ['servicio' => 'Servicios', 'cafeteria' => 'Servicios', 'insumo' => 'Insumos y material',
                'medicamento' => 'Medicamentos', 'cargo_hospitalario' => 'Cargos hospitalarios', 'otro' => 'Otros'];
            $groups = $payment->categories
                // Un servicio en $0 (cuenta desglosada) no aporta nada al papel.
                ->reject(fn ($c) => in_array($c->kind, ['servicio', null], true) && (float) $c->unit_price <= 0 && (float) $c->amount <= 0)
                ->groupBy(fn ($c) => $orden[$c->kind ?? 'servicio'] ?? 'Otros')
                ->sortBy(fn ($g, $label) => array_search($label, array_values(array_unique($orden)), true))
                ->map(function ($cats, $label) {
                    $rows = $cats->map(function ($c) {
                        $qty = $c->quantity !== null ? (float) $c->quantity : 1.0;
                        $unit = $c->unit_price !== null ? (float) $c->unit_price : (float) $c->amount;

                        return [
                            'concept' => $c->description ?? $c->studyType?->name ?? 'Servicio',
                            'quantity' => $qty,
                            'unit_price' => $unit,
                            'amount' => round($qty * $unit, 2),
                            'iva_label' => Iva::label($c->ivaRate()),
                        ];
                    })->values();

                    return ['label' => $label, 'rows' => $rows, 'subtotal' => round($rows->sum('amount'), 2)];
                })->values();
        }

        // Paciente y médico tratante: los del primer estudio asociado al pago.
        $firstStudy = $payment->studies->first();
        $patient = $firstStudy?->patient;
        $referringDoctor = $firstStudy?->doctor;

        return view('print.payment-receipt', [
            'payment' => $payment,
            'lines' => $lines,
            'groups' => $groups,
            // IVA por tasa tal como se cobró; NULL en cobros anteriores (IVA 16 % parejo).
            'taxBreakdown' => $payment->tax_breakdown,
            'patient' => $patient,
            'referringDoctor' => $referringDoctor,
            // Montos derivados estrictamente de lo guardado:
            // subtotal s/IVA es la suma de categorías ANTES de descuento.
            'grossSubtotal' => (float) $payment->subtotal,
            'discount' => (float) $payment->discount_amount,
            'tax' => (float) $payment->tax,
            'total' => (float) $payment->total,
            // M6 · Tarjeta Cliente Frecuente: pagado con puntos / ganados / saldo. Se
            // deriva de los movimientos de ESTE cobro, no de un recálculo: una
            // reimpresión dice exactamente lo mismo que el papel original.
            'loyalty' => $loyalty->summaryForPayment((int) $payment->id),
        ]);
    }

    /**
     * Store a new payment (Checkout/Cobro POS).
     */
    public function store(Request $request, LoyaltyService $loyalty)
    {
        $validated = $request->validate([
            'study_ids' => 'required|array|min:1',
            'study_ids.*' => 'exists:studies,id',
            // Forma de pago única (compatibilidad). Si llega `tenders`, se ignora.
            'payment_method' => ['nullable', \Illuminate\Validation\Rule::in(PaymentMethod::values())],
            // Tarjeta: últimos 4 dígitos y banco son OPCIONALES (22-ago-2026). Se ofrecen para
            // la trazabilidad del corte, pero el cobro NO se bloquea por ellos. Opcional no es
            // "cualquier cosa": si se capturan, los dígitos siguen teniendo que ser cuatro.
            'card_last4' => 'nullable|digits:4',
            'card_bank' => 'nullable|string|max:100',
            'reference' => 'nullable|string|max:100',
            // Formas de pago MÚLTIPLES (split, paridad v1 Pagostipos): una por forma.
            'tenders' => 'nullable|array|min:1',
            'tenders.*.method' => ['required_with:tenders', \Illuminate\Validation\Rule::in(PaymentMethod::values())],
            'tenders.*.amount' => 'required_with:tenders|numeric|min:0.01',
            'tenders.*.card_last4' => 'nullable|digits:4',
            'tenders.*.card_bank' => 'nullable|string|max:100',
            'tenders.*.reference' => 'nullable|string|max:100',
            'discount_type' => 'required|in:pesos,percentage',
            'discount_amount' => 'required|numeric|min:0',
            // Motivo de descuento (catálogo discount_reasons). Se exige si hay descuento (abajo).
            'discount_reason_id' => 'nullable|exists:discount_reasons,id',
            // Importe recibido (efectivo): opcional; el cambio se calcula server-side.
            'amount_tendered' => 'nullable|numeric|min:0',
            // P2 · MONEDERO DE OTRA PERSONA: el canje sale de los puntos de este
            // paciente (un familiar), no de los del paciente del estudio. El saldo que
            // se valida y el movimiento que se registra son SIEMPRE los del DUEÑO.
            'wallet_patient_id' => 'nullable|exists:patients,id',
            'billing_folio' => 'nullable|string|max:255',
            'notes' => 'nullable|string',
        ]);

        $user = Auth::user();
        $studyIds = $validated['study_ids'];

        DB::beginTransaction();

        try {
            // 1. Verify studies are not already paid
            $studies = Study::whereIn('id', $studyIds)->with(['costs', 'studyTypes', 'patient'])->get();
            foreach ($studies as $study) {
                if ($study->isPaid()) {
                    throw new \Exception("El estudio ID #{$study->id} ya cuenta con un pago registrado.");
                }
            }

            // 2. Strict Server-Side Pricing Recalculation
            // Defensa: si el total persistido de un estudio es $0 (tarifa que faltaba al agendar y
            // se corrigió en el catálogo después, sin volver a guardar el estudio en Lista de
            // Trabajo), se reconstruyen sus costos contra la tarifa vigente antes de cobrar. Evita
            // cobrar $0 por un servicio que sí tiene precio. Ver BETA-TEST-SONNET5.md §2.1.
            $costService = app(\App\Services\StudyCostService::class);
            $account = app(StudyAccountService::class);
            // El renglón de cafetería (capturado en caja) no cuenta ni se reconstruye: se preserva.
            $cafId = \App\Support\Cafeteria::id();
            foreach ($studies as $study) {
                // F2 · En cuenta desglosada el servicio vale $0 a propósito: no hay nada que reconstruir.
                if ($account->esDesglosada($study)) {
                    continue;
                }
                if ((float) $study->costs->when($cafId, fn ($c) => $c->where('study_type_id', '!=', $cafId))->sum('price') <= 0.0) {
                    \App\Support\Cafeteria::sinCafeteria($study->costs())->delete();
                    $costService->build($study, $study->studyTypes->pluck('id')->all(), (int) $study->payer_id);
                    $study->load('costs');
                }
            }

            // F2 · LA CUENTA, renglón por renglón y con la tasa de IVA de cada uno
            // (StudyAccountService). En modo paquete son exactamente los `study_costs` de
            // siempre; en desglosada, los cargos vigentes del procedimiento (+ cafetería).
            $lines = collect();
            foreach ($studies as $study) {
                $lines = $lines->merge($account->lines($study));
            }

            $subtotal = 0.0;
            foreach ($lines as $line) {
                $subtotal += (float) $line['amount'];
            }

            if ($subtotal <= 0) {
                throw new \Exception("El subtotal calculado para los estudios seleccionados es de $0.00. No se puede cobrar.");
            }

            // Calculate discount amount in pesos (un-disclaiming percentages)
            $discountInput = (float) $validated['discount_amount'];
            $discountAmountReal = 0.0;

            if ($validated['discount_type'] === 'percentage') {
                $discountAmountReal = $subtotal * ($discountInput / 100.0);
            } else {
                $discountAmountReal = $discountInput;
            }

            // Clamp discount to avoid negative totals
            if ($discountAmountReal > $subtotal) {
                $discountAmountReal = $subtotal;
            }

            // Si hay descuento, el motivo (catálogo discount_reasons) es obligatorio.
            $discountReasonId = $validated['discount_reason_id'] ?? null;
            if ($discountAmountReal > 0 && ! $discountReasonId) {
                throw new \Exception('Selecciona el motivo del descuento.');
            }
            if ($discountAmountReal <= 0) {
                $discountReasonId = null; // sin descuento, sin motivo
            }

            // F2 · IVA POR TASA, server-side (App\Support\Iva). El descuento es en pesos sobre
            // la base SIN IVA y se PRORRATEA entre todos los renglones en proporción a su
            // importe; el IVA de cada tasa se calcula sobre su base YA descontada. Con una sola
            // tasa (todo al 16 %) la fórmula es la de siempre: round(neto × 1.16).
            $totales = Iva::totales($account->basesByRate($lines), $discountAmountReal);
            $tax = $totales['tax'];
            $total = $totales['total'];

            // Importe recibido y cambio (efectivo). El cambio se deriva server-side;
            // NUNCA se confía en el cliente. Si no se capturó importe, queda NULL.
            $tendered = (isset($validated['amount_tendered']) && $validated['amount_tendered'] !== null && $validated['amount_tendered'] !== '')
                ? (float) $validated['amount_tendered'] : null;
            $changeGiven = ($tendered !== null && $tendered > $total) ? round($tendered - $total, 2) : ($tendered !== null ? 0.0 : null);

            // Formas de pago. Por defecto, la única `payment_method`. Si llega `tenders`
            // (split), se valida que la suma cubra el total y se deriva la forma dominante.
            $tenders = $validated['tenders'] ?? null;
            $primaryMethod = $validated['payment_method'] ?? null;
            $primaryCardLast4 = $validated['card_last4'] ?? null;
            $primaryCardBank = $validated['card_bank'] ?? null;
            $primaryReference = $validated['reference'] ?? null;

            if (is_array($tenders) && count($tenders) > 0) {
                $sumTenders = 0.0;
                // Lo ÚNICO que el servidor exige de un cobro con varias formas es que la
                // suma cubra el total. Los últimos 4 dígitos y el banco de tarjeta son
                // OPCIONALES (22-ago-2026): la caja no puede capturar lo que la tarjeta ya
                // no trae impreso. Lo que sí se capture se guarda y sale en recibo y corte.
                foreach ($tenders as $t) {
                    $sumTenders += (float) $t['amount'];
                }
                $sumTenders = round($sumTenders, 2);
                if ($sumTenders + 0.009 < round($total, 2)) {
                    throw new \Exception('Las formas de pago suman $' . number_format($sumTenders, 2) . ', menor al total de $' . number_format($total, 2) . '.');
                }
                // P2 · FORMA DOMINANTE: los PUNTOS no compiten.
                //
                // El canje es un DESCUENTO, no una forma de pago, y de esta elección
                // sale la clave SAT del CFDI. Si el canje superaba al efectivo —normal
                // en un cobro chico—, la factura salía con «99 · Por definir» en lugar
                // de la forma con la que realmente entró el dinero. Se ordena por
                // importe entre los pagos REALES; si el cobro fue 100% puntos no queda
                // ninguno y entonces sí manda el canje (pero ese cobro no se timbra: la
                // regla fiscal de `InvoiceService` lo bloquea).
                $ordenados = collect($tenders)->sortByDesc(fn ($t) => (float) $t['amount']);
                $dominant = $ordenados->firstWhere('method', '!=', PaymentMethod::PUNTOS->value)
                    ?? $ordenados->first();
                $primaryMethod = $dominant['method'];
                $primaryCardLast4 = $dominant['card_last4'] ?? null;
                $primaryCardBank = $dominant['card_bank'] ?? null;
                $primaryReference = $dominant['reference'] ?? null;
                $tendered = $sumTenders;
                $changeGiven = round($sumTenders - $total, 2);
            }

            if (! $primaryMethod) {
                throw new \Exception('Selecciona una forma de pago.');
            }

            // 2b. TARJETA CLIENTE FRECUENTE (M6) — canje de puntos.
            //
            // La UI ya topa el canje, pero la AUTORIDAD es este bloque: se valida ANTES
            // de crear nada y, si algo no cuadra, la excepción revienta la transacción y
            // NO queda un cobro parcial. Nunca saldo negativo, nunca canje mayor al
            // total del ticket.
            $pointsRedeemed = 0.0;
            if (is_array($tenders) && count($tenders) > 0) {
                foreach ($tenders as $t) {
                    if ($t['method'] === PaymentMethod::PUNTOS->value) {
                        $pointsRedeemed += (float) $t['amount'];
                    }
                }
            } elseif ($primaryMethod === PaymentMethod::PUNTOS->value) {
                $pointsRedeemed = $total;
            }
            $pointsRedeemed = round($pointsRedeemed / LoyaltyService::POINT_VALUE, 2);

            // El programa es de la PERSONA: un ticket que mezcla pacientes no tiene a
            // quién acumularle ni de quién descontar.
            $loyaltyPatient = $studies->pluck('patient_id')->unique()->count() === 1
                ? $studies->first()->patient
                : null;
            // Solo Público en General acumula/canjea (regla del programa, no del código).
            $loyaltyEligible = $loyaltyPatient !== null
                && $studies->every(fn ($s) => $loyalty->payerAccrues($s->payer_id));

            if ($pointsRedeemed > 0) {
                if (! $loyaltyEligible) {
                    throw new \Exception('La Tarjeta Cliente Frecuente solo aplica a estudios de Público en General de un mismo paciente. El cobro NO se registró.');
                }
                if (round($pointsRedeemed * LoyaltyService::POINT_VALUE, 2) > round($total, 2) + 0.009) {
                    throw new \Exception('El canje de puntos ($'.number_format($pointsRedeemed * LoyaltyService::POINT_VALUE, 2)
                        .') no puede exceder el total del estudio ($'.number_format($total, 2).'). El cobro NO se registró.');
                }
                // P2 · ¿De QUIÉN salen los puntos? Del monedero indicado (un familiar) o
                // del propio paciente. El saldo que se valida —y, más abajo, el
                // movimiento que se registra— son SIEMPRE los del DUEÑO del monedero.
                $walletPatient = ! empty($validated['wallet_patient_id'])
                    ? \App\Models\Patient::find($validated['wallet_patient_id'])
                    : $loyaltyPatient;

                $card = $loyalty->cardFor($walletPatient);
                if (! $card) {
                    throw new \Exception(
                        ($walletPatient?->id === $loyaltyPatient?->id
                            ? 'El paciente no tiene Tarjeta Cliente Frecuente'
                            : 'El monedero indicado (exp. '.$walletPatient?->id.') no tiene Tarjeta Cliente Frecuente')
                        .', así que no tiene puntos que canjear. El cobro NO se registró.'
                    );
                }
                $loyalty->assertCanRedeem($card, $pointsRedeemed);
            }

            // 3. Resolve Branch
            // Prioritize receptor branch, or fallback to first study's branch
            $branchId = $user->branch_id ?? $studies->first()->branch_id;

            // 4. Create Main Payment Record (with tax / c/IVA)
            // El folio de nota de venta se asigna aquí mismo, dentro de la
            // transacción del cobro: si el cobro se revierte, el folio también.
            $payment = Payment::create([
                'branch_id' => $branchId,
                'collected_by' => $user->id,
                'payment_method' => $primaryMethod,
                'card_last4' => $primaryCardLast4,
                'card_bank' => $primaryCardBank,
                'reference' => $primaryReference,
                'subtotal' => $subtotal,
                'tax' => $tax,
                'discount_amount' => $discountAmountReal,
                'discount_type' => $validated['discount_type'],
                'discount_reason_id' => $discountReasonId,
                'total' => $total,
                'amount_tendered' => $tendered,
                'change_given' => $changeGiven,
                'receipt_folio' => app(ReceiptFolioService::class)->next(),
                'billing_folio' => $validated['billing_folio'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'tax_breakdown' => $totales['breakdown'],
            ]);

            // 5. Link Studies to Payment (payment_study pivot)
            $payment->studies()->attach($studyIds);

            // 5b. Formas de pago (payment_tenders). Split si llegó `tenders`; si no,
            // una sola fila con la forma única (consistencia para el corte/recibo).
            if (is_array($tenders) && count($tenders) > 0) {
                foreach ($tenders as $t) {
                    \App\Models\PaymentTender::create([
                        'payment_id' => $payment->id,
                        'method' => $t['method'],
                        'amount' => (float) $t['amount'],
                        'card_last4' => $t['card_last4'] ?? null,
                        'card_bank' => $t['card_bank'] ?? null,
                        'reference' => $t['reference'] ?? null,
                    ]);
                }
            } else {
                \App\Models\PaymentTender::create([
                    'payment_id' => $payment->id,
                    'method' => $primaryMethod,
                    'amount' => $total,
                    'card_last4' => $primaryCardLast4,
                    'card_bank' => $primaryCardBank,
                    'reference' => $primaryReference,
                ]);
            }

            // 6. Un payment_category POR RENGLÓN de la cuenta, s/IVA con el descuento prorrateado:
            //    amount = importe × (1 − descuento / subtotal) ⇒ Σ amount = subtotal − descuento.
            //    F2: cada renglón guarda además qué fue (kind, descripción, cantidad, precio
            //    unitario antes del descuento) y su tasa/IVA: el cobro se reconstruye completo.
            $discountFactor = $subtotal > 0 ? (($subtotal - $discountAmountReal) / $subtotal) : 1.0;

            $categoryLines = [];
            foreach ($lines as $item) {
                $discountedAmountS_IVA = $item['amount'] * $discountFactor;

                PaymentCategory::create([
                    'payment_id' => $payment->id,
                    'study_type_id' => $item['study_type_id'],
                    'amount' => $discountedAmountS_IVA,
                    'study_id' => $item['study_id'],
                    'kind' => $item['kind'],
                    'study_charge_id' => $item['study_charge_id'],
                    'description' => mb_substr($item['description'], 0, 255),
                    'quantity' => $item['quantity'],
                    'unit_price' => $item['unit_price'],
                    'iva_rate' => $item['iva_rate'],
                    'tax' => round($discountedAmountS_IVA * $item['iva_rate'], 2),
                ]);

                // Base de los puntos: el importe REALMENTE cobrado por servicio (con el
                // descuento ya prorrateado), para no regalar puntos por lo que no se
                // cobró. El % de cada servicio lo pone el catálogo, no el código.
                $categoryLines[] = [
                    'study_type_id' => $item['study_type_id'],
                    'amount' => $discountedAmountS_IVA,
                ];
            }

            // 6b. TARJETA CLIENTE FRECUENTE (M6) — canje y acumulación.
            //
            // ORDEN: primero el CANJE (validado arriba contra el saldo que YA existía) y
            // después la ACUMULACIÓN, para que los puntos ganados en este mismo ticket no
            // financien su propio canje.
            //
            // La acumulación se calcula sobre la venta COMPLETA: el canje es una forma de
            // pago, no un descuento — la venta no se encogió.
            $pointsEarned = $loyaltyEligible ? $loyalty->pointsForLines($categoryLines) : 0.0;

            if ($loyaltyEligible && ($pointsRedeemed > 0 || $pointsEarned > 0)) {
                // ALTA IMPLÍCITA de la tarjeta al primer movimiento.
                $card = $loyalty->ensureCard($loyaltyPatient, 'caja');
                $servicesLabel = $studies->flatMap(fn ($s) => $s->studyTypes->pluck('name'))->unique()->implode(', ');

                if ($pointsRedeemed > 0) {
                    // P2 · El canje se registra contra el MONEDERO DEL DUEÑO. Si es
                    // ajeno, el concepto lo dice con todas sus letras y la referencia
                    // liga el expediente beneficiado, para que el estado de cuenta del
                    // familiar explique en qué se usaron sus puntos.
                    $esAjeno = isset($walletPatient) && $walletPatient
                        && $walletPatient->id !== $loyaltyPatient->id;

                    $walletCard = $esAjeno ? $loyalty->cardFor($walletPatient) : $card;

                    $loyalty->redeem(
                        $walletCard,
                        $pointsRedeemed,
                        $esAjeno
                            ? 'Canje usado en el estudio de '.trim($loyaltyPatient->first_name.' '.$loyaltyPatient->paternal_last_name).' (exp. '.$loyaltyPatient->id.')'
                            : 'Canje en cobro '.($servicesLabel ?: 'de estudios'),
                        $payment->id,
                        $esAjeno ? 'estudio-exp-'.$loyaltyPatient->id : (string) $payment->receipt_folio,
                    );
                }

                if ($pointsEarned > 0) {
                    $loyalty->accrue(
                        $card,
                        $pointsEarned,
                        $servicesLabel ?: 'Cobro de estudios',
                        $payment->id,
                        (string) $payment->receipt_folio,
                    );
                }
            }

            // 7. Register Cash Drawer Entry (IncomeEntry)
            //
            // 🔴 P2 · EL INGRESO ES EL DINERO QUE ENTRÓ, no el total de la venta.
            //
            // El canje de puntos es un descuento: la venta se registra COMPLETA (así lo
            // exige la regla del programa) pero a la empresa no le entró ese importe.
            // Grabar `$total` con los puntos dentro hacía que Finanzas los sumara como
            // ingreso mientras el corte ya los clasificaba como no cobrado: dos números
            // del mismo día que no cuadraban entre sí.
            $canjeEnPesos = round($pointsRedeemed * LoyaltyService::POINT_VALUE, 2);
            $ingresoReal = round($total - $canjeEnPesos, 2);

            IncomeEntry::create([
                'payment_id' => $payment->id,
                'branch_id' => $branchId,
                'user_id' => $user->id,
                'amount' => $ingresoReal,
                'concept' => "Cobro POS - Estudios #" . implode(', #', $studyIds)
                    . ($canjeEnPesos > 0 ? ' (venta $'.number_format($total, 2).' − $'.number_format($canjeEnPesos, 2).' en puntos)' : ''),
                'type' => 3, // Study Payment category
                'entry_date' => Carbon::now(),
            ]);

            // NOTA (ciclo RIS, regla de producto): el PAGO NO mueve el estado clínico.
            // "Para entrega" solo lo pone la aprobación de la interpretación — el
            // estado de cobro vive en la columna Pago (derivada de payments).

            // 8. Log activity to Audit Trail
            AuditLog::create([
                'user_id' => $user->id,
                'action' => 'POS_CHECKOUT',
                'study_id' => $studies->first()->id, // Anchor to primary study
                'description' => "Cobro POS exitoso. Pago ID #{$payment->id} de $" . number_format($total, 2) . " para estudios: #" . implode(', #', $studyIds) . " con método: {$payment->payment_method}",
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
                'new_values' => [
                    'payment_id' => $payment->id,
                    'subtotal' => $subtotal,
                    'discount' => $discountAmountReal,
                    'tax' => $tax,
                    'total' => $total,
                    'tax_breakdown' => $totales['breakdown'],
                    'points_redeemed' => $pointsRedeemed,
                    'points_earned' => $pointsEarned,
                ]
            ]);

            DB::commit();

            $message = "Pago registrado. Nota de venta folio #{$payment->receipt_folio}.";
            if ($pointsRedeemed > 0) {
                $message .= ' Canje de '.number_format($pointsRedeemed, 2).' pts aplicado.';
            }
            if ($pointsEarned > 0) {
                $message .= ' El paciente ganó '.number_format($pointsEarned, 2).' pts (saldo: '
                    .number_format($loyalty->balanceFor($loyaltyPatient), 2).').';
            }

            return redirect()->back()->with('success', $message);

        } catch (\Exception $e) {
            DB::rollBack();
            return redirect()->back()->withErrors([
                'error' => 'Error al procesar el pago: ' . $e->getMessage()
            ]);
        }
    }
}
