<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Patient;
use App\Services\StudyAccountService;
use App\Support\Iva;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Estado de cuenta por paciente (read-only): cargos (StudyCost) vs pagos (Payment, verdad
 * del cobro) por procedimiento, con saldo. No modifica nada financiero. Acceso a PHI auditado.
 */
class PatientStatementController extends Controller
{
    public function print(Request $request, Patient $patient)
    {
        // IDOR: estado de cuenta solo para quien alcanza al paciente.
        \Illuminate\Support\Facades\Gate::authorize('view', $patient);
        $patient->load(['studies.costs.studyType', 'studies.payments', 'studies.studyTypes']);
        $account = app(StudyAccountService::class);

        $rows = $patient->studies
            ->sortByDesc('study_date')
            ->map(function ($study) use ($account) {
                // CARGO Y PAGO, EN LA MISMA BASE.
                //
                // El cargo salía de `study_costs.price`: precio de LISTA, sin IVA y sin el
                // descuento que se aplicó en caja. El pago sale de `payments.total`: lo
                // cobrado, con IVA y ya descontado. Restar uno del otro daba saldos
                // imposibles — en el beta test, una cuenta saldada mostraba «Saldo
                // $-1,672.00» y debajo «Saldo pendiente: $0.00». Una paciente que
                // lee eso entiende que la clínica le debe dinero.
                //
                // El cargo correcto es lo que se le facturó de verdad: si hubo cobro, ES el
                // cobro; si no lo hubo todavía, el precio de lista con IVA, que es lo que se
                // le va a pedir. La misma regla que usa la sábana para no inventar deudas.
                //
                // F2 · La base es la CUENTA del estudio (StudyAccountService: lista en paquete;
                // insumos + medicamentos + cargos en desglosada) con el IVA POR TASA de cada
                // renglón (medicamentos 0 %). Es la misma cuenta que cobra la caja.
                $bases = $account->basesByRate($account->lines($study));
                $descuento = (float) $study->payments->sum('discount_amount');
                $paid = (float) $study->payments->sum('total');

                // El descuento se aplica sobre la base sin IVA, igual que en caja.
                $conLista = Iva::totales($bases);
                $conDescuento = Iva::totales($bases, $descuento);
                $charge = $conDescuento['total'];

                // Con una sola tasa el descuento con IVA es el de siempre (descuento × 1.16);
                // con varias, la diferencia entre lista y cargo.
                $descuentoConIva = count($conLista['breakdown']) === 1
                    ? round($conDescuento['discount'] * (1 + $conLista['breakdown'][0]['rate']), 2)
                    : round($conLista['total'] - $charge, 2);

                return [
                    'date' => $study->study_date,
                    'folio' => $study->id,
                    'concept' => $study->studyTypes->pluck('name')->join(', ') ?: 'Procedimiento',
                    'list_price' => $conLista['total'],
                    'discount' => $descuentoConIva,
                    'charge' => $charge,
                    'paid' => $paid,
                    'balance' => round($charge - $paid, 2),
                ];
            })->values();

        $totals = [
            'list_price' => $rows->sum('list_price'),
            'discount' => $rows->sum('discount'),
            'charge' => $rows->sum('charge'),
            'paid' => $rows->sum('paid'),
            'balance' => $rows->sum('balance'),
        ];

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'PATIENT_STATEMENT_PRINT',
            'patient_id' => $patient->id,
            'description' => "Estado de cuenta del paciente #{$patient->id} generado",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return view('print.patient-statement', compact('patient', 'rows', 'totals'));
    }
}
