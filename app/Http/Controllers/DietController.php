<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Bed;
use App\Models\DietOrder;
use App\Models\DietType;
use App\Models\Study;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

/**
 * DIETAS (porte del módulo de Nutrición del Exclie EMR, adaptado a hospital):
 * censo de dietas por cama, órdenes de dieta ligadas al episodio (Study) y
 * catálogo white-label de dietas. El cambio de dieta finaliza la orden previa
 * (historial NOM-004). Escrituras sobre PHI → audit_log. Impresos: orden de
 * dieta (DIE-) y lista de cocina del día.
 */
class DietController extends Controller
{
    /** Tablero: censo de dietas por cama ocupada + catálogo. */
    public function index(Request $request)
    {
        $user = $request->user();
        $censo = $this->censo($user);

        // M8 (revisión 2026-11-23): solo órdenes de episodios que el usuario alcanza.
        $recentOrders = DietOrder::whereHas('study', fn ($s) => \App\Policies\StudyPolicy::constrain($s, $user))->with([
            'patient:id,first_name,paternal_last_name,maternal_last_name',
            'dietType:id,name,is_npo', 'orderedBy:id,name',
        ])->orderByDesc('starts_at')->limit(100)->get()->map(fn (DietOrder $o) => [
            'id' => $o->id,
            'folio' => $o->folio,
            'patient_name' => $o->patient?->full_name,
            'diet_type' => $o->dietType?->name,
            'is_npo' => (bool) $o->dietType?->is_npo,
            'status' => $o->status,
            'status_label' => $o->status_label,
            'restrictions' => $o->restrictions,
            'starts_at' => $o->starts_at?->format('d/m/Y H:i'),
            'ends_at' => $o->ends_at?->format('d/m/Y H:i'),
            'ordered_by' => $o->orderedBy?->name,
        ]);

        return Inertia::render('Diets', [
            'censo' => $censo,
            'recentOrders' => $recentOrders,
            'dietTypes' => DietType::orderBy('sort_order')->orderBy('name')->get(),
            'mealSlots' => DietOrder::MEAL_SLOTS,
            'successMessage' => session('success'),
        ]);
    }

    /**
     * Camas ocupadas con su episodio y la orden de dieta activa (o su ausencia).
     *
     * M8 (revisión 2026-11-23): antes el censo de TODO el hospital (nombre, cama y alergias)
     * para cualquiera con el módulo. Ahora, las camas cuyo episodio el usuario alcanza, con el
     * mismo criterio que `StudyPolicy` (unidad; el médico de planta, sus pacientes). Enfermería
     * y técnico, que operan el censo, siguen viendo todas las camas de su unidad.
     */
    private function censo(\App\Models\User $user): array
    {
        return Bed::query()->active()
            ->whereHas('currentAssignment.study', fn ($s) => \App\Policies\StudyPolicy::constrain($s, $user))
            ->with(['currentAssignment.patient:id,first_name,paternal_last_name,maternal_last_name', 'currentAssignment.patient.allergies:id,patient_id,substance,severity', 'currentAssignment.study'])
            ->where('status', 'ocupada')
            ->orderBy('area')->orderBy('name')
            ->get()
            ->map(function (Bed $bed) {
                $assignment = $bed->currentAssignment;
                $study = $assignment?->study;
                $active = $study
                    ? DietOrder::active()->where('study_id', $study->id)->with('dietType:id,name,is_npo')->latest('starts_at')->first()
                    : null;

                return [
                    'bed_id' => $bed->id,
                    'bed_name' => $bed->name,
                    'area' => Bed::AREAS[$bed->area] ?? $bed->area,
                    'patient_name' => $assignment?->patient?->full_name,
                    // Seguridad alimentaria: las alergias del expediente viajan al censo,
                    // a la lista de cocina y al formulario de orden (regla 6 PRINCIPIOS_UX).
                    'allergies' => $assignment?->patient?->allergies?->pluck('substance')->all() ?? [],
                    'study_id' => $study?->id,
                    'order_id' => $active?->id,
                    'diet_type' => $active?->dietType?->name,
                    'is_npo' => (bool) $active?->dietType?->is_npo,
                    'restrictions' => $active?->restrictions,
                    'since' => $active?->starts_at?->format('d/m/Y H:i'),
                ];
            })
            ->values()
            ->all();
    }

    /** Órdenes del episodio (pestaña Dieta del folio) + catálogo para el formulario. */
    public function ordersForStudy(Study $study)
    {
        // M8: candado de objeto, como el resto de la estación de Procedimientos.
        \Illuminate\Support\Facades\Gate::authorize('view', $study);
        $orders = $study->dietOrders()->with(['dietType:id,name,is_npo', 'orderedBy:id,name'])
            ->get()->map(fn (DietOrder $o) => [
                'id' => $o->id,
                'folio' => $o->folio,
                'diet_type_id' => $o->diet_type_id,
                'diet_type' => $o->dietType?->name,
                'is_npo' => (bool) $o->dietType?->is_npo,
                'status' => $o->status,
                'status_label' => $o->status_label,
                'restrictions' => $o->restrictions,
                'indications' => $o->indications,
                'meal_plan' => $o->meal_plan,
                'starts_at' => $o->starts_at?->format('d/m/Y H:i'),
                'ends_at' => $o->ends_at?->format('d/m/Y H:i'),
                'suspend_reason' => $o->suspend_reason,
                'ordered_by' => $o->orderedBy?->name,
            ]);

        return response()->json([
            'orders' => $orders,
            'dietTypes' => DietType::active()->orderBy('sort_order')->orderBy('name')
                ->get(['id', 'name', 'description', 'default_indications', 'is_npo']),
            'mealSlots' => DietOrder::MEAL_SLOTS,
            // Alergias del expediente: visibles en el punto exacto donde se decide la dieta.
            'allergies' => $study->patient?->allergies()
                ->get(['id', 'substance', 'severity', 'reaction']) ?? [],
        ]);
    }

