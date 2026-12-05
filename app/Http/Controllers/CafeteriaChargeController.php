<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Study;
use App\Models\StudyCost;
use App\Support\Cafeteria;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Captura en caja del CONSUMO DE CAFETERÍA de un procedimiento (ver App\Support\Cafeteria).
 *
 * La caja teclea el importe del TICKET, con IVA incluido (así viene en la relación de la
 * clínica). Se guarda sin IVA porque así se guardan todos los renglones de `study_costs`;
 * `PaymentController` le vuelve a sumar su IVA (`iva_cafeteria`) al cobrar. Monto 0 = quitar el cargo.
 * Solo antes de cobrar: un estudio pagado ya no se toca.
 */
class CafeteriaChargeController extends Controller
{
    public function update(Request $request, Study $study)
    {
        // Mismo alcance que ver el estudio (sucursal / asignación): la caja de otra unidad no
        // agrega cargos a un procedimiento ajeno.
        Gate::authorize('view', $study);

        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:0', 'max:99999.99', 'decimal:0,2'],
        ], ['amount.max' => 'El consumo de cafetería no puede pasar de $99,999.99.']);

        if ($study->isPaid()) {
            throw ValidationException::withMessages(['amount' => 'Este procedimiento ya se cobró: el consumo de cafetería ya no se puede modificar.']);
        }

        $conIva = round((float) $data['amount'], 2);
        // F2 · la tasa de cafetería es configurable (App\Support\Iva, default 16 %).
        $sinIva = round($conIva / (1 + \App\Support\Iva::cafeteria()), 2);
        $tipo = Cafeteria::studyType();

        DB::transaction(function () use ($study, $tipo, $sinIva) {
            StudyCost::where('study_id', $study->id)->where('study_type_id', $tipo->id)->delete();
            if ($sinIva > 0) {
                StudyCost::create([
                    'study_id' => $study->id,
                    'study_type_id' => $tipo->id,
                    'price' => $sinIva,
                    'doctor_fee' => 0,
                    'technician_fee' => 0,
                    'material_cost' => 0,
                ]);
            }
        });

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'STUDY_CAFETERIA_CHARGE',
            'patient_id' => $study->patient_id,
            'study_id' => $study->id,
            'description' => $conIva > 0
                ? "Consumo de cafetería del estudio #{$study->id}: \${$conIva} (IVA incluido)"
                : "Consumo de cafetería del estudio #{$study->id}: se quitó",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return back()->with('success', $conIva > 0 ? 'Consumo de cafetería agregado a la cuenta.' : 'Consumo de cafetería quitado.');
    }
}
