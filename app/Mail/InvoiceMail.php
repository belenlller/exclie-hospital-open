<?php

namespace App\Mail;

use App\Models\Invoice;
use App\Models\Setting;
use App\Support\ClinicIdentity;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Reenvío del CFDI al receptor, con PDF y XML adjuntos.
 *
 * POR QUÉ NO SE USA EL ENVÍO DE FACTURAPI. Facturapi manda el correo desde SU dominio: el
 * cliente pedía que el CFDI saliera de la cuenta de facturación de la clínica, y eso solo
 * se cumple mandándolo nosotros. La dirección de salida es un AJUSTE (`billing_from_email`,
 * Configuración), nunca una constante: quemarla es el hallazgo de auditoría otra vez.
 *
 * El XML va adjunto además del PDF porque el CFDI que vale ante el SAT es el XML; un
 * reenvío que solo manda el PDF obliga al receptor a pedirlo de nuevo.
 */
class InvoiceMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  array<string, string>  $files  nombre de archivo => contenido
     */
    public function __construct(
        public Invoice $invoice,
        public array $files = [],
    ) {}

    public function envelope(): Envelope
    {
        $org = ClinicIdentity::current();
        $folio = $this->invoice->uuid ?: ('#'.$this->invoice->id);

        // Salida configurable. Si el ajuste está vacío se cae al remitente del sistema:
        // un correo sin `from` no sale, y quedarse callado sería peor que enviarlo.
        $from = trim((string) Setting::get('billing_from_email', ''))
            ?: (string) config('mail.from.address');

        return new Envelope(
            from: new Address($from, $org->name ?: (string) config('mail.from.name')),
            subject: trim('Su factura '.$folio.($org->name ? ' — '.$org->name : '')),
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.invoice',
            with: [
                'org' => ClinicIdentity::current(),
                'invoice' => $this->invoice,
                'clientName' => $this->invoice->client?->legal_name ?: 'Estimado cliente',
            ],
        );
    }

    /** @return array<int, Attachment> */
    public function attachments(): array
    {
        $out = [];
        foreach ($this->files as $name => $contents) {
            $out[] = Attachment::fromData(fn () => $contents, $name)
                ->withMime(str_ends_with($name, '.xml') ? 'application/xml' : 'application/pdf');
        }

        return $out;
    }
}
