<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\PathologyStudy;
use App\Models\Study;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

/**
 * Solicitud de Estudio Histopatológico + trazabilidad de la muestra (etiqueta de patología).
 * Acceso/alta/baja auditados (PHI). Vinculado al estudio (expediente), mismo patrón que
 * ImplantController.
 */
class PathologyController extends Controller
{
    public function store(Request $request, Study $study)
    {
        // Candado de objeto (revisión 2026-11-23): solo en el procedimiento que se alcanza a ver.
        Gate::authorize('view', $study);
        $data = $request->validate([
            'pathologist_name' => 'nullable|string|max:255',
            'diagnosis' => 'nullable|string',
            'specimen' => 'nullable|string|max:255',
            'observations' => 'nullable|string',
            'sample_date' => 'nullable|date',
            'type' => 'nullable|in:transoperatorio,definitivo',
        ]);

        $pathology = $study->pathologyStudies()->create($data + [
            'patient_id' => $study->patient_id,
            'requested_by' => Auth::id(),
            'registered_by' => Auth::id(),
        ]);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'PATHOLOGY_REQUEST',
            'patient_id' => $study->patient_id,
            'study_id' => $study->id,
            'description' => "Solicitud de estudio histopatológico '{$pathology->folio}' (espécimen: {$pathology->specimen}) registrada en el procedimiento #{$study->id}",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return back()->with('success', "Solicitud de histopatología {$pathology->folio} registrada.");
    }

    public function updateStatus(Request $request, PathologyStudy $pathologyStudy)
    {
        Gate::authorize('view', $pathologyStudy->study);
        $data = $request->validate([
            'status' => 'required|in:solicitado,en_proceso,resultado_recibido',
            'result' => 'nullable|string',
        ]);

        $pathologyStudy->update($data);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'PATHOLOGY_STATUS_UPDATE',
            'patient_id' => $pathologyStudy->patient_id,
            'study_id' => $pathologyStudy->study_id,
            'description' => "Estudio histopatológico '{$pathologyStudy->folio}' actualizado a estatus '{$data['status']}'",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return back()->with('success', 'Estudio histopatológico actualizado.');
    }

    public function destroy(Request $request, PathologyStudy $pathologyStudy)
    {
        Gate::authorize('view', $pathologyStudy->study);
        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'PATHOLOGY_DELETE',
            'patient_id' => $pathologyStudy->patient_id,
            'study_id' => $pathologyStudy->study_id,
            'description' => "Solicitud de histopatología '{$pathologyStudy->folio}' eliminada del procedimiento #{$pathologyStudy->study_id}",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        $pathologyStudy->delete();

        return back()->with('success', 'Solicitud de histopatología eliminada.');
    }
}
