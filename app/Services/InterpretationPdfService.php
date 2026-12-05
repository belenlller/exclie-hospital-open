<?php

namespace App\Services;

use App\Models\Interpretation;
use App\Models\ResultToken;
use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as PdfDocument;
use Illuminate\Support\Facades\Storage;

/**
 * Genera el PDF de resultados de una interpretación (paridad con
 * EstudiosController::interpretacionpdfAction del legacy + vista interpretacionpdf.phtml):
 * membrete del centro, datos del paciente/estudio, texto del hallazgo, firma del médico
 * con cédula profesional y QR de acceso al portal de resultados.
 *
 * NOM-004: el PDF SIEMPRE se construye desde la versión vigente (is_current) de la
 * interpretación; nunca se edita una interpretación para generarlo.
 */
class InterpretationPdfService
{
    /**
     * Construye el documento PDF de la interpretación.
     */
    public function build(Interpretation $interpretation): PdfDocument
    {
        // NOM-004: si piden una versión histórica, se resuelve a la versión vigente
        // del mismo (estudio, tipo de estudio). El PDF refleja el reporte oficial actual.
        if (! $interpretation->is_current) {
            $current = Interpretation::where('study_id', $interpretation->study_id)
                ->where('study_type_id', $interpretation->study_type_id)
                ->where('is_current', true)
                ->first();
            $interpretation = $current ?? $interpretation;
        }

        $interpretation->load(['study.patient', 'study.doctor', 'study.branch', 'user', 'studyType', 'reviewer', 'approver']);

        $study = $interpretation->study;

        // QR → URL pública tokenizada del portal (mecanismo result_tokens, 72h).
        // Reemplaza el "usuario = ID / contraseña = fecha de nacimiento" del legacy (inseguro).
        //
        // El portal de resultados TODAVÍA NO EXISTE en este sistema. Mientras no exista:
        //  · no se emite token — cada PDF creaba una fila en `result_tokens` que nadie podía usar;
        //  · no se dibuja QR ni se imprime dirección. Un QR que lleva a la pantalla de acceso, bajo
        //    un texto que promete «consulte y descargue este resultado en línea», es una promesa
        //    que el sistema no puede cumplir — impresa en un documento clínico que se le entrega
        //    a la paciente. Se prefiere no ofrecerlo a ofrecerlo en falso.
        // Cuando la ruta exista, el bloque vuelve solo: no hay que acordarse de nada.
        $hayPortal = \Illuminate\Support\Facades\Route::has('results.token');
        $token = $hayPortal ? ResultToken::issueFor($study) : null;
        $portalUrl = $hayPortal ? \App\Support\PublicUrl::route('results.token', ['token' => $token->token]) : null;

        // Firma/cédula: del APROBADOR cuando existe (separación autor/validador);
        // fallback al autor (comportamiento previo) si approved_by es null.
        $signer = $interpretation->approver ?? $interpretation->user;
        // la firma vive en el disco de uploads (GCS no tiene ruta local) → data URI.
        // 'public' queda de respaldo para firmas cargadas antes del cambio.
        $signaturePath = null;
        if ($signer?->signature_path) {
            foreach ([config('filesystems.uploads_disk'), 'public'] as $diskName) {
                $disk = Storage::disk($diskName);
                if ($disk->exists($signer->signature_path)) {
                    $signaturePath = 'data:image/png;base64,'.base64_encode($disk->get($signer->signature_path));
                    break;
                }
            }
        }

        return Pdf::loadView('interpretation-pdf', [
            'interpretation' => $interpretation,
            'study' => $study,
            'patient' => $study->patient,
            'doctor' => $study->doctor,           // Médico tratante (que envía)
            'radiologist' => $signer, // Médico responsable que firma (aprobador o autor)
            'qrDataUri' => $portalUrl ? $this->qrDataUri($portalUrl) : null,
            'portalUrl' => $portalUrl,
            'tokenExpiresAt' => $token?->expires_at,
            'signaturePath' => $signaturePath,
            // Folio de integridad: hash del sello criptográfico (si el documento fue sellado).
            'sealHash' => \App\Models\DocumentSeal::where('sealable_type', \App\Models\Interpretation::class)
                ->where('sealable_id', $interpretation->id)->latest('id')->value('seal_hash'),
        ])->setPaper('letter');
    }

    /**
     * Nombre de archivo con paridad legacy: "YYYY-MM-DD Apellidos Nombre.pdf".
     */
    public function filename(Interpretation $interpretation): string
    {
        $patient = $interpretation->study->patient;
        $name = trim("{$patient->paternal_last_name} {$patient->maternal_last_name} {$patient->first_name}");
        $date = $interpretation->study->study_date?->format('Y-m-d') ?? now()->format('Y-m-d');

        return "{$date} {$name}.pdf";
    }

    /** QR del portal, embebido para que dompdf lo rasterice dentro del documento. */
    private function qrDataUri(string $content): string
    {
        return app(QrCodeService::class)->dataUri($content);
    }
}
