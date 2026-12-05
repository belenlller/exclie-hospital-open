<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\NursingDevice;
use App\Models\NursingFluidEntry;
use App\Models\NursingSolution;
use App\Models\NursingVitalSign;
use App\Models\Study;
use App\Services\Nursing\NursingChartService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Registro Clínico de Enfermería (formato de la clínica p. 12): gráfica horaria de signos,
 * control de líquidos por turno, sondas/catéter y soluciones parenterales/hemoderivados.
 *
 * Cada captura es un renglón con autor y hora (ver la migración 2026_10_16_500001). No hay
 * editar ni borrar: un renglón equivocado se ANULA con motivo y sigue visible tachado
 * (NOM-004). El balance de líquidos lo calcula el servidor; el navegador solo lo muestra.
 *
 * Mismo gate que el resto de la estación (`ver-interpretaciones` en la ruta) + `StudyPolicy`
 * aquí: quien no alcanza el procedimiento tampoco alcanza su hoja de enfermería.
 */
class NursingChartController extends Controller
{
    public function index(Study $study): JsonResponse
    {
        Gate::authorize('view', $study);

        $fluids = NursingFluidEntry::with('recorder:id,name')->where('study_id', $study->id)
            ->orderByDesc('recorded_at')->orderByDesc('id')->get();

        return response()->json([
            'vitals' => NursingVitalSign::with('recorder:id,name')->where('study_id', $study->id)
                ->orderByDesc('taken_at')->orderByDesc('id')->get(),
            'fluids' => $fluids,
            // Balance del día clínico en curso y del total del procedimiento.
            'balance_today' => NursingChartService::balance($fluids->filter(
                fn ($f) => NursingChartService::clinicalDay($f->recorded_at) === NursingChartService::clinicalDay(now()))),
            'balance_total' => NursingChartService::balance($fluids),
            'devices' => NursingDevice::with('recorder:id,name')->where('study_id', $study->id)->orderBy('id')->get(),
            'solutions' => NursingSolution::with('recorder:id,name')->where('study_id', $study->id)->orderBy('id')->get(),
            'catalogs' => [
                'shifts' => NursingFluidEntry::SHIFTS,
                'categories' => NursingFluidEntry::CATEGORIES,
                'device_kinds' => NursingDevice::KINDS,
                'solution_kinds' => NursingSolution::KINDS,
                'current_shift' => NursingFluidEntry::shiftFor(now()),
            ],
        ]);
    }

    public function storeVitals(Request $request, Study $study)
    {
        Gate::authorize('view', $study);

        $data = $request->validate([
            'taken_at' => 'required|date',
            'fc' => 'nullable|integer|min:20|max:250',
            'temp' => 'nullable|numeric|min:30|max:45',
            'ta_sys' => 'nullable|integer|min:40|max:300',
            'ta_dia' => 'nullable|integer|min:20|max:200',
            'fr' => 'nullable|integer|min:4|max:80',
            'spo2' => 'nullable|integer|min:40|max:100',
            'glucose' => 'nullable|integer|min:10|max:1000',
            'weight' => 'nullable|numeric|min:0.5|max:400',
            'height' => 'nullable|numeric|min:0.3|max:2.5',
            'pain' => 'nullable|integer|min:0|max:10',
            'pain_area' => 'nullable|string|max:255',
        ]);

        $measures = collect($data)->except(['taken_at', 'pain_area'])->filter(fn ($v) => $v !== null && $v !== '');
        if ($measures->isEmpty()) {
            return back()->withErrors(['taken_at' => 'Captura al menos un signo vital.']);
        }

        $row = NursingVitalSign::create([...$data, 'study_id' => $study->id, 'recorded_by' => Auth::id()]);
        $this->audit($request, $study, 'NURSING_VITALS_ADD', "Signos vitales #{$row->id} ({$row->taken_at->format('d/m H:i')})");

        return back()->with('success', 'Signos vitales registrados.');
    }

    public function storeFluid(Request $request, Study $study)
    {
        Gate::authorize('view', $study);

        $data = $request->validate([
            'recorded_at' => 'required|date',
            'shift' => ['nullable', Rule::in(array_keys(NursingFluidEntry::SHIFTS))],
            'direction' => ['required', Rule::in(array_keys(NursingFluidEntry::CATEGORIES))],
            'category' => 'required|string|max:32',
            'volume_ml' => 'required|integer|min:1|max:20000',
            'notes' => 'nullable|string|max:255',
        ]);
        if (! array_key_exists($data['category'], NursingFluidEntry::CATEGORIES[$data['direction']])) {
            return back()->withErrors(['category' => 'Concepto no válido para un ' . $data['direction'] . '.']);
        }
        $data['shift'] ??= NursingFluidEntry::shiftFor(Carbon::parse($data['recorded_at']));

        $row = NursingFluidEntry::create([...$data, 'study_id' => $study->id, 'recorded_by' => Auth::id()]);
        $this->audit($request, $study, 'NURSING_FLUID_ADD',
            "Control de líquidos #{$row->id}: {$row->direction} {$row->category} {$row->volume_ml} ml ({$row->shift})");

        return back()->with('success', 'Movimiento de líquidos registrado.');
    }

