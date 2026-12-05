<?php

namespace App\Mail;

use App\Models\Interpretation;
use App\Services\InterpretationPdfService;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Correo de entrega de resultados al paciente (paridad con enviarinterpretacion del legacy):
 * mensaje en español con el PDF del reporte adjunto y el enlace tokenizado al portal.
 */
class InterpretationResultMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public Interpretation $interpretation,
        public string $portalUrl,
    ) {}

    public function envelope(): Envelope
    {
        $studyType = $this->interpretation->studyType->name ?? 'estudio';
        // El asunto llevaba escrita la marca de OTRO sistema de la familia (el nombre de otra
        // clínica): el paciente de esta clínica recibía un correo firmado por una
        // institución que no lo atendió. La identidad se resuelve por datos, como el membrete.
        $org = \App\Support\ClinicIdentity::current();

        return new Envelope(
            subject: trim("Resultados de su {$studyType}".($org->name ? " — {$org->name}" : '')),
        );
    }

    public function content(): Content
    {
        $patient = $this->interpretation->study->patient;

        return new Content(
            view: 'emails.interpretation-result',
            with: [
                'patientName' => trim("{$patient->first_name} {$patient->paternal_last_name}"),
                'studyTypeName' => $this->interpretation->studyType->name ?? 'Estudio clínico',
                'studyDate' => $this->interpretation->study->study_date,
                'portalUrl' => $this->portalUrl,
            ],
        );
    }

    /**
     * Adjunta el PDF del reporte (como hace el legacy con addPDF en PhpMailerService).
     */
    public function attachments(): array
    {
        $service = app(InterpretationPdfService::class);
        $pdf = $service->build($this->interpretation);

        return [
            Attachment::fromData(fn () => $pdf->output(), $service->filename($this->interpretation))
                ->withMime('application/pdf'),
        ];
    }
}
