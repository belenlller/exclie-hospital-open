<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\ClinicalPhoto;
use App\Models\Study;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;

/**
 * Fotografías clínicas del procedimiento (Pre-QX / Post-QX inmediato / Seguimiento).
 * Dato personal SENSIBLE (LFPDPPP): archivo en `uploads_disk` privado (GCS en nube), nunca público;
 * se sirve por este controlador con bitácora de acceso PHI. Requiere consentimiento fotográfico.
 *
 * Sirve a DOS pestañas sobre el mismo modelo, separadas por `purpose`:
 *  - «Fotografías clínicas» → `expediente` (documental, imprimible).
 *  - «Antes / Después»      → `comparativa` (set protocolizado, NO imprimible).
 */
class ClinicalPhotoController extends Controller
{
    /**
     * Lista las fotos del procedimiento (metadatos + URL servida).
     *
     * `?purpose=comparativa` devuelve SOLO el set protocolizado Antes/Después;
     * sin el parámetro devuelve solo las documentales del expediente. Las dos
     * pestañas comparten modelo pero NO deben mezclar contenido en pantalla:
     * la galería del expediente no es el lugar para el set de mama o abdomen.
     */
    public function index(Request $request, Study $study)
    {
        // Candado de objeto (revisión 2026-11-23): solo en el procedimiento que se alcanza a ver.
        Gate::authorize('view', $study);
        $purpose = $request->query('purpose') === ClinicalPhoto::PURPOSE_COMPARATIVA
            ? ClinicalPhoto::PURPOSE_COMPARATIVA
            : ClinicalPhoto::PURPOSE_EXPEDIENTE;

        $photos = $study->photos()->where('purpose', $purpose)->with('uploader:id,name')->get()
            ->map(fn (ClinicalPhoto $p) => [
                'id' => $p->id,
                'category' => $p->category,
                'category_label' => ClinicalPhoto::CATEGORIES[$p->category] ?? $p->category,
                'purpose' => $p->purpose,
                'view' => $p->view,
                'view_label' => $p->viewLabel(),
                'body_area' => $p->body_area,
                'photo_set_uid' => $p->photo_set_uid,
                'url' => route('photos.file', $p->id),
                'captured_at' => optional($p->captured_at)->format('d/m/Y H:i'),
                'notes' => $p->notes,
                'original_name' => $p->original_name,
                'uploaded_by' => $p->uploader?->name,
            ]);

        return response()->json(['photos' => $photos]);
    }

    /** Sube una fotografía clínica al procedimiento. */
    public function store(Request $request, Study $study)
    {
        Gate::authorize('view', $study);
        $validated = $request->validate([
            'category' => 'required|string|in:' . implode(',', array_keys(ClinicalPhoto::CATEGORIES)),
            'file' => 'required|image|mimes:jpg,jpeg,png,webp|max:15360', // 15 MB
            'captured_at' => 'nullable|date',
            'notes' => 'nullable|string|max:500',
            // Campos del set protocolizado (pestaña «Antes / Después»). Opcionales:
            // la galería documental no los manda y cae en el default `expediente`.
            'purpose' => 'nullable|string|in:' . implode(',', array_keys(ClinicalPhoto::PURPOSES)),
            'view' => 'nullable|string|in:' . implode(',', array_keys(ClinicalPhoto::VIEWS)),
            'body_area' => 'nullable|string|in:' . implode(',', array_keys(ClinicalPhoto::BODY_AREAS)),
            'photo_set_uid' => 'nullable|string|max:36',
        ]);

        $purpose = $validated['purpose'] ?? ClinicalPhoto::PURPOSE_EXPEDIENTE;

        $disk = config('filesystems.uploads_disk');
        $path = $request->file('file')->store("photos/{$study->id}", $disk);

        $photo = $study->photos()->create([
            'patient_id' => $study->patient_id,
            'category' => $validated['category'],
            'purpose' => $purpose,
            // Solo el set comparativo se clasifica por vista/área/sesión; en la
            // galería documental esos campos quedan nulos y no estorban.
            'view' => $purpose === ClinicalPhoto::PURPOSE_COMPARATIVA ? ($validated['view'] ?? null) : null,
            'body_area' => $purpose === ClinicalPhoto::PURPOSE_COMPARATIVA ? ($validated['body_area'] ?? null) : null,
            'photo_set_uid' => $purpose === ClinicalPhoto::PURPOSE_COMPARATIVA
                ? ($validated['photo_set_uid'] ?? (string) \Illuminate\Support\Str::uuid())
                : null,
            'path' => $path,
            'original_name' => $request->file('file')->getClientOriginalName(),
            'mime' => $request->file('file')->getMimeType(),
            'size' => $request->file('file')->getSize(),
            'captured_at' => $validated['captured_at'] ?? now(),
            'notes' => $validated['notes'] ?? null,
            'uploaded_by' => Auth::id(),
        ]);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'CLINICAL_PHOTO_UPLOAD',
            'patient_id' => $study->patient_id,
            'study_id' => $study->id,
            'description' => "Foto clínica '{$photo->category}' subida al procedimiento #{$study->id}",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return back()->with('success', 'Fotografía agregada.');
    }

    /** Sirve la imagen INLINE (para <img>), con bitácora de acceso PHI. */
    public function file(Request $request, ClinicalPhoto $photo)
    {
        // Antes se servía cualquier foto por su número a quien tuviera la pestaña.
        Gate::authorize('view', $photo->study);
        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'CLINICAL_PHOTO_VIEW',
            'patient_id' => $photo->patient_id,
            'study_id' => $photo->study_id,
            'description' => "Foto clínica #{$photo->id} consultada (procedimiento #{$photo->study_id})",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        $disk = Storage::disk(config('filesystems.uploads_disk'));
        abort_unless($disk->exists($photo->path), 404);

        // A1 (revisión 2026-11-25): se servía con el tipo que declaró el navegador al subirla y sin
        // `Content-Disposition` (en línea). Ahora el tipo sale del contenido; si no es imagen, se descarga.
        return \App\Support\ArchivoServido::responder($disk, $photo->path, basename($photo->path), [
            'Cache-Control' => 'private, max-age=300',
        ]);
    }

    /** Elimina una fotografía (archivo + registro), auditado. */
    public function destroy(Request $request, ClinicalPhoto $photo)
    {
        Gate::authorize('view', $photo->study);
        $disk = Storage::disk(config('filesystems.uploads_disk'));
        if ($disk->exists($photo->path)) {
            $disk->delete($photo->path);
        }

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'CLINICAL_PHOTO_DELETE',
            'patient_id' => $photo->patient_id,
            'study_id' => $photo->study_id,
            'description' => "Foto clínica #{$photo->id} eliminada (procedimiento #{$photo->study_id})",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        $photo->delete();

        return back()->with('success', 'Fotografía eliminada.');
    }
}
