<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\BloodUnit;
use App\Models\Patient;
use App\Models\TransfusionRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * BANCO DE SANGRE (B9): inventario de hemocomponentes por grupo/Rh y solicitudes
 * de transfusión. La reserva toma unidades COMPATIBLES exactas (grupo idéntico —
 * la matriz de compatibilidad completa es decisión clínica, fuera del demo) en
 * orden de caducidad (FEFO). Escrituras de PHI → audit_log; impreso de solicitud.
 */
class BloodBankController extends Controller
{
    public function index(Request $request)
    {
        $units = BloodUnit::orderBy('expires_at')->get();
        $requests = $this->alcance(TransfusionRequest::query(), $request->user())->with(['patient:id,first_name,paternal_last_name,maternal_last_name', 'requestedBy:id,name', 'units:id,transfusion_request_id,component,blood_type,donor_code,status,expires_at'])
            ->orderByDesc('created_at')->limit(100)->get();

        // Tablero: disponibles por componente × grupo (la caducidad se deriva en lectura).
        $matrix = $units
            ->filter(fn ($u) => $u->status === 'disponible' && ! $u->expires_at->isPast())
            ->groupBy('component')
            ->map(fn ($g) => $g->groupBy('blood_type')->map->count());

        return Inertia::render('BloodBank', [
            'units' => $units,
            'requests' => $requests,
            'matrix' => $matrix,
            'componentCatalog' => BloodUnit::COMPONENTS,
            'urgencyCatalog' => TransfusionRequest::URGENCIES,
            'bloodTypes' => ['O+', 'O-', 'A+', 'A-', 'B+', 'B-', 'AB+', 'AB-'],
            'patients' => Patient::orderBy('paternal_last_name')
                ->get(['id', 'first_name', 'paternal_last_name', 'maternal_last_name'])
                ->map(fn ($p) => ['id' => $p->id, 'name' => $p->full_name]),
            'successMessage' => session('success'),
        ]);
    }

    /** Alta de unidad al inventario. */
    public function storeUnit(Request $request)
    {
        $validated = $request->validate([
            'component' => 'required|in:'.implode(',', array_keys(BloodUnit::COMPONENTS)),
            'blood_type' => 'required|in:O+,O-,A+,A-,B+,B-,AB+,AB-',
            'donor_code' => 'nullable|string|max:40',
            'collected_at' => 'required|date',
            'expires_at' => 'required|date|after:collected_at',
            'notes' => 'nullable|string|max:255',
        ]);

        $unit = BloodUnit::create([...$validated, 'status' => 'disponible']);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'BLOOD_UNIT_IN',
            'description' => "Unidad #{$unit->id} ({$unit->component_label} {$unit->blood_type}) ingresada al Banco de Sangre",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', "Unidad {$unit->component_label} {$unit->blood_type} registrada.");
    }

    /** Nueva solicitud de transfusión. */
    public function storeRequest(Request $request)
    {
        $validated = $request->validate([
            'patient_id' => 'required|integer|exists:patients,id',
            'component' => 'required|in:'.implode(',', array_keys(BloodUnit::COMPONENTS)),
            'blood_type' => 'required|in:O+,O-,A+,A-,B+,B-,AB+,AB-',
            'units_requested' => 'required|integer|between:1,10',
            'urgency' => 'required|in:programada,urgente,inmediata',
            'reason' => 'required|string|max:500',
            'notes' => 'nullable|string|max:1000',
        ]);

        $req = TransfusionRequest::create([
            ...$validated,
            'status' => 'solicitada',
            'requested_by' => Auth::id(),
        ]);

        $this->audit($request, $req, 'TRANSFUSION_REQUEST', 'Solicitud de transfusión creada');

        return redirect()->back()->with('success', 'Solicitud de transfusión registrada.');
    }

