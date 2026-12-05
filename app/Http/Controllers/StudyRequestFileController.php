<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\ClinicalFile;
use App\Models\Study;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;

/**
 * Adjuntos de la ORDEN DE SOLICITUD del procedimiento (tab Solicitud de la Lista de
 * Trabajo): la hoja con la que el paciente llega — el IMSS lo manda con una orden, la
 * aseguradora con un pase, otro médico con un envío — y que tiene que quedar archivada,
 * no en el escritorio de recepción.
 *
 * NO inventa tabla: reusa el aparato de adjuntos del expediente (`clinical_files`, misma
 * tabla y mismo disco `filesystems.uploads_disk` que ExpedienteController) con
 * `kind = solicitud`. Así la orden queda en el EXPEDIENTE del paciente y no colgada de
 * una sola pantalla.
 *
 * Alta, consulta y baja dejan bitácora: es acceso a PHI. El control de acceso a nivel de
 * objeto es el de la casa (StudyPolicy: unidad + médico asignado), no un gate de rol
 * suelto — un adjunto alcanzable por ID sería el mismo IDOR que ya se cerró en M-003.
 */
class StudyRequestFileController extends Controller
{
    /** Subir una orden de solicitud (PDF o imagen, hasta el tope de config/subidas.php). */
    public function store(Request $request, Study $study)
    {
        // IDOR: el adjunto hereda la autorización del procedimiento al que se anexa.
        Gate::authorize('view', $study);

        $validated = $request->validate([
            'title' => 'nullable|string|max:255',
            // Mismo tope que los adjuntos del expediente; sin DICOM: una orden del IMSS o
            // de una aseguradora llega en PDF o en foto, nunca como estudio de imagen.
            'file' => 'required|file|max:'.\App\Support\Subidas::maxKb().'|mimes:pdf,jpg,jpeg,png,webp',
        ], \App\Support\Subidas::mensajes());

        $file = $request->file('file');
        $disk = config('filesystems.uploads_disk');
        $path = \App\Support\Subidas::guardar($file, "expedientes/{$study->patient_id}/solicitudes");

        $record = ClinicalFile::create([
            'patient_id' => $study->patient_id,
            'study_id' => $study->id,
            'uploaded_by' => Auth::id(),
            'kind' => ClinicalFile::KIND_SOLICITUD,
            // Sin título capturado, el nombre del archivo (la recepcionista sube en lote).
            'title' => ($validated['title'] ?? null) ?: $file->getClientOriginalName(),
            'file_path' => $path,
            'mime' => $file->getClientMimeType(),
            'size' => $file->getSize(),
        ]);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'STUDY_REQUEST_FILE_UPLOAD',
            'patient_id' => $study->patient_id,
            'study_id' => $study->id,
            'description' => "Orden de solicitud '{$record->title}' adjuntada al procedimiento #{$study->id}",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', 'Orden de solicitud adjuntada.');
    }

    /** Descarga/visualización autenticada, con bitácora de acceso a PHI. */
    public function download(Request $request, ClinicalFile $clinicalFile)
    {
        $this->authorizeRequestFile($clinicalFile);

        $disk = Storage::disk(config('filesystems.uploads_disk'));
        abort_unless($disk->exists($clinicalFile->file_path), 404);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'STUDY_REQUEST_FILE_VIEW',
            'patient_id' => $clinicalFile->patient_id,
            'study_id' => $clinicalFile->study_id,
            'description' => "Orden de solicitud '{$clinicalFile->title}' consultada (procedimiento #{$clinicalFile->study_id})",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        // Por partes (readStream), nunca `get()`: ver ExpedienteController::downloadFile.
        return $disk->download($clinicalFile->file_path, basename($clinicalFile->file_path), [
            'Content-Type' => $clinicalFile->mime ?? 'application/octet-stream',
        ]);
    }

    /**
     * Baja del adjunto. Bajo el candado `can:eliminar` de la ruta (mismo criterio que el
     * resto de las bajas del expediente). El archivo se borra del disco, pero la bitácora
     * del alta Y la de la baja se quedan: `audit_log` es append-only y son cosas distintas.
     */
    public function destroy(Request $request, ClinicalFile $clinicalFile)
    {
        $this->authorizeRequestFile($clinicalFile);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'STUDY_REQUEST_FILE_DELETE',
            'patient_id' => $clinicalFile->patient_id,
            'study_id' => $clinicalFile->study_id,
            'description' => "Orden de solicitud '{$clinicalFile->title}' eliminada del procedimiento #{$clinicalFile->study_id}",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        Storage::disk(config('filesystems.uploads_disk'))->delete($clinicalFile->file_path);
        $clinicalFile->delete();

        return redirect()->back()->with('success', 'Orden de solicitud eliminada; la baja queda en la bitácora.');
    }

    /**
     * Estas rutas SOLO sirven órdenes de solicitud: un adjunto de otro kind responde 404
     * (no 403) para no confirmar por ID qué hay en el expediente. El alcance a nivel de
     * objeto lo pone el procedimiento; si el estudio ya no existe, cae al expediente del
     * paciente (PatientPolicy).
     */
    private function authorizeRequestFile(ClinicalFile $file): void
    {
        abort_unless($file->kind === ClinicalFile::KIND_SOLICITUD, 404);

        $study = $file->study;
        Gate::authorize('view', $study ?: $file->patient()->firstOrFail());
    }
}
