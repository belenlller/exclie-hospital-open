<?php

namespace App\Http\Controllers;

use App\Enums\StudyStatus;
use App\Models\AuditLog;
use App\Models\Bed;
use App\Models\BedAssignment;
use App\Models\EmergencyVisit;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Study;
use App\Models\StudyType;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

/**
 * URGENCIAS (B8): tablero del día — llegadas, triage 5 niveles, atención y
 * desenlace (alta u hospitalización convirtiendo la visita en Study + cama del
 * área de Urgencias, reusando cobro/expediente existentes). Escrituras de PHI
 * selladas en audit_log. El descriptor de triage se pinta server-side (§6).
 */
class EmergencyController extends Controller
{
    public function index(Request $request)
    {
        // M8 (revisión 2026-11-23): el tablero se acota a la unidad, con la fuente única de la
        // casa (`User::scopedBranch()`): sin «ver todas las unidades», solo la propia; sin
        // unidad asignada, nada. NO se acota al médico asignado a propósito: en Urgencias el
        // médico toma al siguiente paciente de la fila, que todavía no es de nadie.
        $branchId = $request->user()->scopedBranch($request->input('branch_id'));

        $visits = EmergencyVisit::with(['patient:id,first_name,paternal_last_name,maternal_last_name,birth_date,gender', 'triageBy:id,name', 'attendedBy:id,name'])
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->where(function ($q) {
                // El tablero muestra el día en curso + lo que siga abierto de días previos.
                $q->whereDate('arrived_at', today())
                    ->orWhereNotIn('status', ['alta', 'ingreso']);
            })
            ->orderByRaw('CASE WHEN triage_level IS NULL THEN 0 ELSE triage_level END')
            ->orderBy('arrived_at')
            ->get();

        return Inertia::render('Emergency', [
            'visits' => $visits,
            'triageCatalog' => EmergencyVisit::TRIAGE,
            'statusCatalog' => EmergencyVisit::STATUSES,
            'patients' => Patient::orderBy('paternal_last_name')
                ->get(['id', 'first_name', 'paternal_last_name', 'maternal_last_name'])
                ->map(fn ($p) => ['id' => $p->id, 'name' => $p->full_name]),
            'beds' => Bed::where('active', true)->where('status', 'disponible')
                ->orderBy('area')->orderBy('name')->get(['id', 'name', 'area']),
            'kpis' => [
                'espera' => $visits->where('status', 'espera')->count(),
                'atencion' => $visits->where('status', 'atencion')->count(),
                'criticos' => $visits->whereIn('triage_level', [1, 2])->whereNotIn('status', ['alta', 'ingreso'])->count(),
                'hoy' => EmergencyVisit::whereDate('arrived_at', today())
                    ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))->count(),
            ],
            'successMessage' => session('success'),
        ]);
    }

    /** Registro de llegada. */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'patient_id' => 'required|integer|exists:patients,id',
            'chief_complaint' => 'required|string|max:500',
            'notes' => 'nullable|string|max:1000',
        ]);

        $visit = EmergencyVisit::create([
            ...$validated,
            // M8: la llegada queda en la unidad de quien la registra (antes, siempre en la
            // primera unidad de la tabla: con el tablero acotado, la recepción de otra unidad
            // no habría vuelto a ver a su paciente).
            'branch_id' => $request->user()->branch_id ?? \App\Models\Branch::first()?->id,
            'arrived_at' => now(),
            'status' => 'espera',
        ]);

        $this->audit($request, $visit, 'EMERGENCY_ARRIVAL', 'Llegada a Urgencias registrada');

        return redirect()->back()->with('success', 'Llegada registrada. Pendiente de triage.');
    }

    /** Triage: nivel 1–5 + signos vitales. */
    public function triage(Request $request, EmergencyVisit $visit)
    {
        $this->autorizarUnidad($request, $visit);
        $validated = $request->validate([
            'triage_level' => 'required|integer|between:1,5',
            'vital_ta' => 'nullable|string|max:20',
            'vital_fc' => 'nullable|integer|between:0,400',
            'vital_fr' => 'nullable|integer|between:0,120',
            'vital_temp' => 'nullable|numeric|between:25,45',
            'vital_spo2' => 'nullable|integer|between:0,100',
            'notes' => 'nullable|string|max:1000',
        ]);

        $visit->update([
            ...$validated,
            'triage_at' => now(),
            'triage_by' => Auth::id(),
        ]);

        $info = EmergencyVisit::TRIAGE[$validated['triage_level']];
        $this->audit($request, $visit, 'EMERGENCY_TRIAGE', "Triage nivel {$validated['triage_level']} ({$info['label']})");

        return redirect()->back()->with('success', "Triage asignado: {$info['label']} — {$info['target']}.");
    }

    /** Transiciones simples de estado: atencion | observacion | alta. */
    public function setStatus(Request $request, EmergencyVisit $visit)
    {
        $this->autorizarUnidad($request, $visit);
        $validated = $request->validate(['status' => 'required|in:atencion,observacion,alta']);
        $status = $validated['status'];

        $visit->update([
            'status' => $status,
            ...($status === 'atencion' ? ['attention_started_at' => now(), 'attended_by' => Auth::id()] : []),
            ...($status === 'alta' ? ['discharged_at' => now()] : []),
        ]);

        $this->audit($request, $visit, 'EMERGENCY_STATUS', 'Estado de visita → '.EmergencyVisit::STATUSES[$status]);

        return redirect()->back()->with('success', 'Estado actualizado: '.EmergencyVisit::STATUSES[$status].'.');
    }

    /**
     * Conversión a HOSPITALIZACIÓN: crea el Study (Consulta de urgencias) para que
     * la visita entre al expediente/cobro existentes y, si se eligió cama, la ocupa
     * vía BedAssignment (mismo flujo del módulo de camas).
     */
    public function admit(Request $request, EmergencyVisit $visit)
    {
        $this->autorizarUnidad($request, $visit);
        $validated = $request->validate(['bed_id' => 'nullable|integer|exists:beds,id']);

        $study = DB::transaction(function () use ($visit, $validated) {
            $study = Study::create([
                'patient_id' => $visit->patient_id,
                'branch_id' => $visit->branch_id,
                'payer_id' => Payer::where('name', 'Público en General')->first()?->id,
                'study_date' => now(),
                'status' => StudyStatus::EN_PROCESO,
                'notes' => 'Ingreso desde Urgencias — '.$visit->chief_complaint,
            ]);
            if ($type = StudyType::where('name', 'Consulta de urgencias')->first()) {
                $study->studyTypes()->syncWithoutDetaching([$type->id]);
            }

            if (! empty($validated['bed_id'])) {
                $bed = Bed::lockForUpdate()->find($validated['bed_id']);
                if ($bed && $bed->status === 'disponible') {
                    BedAssignment::create([
                        'bed_id' => $bed->id,
                        'study_id' => $study->id,
                        'patient_id' => $visit->patient_id,
                        'assigned_by' => Auth::id(),
                        'assigned_at' => now(),
                    ]);
                    $bed->update(['status' => 'ocupada']);
                }
            }

            $visit->update(['status' => 'ingreso', 'study_id' => $study->id]);

            return $study;
        });

        $this->audit($request, $visit, 'EMERGENCY_ADMIT', "Hospitalizado desde Urgencias (procedimiento #{$study->id})");

        return redirect()->back()->with('success', "Paciente hospitalizado — procedimiento #{$study->id} creado.");
    }

    /** Impreso: Hoja de Urgencias / Triage (NOM-004: nota inicial de urgencias). */
    public function print(Request $request, EmergencyVisit $visit)
    {
        $this->autorizarUnidad($request, $visit);
        $visit->load(['patient', 'triageBy:id,name', 'attendedBy:id,name', 'study']);

        $this->audit($request, $visit, 'EMERGENCY_PRINT', 'Impresión de Hoja de Urgencias');

        return view('print.emergency', ['visit' => $visit]);
    }

    /**
     * M8: acceso por número de visita, mismo criterio que el tablero y que `StudyPolicy`:
     * sin «ver todas las unidades», solo las de la unidad propia (sin unidad = sin alcance).
     */
    private function autorizarUnidad(Request $request, EmergencyVisit $visit): void
    {
        $usuario = $request->user();
        abort_unless(
            $usuario->seesAllBranches() || (int) $visit->branch_id === (int) ($usuario->branch_id ?? -1),
            403,
        );
    }

    private function audit(Request $request, EmergencyVisit $visit, string $action, string $description): void
    {
        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => $action,
            'patient_id' => $visit->patient_id,
            'study_id' => $visit->study_id,
            'model_type' => EmergencyVisit::class,
            'model_id' => $visit->id,
            'description' => $description." (visita #{$visit->id})",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
    }
}
