<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\HospitalCharge;
use App\Models\Study;
use App\Models\StudyCharge;
use App\Models\StudyType;
use App\Services\StudyAccountService;
use App\Support\Iva;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * F2 · CUENTA DESGLOSADA del procedimiento, desde el POS.
 *
 * La pantalla solo manda QUÉ cargo y CUÁNTOS: precio y tasa los pone el catálogo en el
 * servidor. Toda la lógica vive en `StudyAccountService`; aquí solo se autoriza y se responde.
 * Mismo alcance que ver el estudio (sucursal/asignación) y la capacidad de cobrar.
 */
class StudyAccountController extends Controller
{
    public function __construct(private readonly StudyAccountService $account) {}

    /** La cuenta del estudio (vista previa; el cobro real lo recalcula `PaymentController`). */
    public function show(Study $study)
    {
        Gate::authorize('view', $study);

        return response()->json($this->payload($study));
    }

    public function loadTemplate(Request $request, Study $study)
    {
        Gate::authorize('view', $study);

        return $this->json(function () use ($study) {
            $n = $this->account->loadTemplate($study, Auth::id());

            return $n > 0 ? "Se cargaron {$n} cargo(s) de la cirugía." : 'Los cargos de la cirugía ya estaban en la cuenta.';
        }, $study);
    }

    public function addCharge(Request $request, Study $study)
    {
        Gate::authorize('view', $study);
        return $this->json(function () use ($request, $study) {
            // Solo el cargo y la cantidad: precio y tasa NO se aceptan del cliente.
            $data = $request->validate([
                'hospital_charge_id' => 'required|integer|exists:hospital_charges,id',
                'quantity' => 'required|numeric|min:0.01|max:999|decimal:0,2',
            ]);
            $charge = $this->account->addHospitalCharge($study, HospitalCharge::findOrFail($data['hospital_charge_id']), (float) $data['quantity'], Auth::id());

            return "Cargo agregado: {$charge->description}.";
        }, $study);
    }

    public function void(Request $request, StudyCharge $charge)
    {
        Gate::authorize('view', $charge->study);
        return $this->json(function () use ($request, $charge) {
            $data = $request->validate(['reason' => 'required|string|min:3|max:255'], [
                'reason.required' => 'Escribe el motivo: un cargo no se borra, se anula con motivo.',
            ]);
            $this->account->void($charge, $data['reason'], Auth::id());

            return 'Cargo anulado.';
        }, $charge->study);
    }

    /**
     * Modo de cobro de un servicio (solo administración). Marca `billing_mode_manual`: el
     * seeder que enciende `desglosada` ya no vuelve a tocar este servicio.
     */
    public function updateBillingMode(Request $request, StudyType $studyType)
    {
        abort_unless($request->user()->can('es-admin'), 403);
        $data = $request->validate(['billing_mode' => 'required|in:'.implode(',', array_keys(StudyType::BILLING_MODES))]);

        $antes = $studyType->billing_mode;
        $studyType->forceFill(['billing_mode' => $data['billing_mode'], 'billing_mode_manual' => true])->save();

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'STUDY_TYPE_BILLING_MODE',
            'model_type' => StudyType::class,
            'model_id' => $studyType->id,
            'description' => "Modo de cobro de «{$studyType->name}»: {$antes} → {$studyType->billing_mode}",
            'old_values' => ['billing_mode' => $antes],
            'new_values' => ['billing_mode' => $studyType->billing_mode],
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return back()->with('success', 'Modo de cobro actualizado.');
    }

    /**
     * Respuesta JSON de una acción del POS. Esta app solo rinde JSON automático en `api/*`, así
     * que el 422 se arma aquí: el panel muestra el motivo sin recargar la página.
     */
    private function json(callable $accion, Study $study)
    {
        try {
            $message = $accion();
        } catch (ValidationException $e) {
            return response()->json(['message' => collect($e->errors())->flatten()->first(), 'errors' => $e->errors()], 422);
        }

        return response()->json(['message' => $message, 'account' => $this->payload($study->fresh())]);
    }

    private function payload(Study $study): array
    {
        $study->load(['payments', 'studyTypes', 'costs.studyType']);
        $preview = $this->account->preview($study);
        $desglosada = $preview['billing_mode'] === 'desglosada';

        return [
            ...$preview,
            'paid' => $study->isPaid(),
            'editable' => $desglosada && ! $study->isPaid(),
            'has_template' => $desglosada && $study->studyTypes->contains(fn ($t) => $t->hospitalCharges()->active()->exists()),
            'iva_cafeteria' => Iva::cafeteria(),
            // Todos los renglones de la cuenta, también los anulados (con su motivo).
            'charges' => $study->charges()->with('creator:id,name')->orderBy('id')->get()->map(fn (StudyCharge $c) => [
                'id' => $c->id,
                'kind' => $c->kind,
                'kind_label' => StudyCharge::KINDS[$c->kind] ?? $c->kind,
                'description' => $c->description,
                'quantity' => (float) $c->quantity,
                'unit_price' => (float) $c->unit_price,
                'amount' => $c->amount(),
                'iva_rate' => (float) $c->iva_rate,
                'iva_label' => Iva::label((float) $c->iva_rate),
                'source' => $c->source,
                'voided' => $c->voided_at !== null,
                'void_reason' => $c->void_reason,
                'creator' => $c->creator?->name,
            ])->values(),
            'catalog' => $desglosada
                ? HospitalCharge::active()->orderBy('sort')->orderBy('name')->get(['id', 'name', 'price', 'iva_rate'])
                    ->map(fn ($h) => ['id' => $h->id, 'name' => $h->name, 'price' => (float) $h->price, 'iva_label' => Iva::label((float) $h->iva_rate)])
                : [],
        ];
    }
}
