<?php

namespace App\Http\Controllers;

use App\Models\ArcoRequest;
use App\Models\AuditLog;
use App\Models\Patient;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

/**
 * Derechos ARCO (LFPDPPP): registro de solicitudes del titular + export de portabilidad
 * del expediente. Todo auditado (append-only).
 */
class ArcoController extends Controller
{
    public function index()
    {
        $requests = ArcoRequest::with('receiver:id,name', 'patient:id,first_name,paternal_last_name')
            ->latest('id')->limit(300)->get()
            ->map(fn (ArcoRequest $r) => [
                'id' => $r->id,
                'requester_name' => $r->requester_name,
                'requester_contact' => $r->requester_contact,
                'type' => $r->type,
                'type_label' => ArcoRequest::TYPES[$r->type] ?? $r->type,
                'details' => $r->details,
                'status' => $r->status,
                'status_label' => ArcoRequest::STATUSES[$r->status] ?? $r->status,
                'patient_id' => $r->patient_id,
                'patient' => $r->patient ? trim($r->patient->paternal_last_name . ' ' . $r->patient->first_name) : null,
                'created_at' => $r->created_at->format('d/m/Y'),
                'resolution_notes' => $r->resolution_notes,
            ]);

        return Inertia::render('Arco', [
            'requests' => $requests,
            'types' => ArcoRequest::TYPES,
            'statuses' => ArcoRequest::STATUSES,
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'requester_name' => 'required|string|max:255',
            'requester_contact' => 'nullable|string|max:255',
            'type' => 'required|in:' . implode(',', array_keys(ArcoRequest::TYPES)),
            'patient_id' => 'nullable|exists:patients,id',
            'details' => 'nullable|string|max:2000',
        ]);

        $arco = ArcoRequest::create($data + ['status' => 'recibida', 'received_by' => Auth::id()]);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'ARCO_REQUEST_CREATE',
            'patient_id' => $arco->patient_id,
            'description' => "Solicitud ARCO ({$arco->type}) registrada para '{$arco->requester_name}'",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return back()->with('success', 'Solicitud ARCO registrada.');
    }

    public function updateStatus(Request $request, ArcoRequest $arco)
    {
        $data = $request->validate([
            'status' => 'required|in:' . implode(',', array_keys(ArcoRequest::STATUSES)),
            'resolution_notes' => 'nullable|string|max:2000',
        ]);

        $antes = $arco->only(['status', 'resolution_notes', 'resolved_at']);
        $arco->update([
            'status' => $data['status'],
            'resolution_notes' => $data['resolution_notes'] ?? $arco->resolution_notes,
            'resolved_at' => in_array($data['status'], ['resuelta', 'rechazada'], true) ? now() : null,
        ]);

        // A1 (revisión 2026-11-25): la clase dice «todo auditado», pero resolver, rechazar o
        // reabrir una solicitud ARCO no dejaba rastro. La LFPDPPP pide poder demostrar cuándo y
        // cómo se atendió cada una (plazo de 20 días, art. 32).
        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'ARCO_REQUEST_STATUS',
            'patient_id' => $arco->patient_id,
            'description' => "Solicitud ARCO #{$arco->id}: {$antes['status']} → {$arco->status}",
            'model_type' => ArcoRequest::class,
            'model_id' => $arco->id,
            'old_values' => $antes,
            'new_values' => $arco->only(['status', 'resolution_notes', 'resolved_at']),
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return back()->with('success', 'Solicitud actualizada.');
    }

    /**
     * Export de portabilidad (LFPDPPP): conjunto consolidado de datos del titular en JSON.
     */
    public function exportPatient(Request $request, Patient $patient)
    {
        // IDOR: el export ARCO expone el expediente completo — exige alcance al paciente.
        \Illuminate\Support\Facades\Gate::authorize('view', $patient);
        $patient->load([
            'studies.studyTypes:id,name', 'studies.diagnoses', 'studies.costs',
            'studies.payments:id,total,created_at', 'studies.consentForms', 'studies.clinicalNotes',
        ]);

        $export = [
            'aviso' => 'Export de datos personales conforme al derecho de portabilidad (LFPDPPP). Documento confidencial.',
            'generado' => now()->toDateTimeString(),
            'generado_por' => Auth::user()?->name,
            'paciente' => [
                'expediente' => 'EXP-' . str_pad((string) $patient->id, 6, '0', STR_PAD_LEFT),
                'nombre' => trim($patient->paternal_last_name . ' ' . $patient->maternal_last_name . ' ' . $patient->first_name),
                'curp' => $patient->curp,
                'genero' => $patient->gender,
                'fecha_nacimiento' => optional($patient->birth_date)->toDateString(),
                'contacto' => ['telefono' => $patient->phone_primary, 'email' => $patient->email],
                'domicilio' => ['estado' => $patient->state, 'municipio' => $patient->municipality, 'direccion' => $patient->address],
                'antecedentes' => $patient->medical_history,
            ],
            'procedimientos' => $patient->studies->map(fn ($s) => [
                'folio' => $s->id,
                'fecha' => optional($s->study_date)->toDateString(),
                'tipos' => $s->studyTypes->pluck('name'),
                'diagnosticos' => $s->diagnoses->map(fn ($d) => ['cie' => $d->cie_code, 'titulo' => $d->cie_title, 'tipo' => $d->kind]),
                'cargo' => (float) $s->costs->sum('price'),
                'pagado' => (float) $s->payments->sum('total'),
                'consentimientos' => $s->consentForms->pluck('type'),
                'notas_clinicas' => $s->clinicalNotes->count(),
            ]),
        ];

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'PATIENT_DATA_EXPORT',
            'patient_id' => $patient->id,
            'description' => "Export de portabilidad (ARCO) del paciente #{$patient->id}",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        $filename = 'export-datos-EXP-' . str_pad((string) $patient->id, 6, '0', STR_PAD_LEFT) . '.json';

        return response()->json($export, 200, [
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    }
}