    /** Reserva FEFO de unidades compatibles (grupo exacto) para la solicitud. */
    public function reserve(Request $request, TransfusionRequest $transfusionRequest)
    {
        $this->autorizar($request, $transfusionRequest);
        if ($transfusionRequest->status !== 'solicitada') {
            throw ValidationException::withMessages(['status' => 'La solicitud ya no está pendiente de reserva.']);
        }

        $reserved = DB::transaction(function () use ($transfusionRequest) {
            $units = BloodUnit::where('component', $transfusionRequest->component)
                ->where('blood_type', $transfusionRequest->blood_type)
                ->where('status', 'disponible')
                ->whereDate('expires_at', '>=', today())
                ->orderBy('expires_at') // FEFO: primero lo que caduca antes
                ->lockForUpdate()
                ->limit($transfusionRequest->units_requested)
                ->get();

            if ($units->count() < $transfusionRequest->units_requested) {
                return 0;
            }

            foreach ($units as $u) {
                $u->update(['status' => 'reservada', 'transfusion_request_id' => $transfusionRequest->id]);
            }
            $transfusionRequest->update(['status' => 'reservada']);

            return $units->count();
        });

        if ($reserved === 0) {
            throw ValidationException::withMessages([
                'units' => 'Inventario insuficiente de '.$transfusionRequest->component_label." {$transfusionRequest->blood_type} vigente.",
            ]);
        }

        $this->audit($request, $transfusionRequest, 'TRANSFUSION_RESERVE', "{$reserved} unidad(es) reservadas (FEFO)");

        return redirect()->back()->with('success', "{$reserved} unidad(es) reservadas para la solicitud #{$transfusionRequest->id}.");
    }

    /** Cierre de la solicitud: transfundida (consume unidades) o cancelada (las libera). */
    public function close(Request $request, TransfusionRequest $transfusionRequest)
    {
        $this->autorizar($request, $transfusionRequest);
        $validated = $request->validate(['status' => 'required|in:transfundida,cancelada']);
        $status = $validated['status'];

        DB::transaction(function () use ($transfusionRequest, $status) {
            $unitStatus = $status === 'transfundida'
                ? ['status' => 'transfundida']
                : ['status' => 'disponible', 'transfusion_request_id' => null];
            $transfusionRequest->units()->update($unitStatus);
            $transfusionRequest->update([
                'status' => $status,
                'transfused_at' => $status === 'transfundida' ? now() : null,
            ]);
        });

        $this->audit($request, $transfusionRequest, 'TRANSFUSION_CLOSE', 'Solicitud → '.TransfusionRequest::STATUSES[$status]);

        return redirect()->back()->with('success', 'Solicitud '.strtolower(TransfusionRequest::STATUSES[$status]).'.');
    }

    /** Impreso: Solicitud de transfusión (para firma del médico tratante). */
    public function print(Request $request, TransfusionRequest $transfusionRequest)
    {
        $this->autorizar($request, $transfusionRequest);
        $transfusionRequest->load(['patient', 'requestedBy:id,name', 'units']);

        $this->audit($request, $transfusionRequest, 'TRANSFUSION_PRINT', 'Impresión de solicitud de transfusión');

        return view('print.transfusion', ['req' => $transfusionRequest]);
    }

    /**
     * M8 (revisión 2026-11-23): qué solicitudes de transfusión alcanza el usuario. Antes, las de
     * todo el hospital (paciente, grupo, motivo clínico).
     *  · UNIDAD: la solicitud no guarda unidad ni procedimiento (la pantalla la pide por
     *    paciente, y el paciente no tiene unidad), así que se atribuye a la unidad de QUIEN LA
     *    PIDIÓ; si cuelga de un procedimiento, a la de ese procedimiento. Sin migración: es el
     *    dato que ya existe.
     *  · MÉDICO que solo alcanza sus procedimientos (`StudyPolicy::onlyAssigned`): las que él
     *    pidió o las de sus procedimientos. El inventario de unidades (sin datos de paciente)
     *    sigue siendo del banco completo.
     */
    private function alcance($query, \App\Models\User $user)
    {
        if (! $user->seesAllBranches()) {
            $b = $user->branch_id ?? -1;
            $query->where(fn ($w) => $w
                ->whereHas('study', fn ($s) => $s->where('branch_id', $b))
                ->orWhere(fn ($sin) => $sin->whereNull('study_id')
                    ->whereHas('requestedBy', fn ($u) => $u->where('branch_id', $b))));
        }
        if (\App\Policies\StudyPolicy::onlyAssigned($user)) {
            $query->where(fn ($w) => $w->where('requested_by', $user->id)
                ->orWhereHas('study', fn ($s) => $s->where('radiologist_id', $user->id)));
        }

        return $query;
    }

    private function autorizar(Request $request, TransfusionRequest $req): void
    {
        abort_unless($this->alcance(TransfusionRequest::whereKey($req->id), $request->user())->exists(), 403);
    }

    private function audit(Request $request, TransfusionRequest $req, string $action, string $description): void
    {
        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => $action,
            'patient_id' => $req->patient_id,
            'study_id' => $req->study_id,
            'model_type' => TransfusionRequest::class,
            'model_id' => $req->id,
            'description' => $description." (solicitud #{$req->id})",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
    }
}