    public function storeDevice(Request $request, Study $study)
    {
        Gate::authorize('view', $study);

        $data = $request->validate([
            'kind' => ['required', Rule::in(array_keys(NursingDevice::KINDS))],
            'description' => 'nullable|string|max:255',
            'installed_on' => 'required|date',
            'caliber' => 'nullable|string|max:30',
            'balloon' => 'nullable|string|max:30',
            'puncture_site' => 'nullable|string|max:255',
        ]);

        $row = NursingDevice::create([...$data, 'study_id' => $study->id, 'recorded_by' => Auth::id()]);
        $this->audit($request, $study, 'NURSING_DEVICE_ADD', "Instalación de {$row->kind} #{$row->id}");

        return back()->with('success', NursingDevice::KINDS[$row->kind] . ' registrado.');
    }

    public function removeDevice(Request $request, NursingDevice $device)
    {
        $study = Study::findOrFail($device->study_id);
        Gate::authorize('view', $study);

        $data = $request->validate(['removed_on' => 'required|date|after_or_equal:' . $device->installed_on?->toDateString()]);
        if ($device->removed_on || $device->voided_at) {
            return back()->withErrors(['removed_on' => 'Este dispositivo ya tiene registrado su retiro.']);
        }

        $device->update(['removed_on' => $data['removed_on'], 'removed_by' => Auth::id()]);
        $this->audit($request, $study, 'NURSING_DEVICE_REMOVE', "Retiro de {$device->kind} #{$device->id}");

        return back()->with('success', 'Retiro registrado.');
    }

    public function storeSolution(Request $request, Study $study)
    {
        Gate::authorize('view', $study);

        $data = $request->validate([
            'kind' => ['required', Rule::in(array_keys(NursingSolution::KINDS))],
            'prescription' => 'required|string|max:255',
            'dose' => 'nullable|string|max:255',
            'started_at' => 'nullable|date',
            'ended_at' => 'nullable|date|after_or_equal:started_at',
            'schedule' => 'nullable|string|max:255',
        ]);

        $row = NursingSolution::create([...$data, 'study_id' => $study->id, 'recorded_by' => Auth::id()]);
        $this->audit($request, $study, 'NURSING_SOLUTION_ADD', "Solución/hemoderivado #{$row->id}: {$row->prescription}");

        return back()->with('success', 'Solución registrada.');
    }

    public function endSolution(Request $request, NursingSolution $solution)
    {
        $study = Study::findOrFail($solution->study_id);
        Gate::authorize('view', $study);

        $data = $request->validate(['ended_at' => 'required|date']);
        if ($solution->ended_at || $solution->voided_at) {
            return back()->withErrors(['ended_at' => 'Esta solución ya tiene hora de término.']);
        }
        if ($solution->started_at && Carbon::parse($data['ended_at'])->lt($solution->started_at)) {
            return back()->withErrors(['ended_at' => 'El término no puede ser antes del inicio.']);
        }

        $solution->update(['ended_at' => $data['ended_at']]);
        $this->audit($request, $study, 'NURSING_SOLUTION_END', "Término de solución #{$solution->id}");

        return back()->with('success', 'Término registrado.');
    }

    /** Anula un renglón (signos, líquidos, dispositivo o solución): queda tachado con motivo. */
    public function void(Request $request, string $kind, int $id)
    {
        $class = [
            'vitals' => NursingVitalSign::class,
            'fluids' => NursingFluidEntry::class,
            'devices' => NursingDevice::class,
            'solutions' => NursingSolution::class,
        ][$kind] ?? abort(404);

        /** @var Model $row */
        $row = $class::findOrFail($id);
        $study = Study::findOrFail($row->study_id);
        Gate::authorize('view', $study);

        $data = $request->validate(['reason' => 'required|string|min:3|max:255']);
        if ($row->voided_at) {
            return back()->withErrors(['reason' => 'El renglón ya estaba anulado.']);
        }

        $row->update(['voided_at' => now(), 'voided_by' => Auth::id(), 'void_reason' => $data['reason']]);
        $this->audit($request, $study, 'NURSING_ROW_VOID', "Anulación de {$kind} #{$row->id}: {$data['reason']}");

        return back()->with('success', 'Renglón anulado (queda en el registro con su motivo).');
    }

    private function audit(Request $request, Study $study, string $action, string $description): void
    {
        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => $action,
            'patient_id' => $study->patient_id,
            'study_id' => $study->id,
            'description' => $description . " — estudio #{$study->id}",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
    }
}
