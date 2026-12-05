<?php

namespace App\Http\Controllers;

use App\Models\Lead;
use App\Models\Patient;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * CRM ligero del embudo comercial (mejoras de corta estancia, §1.1): la cirugía electiva
 * empieza en un lead, no en admisión. Alta, avance de estado y conversión a paciente.
 */
class LeadController extends Controller
{
    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'phone' => 'nullable|string|max:30',
            'source' => 'required|in:' . implode(',', array_keys(Lead::SOURCES)),
            'study_type_id' => 'nullable|exists:study_types,id',
            'notes' => 'nullable|string|max:1000',
            'next_action_at' => 'nullable|date',
        ]);

        Lead::create($data + ['created_by' => Auth::id()]);

        return redirect()->back()->with('success', 'Lead registrado en el embudo.');
    }

    public function update(Request $request, Lead $lead)
    {
        $data = $request->validate([
            'status' => 'required|in:' . implode(',', array_keys(Lead::STATUSES)),
            'notes' => 'nullable|string|max:1000',
            'next_action_at' => 'nullable|date',
        ]);

        $lead->update($data);

        return redirect()->back()->with('success', 'Lead actualizado.');
    }

    /** Convierte el lead en paciente (alta mínima de mostrador) y lo liga. */
    public function convert(Request $request, Lead $lead)
    {
        // Revisión de seguridad 2026-11-25: convertir ABRE UN EXPEDIENTE. Bastaba poder editar en
        // Marketing; ahora pide además dar de alta pacientes (lo mismo que Admisión) y deja rastro.
        abort_unless(\App\Support\ViewAccess::allowsCap($request->user(), 'menu.pacientes', 'crear'), 403,
            'Convertir un lead abre un expediente: pide a Admisión que lo haga.');
        if ($lead->converted_patient_id) {
            return redirect()->back()->with('error', 'Este lead ya fue convertido a paciente.');
        }

        // La fecha de nacimiento es obligatoria en el expediente (NOM-004) y la columna es
        // NOT NULL: se pide al convertir en lugar de intentar crear al paciente sin ella.
        $data = $request->validate([
            'birth_date' => 'required|date|before:today',
            'gender' => 'nullable|in:M,F,Otro',
            'municipality' => 'nullable|string|max:120',
        ], [
            'birth_date.required' => 'La fecha de nacimiento es obligatoria para abrir el expediente.',
            'birth_date.before' => 'La fecha de nacimiento debe ser anterior a hoy.',
        ]);

        // Alta mínima; el resto de la ficha se completa en admisión (esquema único de paciente).
        // OJO: en `patients` son NOT NULL sin default `municipality` y `phone_primary`, además
        // de `birth_date`; hay que mandarlos todos o el INSERT truena en MySQL estricto.
        $parts = preg_split('/\s+/', trim($lead->name), 3);
        $patient = Patient::create([
            'first_name' => $parts[0] ?? $lead->name,
            'paternal_last_name' => $parts[1] ?? '—',
            'maternal_last_name' => $parts[2] ?? null,
            'gender' => $data['gender'] ?? 'F',
            'birth_date' => $data['birth_date'],
            'municipality' => $data['municipality'] ?? 'CHIHUAHUA',
            'phone_primary' => $lead->phone ?: '—',
        ]);

        $lead->update(['converted_patient_id' => $patient->id, 'status' => 'valoracion']);
        \App\Models\AuditLog::create([
            'user_id' => $request->user()->id, 'action' => 'LEAD_CONVERTED_TO_PATIENT', 'patient_id' => $patient->id,
            'model_type' => \App\Models\Lead::class, 'model_id' => $lead->id,
            'description' => "Lead #{$lead->id} convertido en el expediente #{$patient->id} desde Marketing.",
            'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', "Lead convertido: paciente #{$patient->id} creado (completar ficha en admisión).");
    }

    public function destroy(Lead $lead)
    {
        $lead->delete();

        return redirect()->back()->with('success', 'Lead eliminado.');
    }
}
