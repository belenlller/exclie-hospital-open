<?php

namespace App\Http\Controllers;

use App\Models\Followup;
use App\Models\Study;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

/**
 * Plan de seguimiento postoperatorio (mejoras de corta estancia, §1.4): controles programados
 * por servicio, con captura de NPS/satisfacción al completar cada control.
 */
class FollowupController extends Controller
{
    /** Controles del procedimiento (JSON para la estación). */
    public function index(Study $study)
    {
        // Candado de objeto (revisión 2026-11-23): solo en el procedimiento que se alcanza a ver.
        Gate::authorize('view', $study);

        return response()->json(
            Followup::where('study_id', $study->id)->orderBy('due_date')->get()
        );
    }

    /**
     * Genera el plan desde la plantilla del servicio (followup_plan del catálogo),
     * anclado a la fecha del procedimiento. Idempotente: no duplica etiquetas.
     */
    public function generate(Study $study)
    {
        Gate::authorize('view', $study);
        $plan = collect($study->studyTypes)->flatMap(fn ($t) => $t->followup_plan ?? [])->values();
        if ($plan->isEmpty()) {
            return redirect()->back()->with('error', 'El servicio de este procedimiento no tiene plan de seguimiento en el catálogo.');
        }

        $base = $study->study_date ?? now();
        $created = 0;
        foreach ($plan as $item) {
            $exists = Followup::where('study_id', $study->id)->where('label', $item['label'])->exists();
            if ($exists) {
                continue;
            }
            Followup::create([
                'study_id' => $study->id,
                'patient_id' => $study->patient_id,
                'label' => $item['label'],
                'due_date' => \Illuminate\Support\Carbon::parse($base)->addDays((int) $item['day']),
                'created_by' => Auth::id(),
            ]);
            $created++;
        }

        return redirect()->back()->with('success', "Plan de seguimiento generado ({$created} controles).");
    }

    /** Alta manual de un control extra. */
    public function store(Request $request, Study $study)
    {
        Gate::authorize('view', $study);
        $data = $request->validate([
            'label' => 'required|string|max:120',
            'due_date' => 'required|date',
        ]);

        Followup::create($data + [
            'study_id' => $study->id,
            'patient_id' => $study->patient_id,
            'created_by' => Auth::id(),
        ]);

        return redirect()->back()->with('success', 'Control agregado al plan.');
    }

    /** Completa un control; opcionalmente captura NPS (0-10) y comentario de la paciente. */
    public function done(Request $request, Followup $followup)
    {
        Gate::authorize('view', $followup->study);
        $data = $request->validate([
            'score' => 'nullable|integer|min:0|max:10',
            'feedback' => 'nullable|string|max:1000',
        ]);

        $followup->update($data + ['done_at' => now()]);

        return redirect()->back()->with('success', 'Control registrado.');
    }

    public function destroy(Followup $followup)
    {
        Gate::authorize('view', $followup->study);
        $followup->delete();

        return redirect()->back()->with('success', 'Control eliminado del plan.');
    }
}