    /** Nueva orden de dieta del episodio; la orden activa previa se finaliza. */
    public function storeOrder(Request $request, Study $study)
    {
        \Illuminate\Support\Facades\Gate::authorize('view', $study);
        $data = $request->validate([
            'diet_type_id' => 'required|exists:diet_types,id',
            'restrictions' => 'nullable|string|max:255',
            'indications' => 'nullable|string|max:2000',
            'meal_plan' => 'nullable|array',
            'meal_plan.*' => 'nullable|string|max:500',
            'starts_at' => 'nullable|date',
        ]);

        $order = DB::transaction(function () use ($data, $study) {
            // Cambio de dieta = orden nueva; la previa se cierra, no se edita (NOM-004).
            DietOrder::active()->where('study_id', $study->id)
                ->update(['status' => 'finalizada', 'ends_at' => now()]);

            // Slots vacíos fuera: el impreso y la cocina solo ven tiempos indicados.
            $mealPlan = array_filter($data['meal_plan'] ?? [], fn ($v) => filled($v));

            return $study->dietOrders()->create([
                'patient_id' => $study->patient_id,
                'diet_type_id' => $data['diet_type_id'],
                'status' => 'activa',
                'restrictions' => $data['restrictions'] ?? null,
                'indications' => $data['indications'] ?? null,
                'meal_plan' => $mealPlan ?: null,
                'starts_at' => $data['starts_at'] ?? now(),
                'ordered_by' => Auth::id(),
            ]);
        });

        AuditLog::create([
            'user_id' => Auth::id(),
            'study_id' => $study->id,
            'action' => 'DIET_ORDER_NEW',
            'description' => "Orden de dieta {$order->folio} ({$order->dietType->name}) para el episodio #{$study->id}",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', "Orden de dieta {$order->folio} registrada.");
    }

    /** Suspender / reanudar / finalizar una orden. */
    public function setStatus(Request $request, DietOrder $dietOrder)
    {
        \Illuminate\Support\Facades\Gate::authorize('view', $dietOrder->study);
        $data = $request->validate([
            'status' => 'required|in:activa,suspendida,finalizada',
            'reason' => 'nullable|string|max:255',
        ]);

        // Reanudar solo tiene sentido desde suspendida; una finalizada es historial.
        if ($dietOrder->status === 'finalizada') {
            return redirect()->back()->withErrors(['status' => 'Una orden finalizada es historial: indique una dieta nueva en su lugar.']);
        }

        $dietOrder->update([
            'status' => $data['status'],
            'suspend_reason' => $data['status'] === 'suspendida' ? ($data['reason'] ?? null) : null,
            'ends_at' => $data['status'] === 'finalizada' ? now() : null,
        ]);

        AuditLog::create([
            'user_id' => Auth::id(),
            'study_id' => $dietOrder->study_id,
            'action' => 'DIET_ORDER_STATUS',
            'description' => "Orden de dieta {$dietOrder->folio} → {$dietOrder->status_label}" . ($data['reason'] ?? false ? " ({$data['reason']})" : ''),
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', "Orden {$dietOrder->folio} ahora está {$dietOrder->status_label}.");
    }

    /** Alta de dieta al catálogo (white label: el hospital define sus dietas). */
    public function storeType(Request $request)
    {
        $data = $this->validateType($request);
        $type = DietType::create($data);

        return redirect()->back()->with('success', "Dieta «{$type->name}» agregada al catálogo.");
    }

    public function updateType(Request $request, DietType $dietType)
    {
        $data = $this->validateType($request, $dietType->id);
        $dietType->update($data);

        return redirect()->back()->with('success', "Dieta «{$dietType->name}» actualizada.");
    }

    private function validateType(Request $request, ?int $ignoreId = null): array
    {
        return $request->validate([
            'name' => 'required|string|max:120|unique:diet_types,name' . ($ignoreId ? ",{$ignoreId}" : ''),
            'description' => 'nullable|string|max:500',
            'default_indications' => 'nullable|string|max:2000',
            'is_npo' => 'boolean',
            'sort_order' => 'nullable|integer|min:0|max:65535',
            'active' => 'boolean',
        ]);
    }

    /** Impreso de la orden de dieta (folio DIE-). */
    public function print(DietOrder $dietOrder)
    {
        \Illuminate\Support\Facades\Gate::authorize('view', $dietOrder->study);
        $dietOrder->load(['patient.allergies', 'dietType', 'orderedBy', 'study']);

        return view('print.diet-order', ['order' => $dietOrder]);
    }

    /** Impreso: lista de cocina del día (dietas activas por área/cama). */
    public function kitchenPrint(Request $request)
    {
        return view('print.diet-kitchen', [
            'censo' => $this->censo($request->user()),
            'printedAt' => now(),
        ]);
    }
}
