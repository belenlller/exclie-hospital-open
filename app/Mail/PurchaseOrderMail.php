<?php

namespace App\Mail;

use App\Models\PurchaseOrder;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Orden de compra AUTORIZADA que sale al proveedor.
 *
 * El remitente NO va cableado: sale de `Setting('correo_almacen')`
 * (almacen@hospital-demo.test en la clínica) resuelto por
 * `PurchaseOrder::correoDeSalida()`. Quemar la dirección del cliente aquí es
 * exactamente el hallazgo de auditoría que ya se pagó en otro clon: mismo código, dos
 * identidades — la clínica con la suya, el demo con la de Exclie.
 *
 * Solo lleva lo que el proveedor necesita para surtir: folio, unidad, renglones
 * y fecha esperada. Nada de pacientes: una orden de compra no es un expediente.
 */
class PurchaseOrderMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public PurchaseOrder $order) {}

    public function envelope(): Envelope
    {
        $org = \App\Support\ClinicIdentity::current();
        $desde = PurchaseOrder::correoDeSalida();

        return new Envelope(
            from: new Address($desde, $org->name !== '' ? $org->name . ' · Almacén' : 'Almacén'),
            replyTo: [new Address($desde)],
            subject: trim('Orden de compra ' . $this->order->folio . ($org->name !== '' ? ' — ' . $org->name : '')),
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.purchase-order',
            with: [
                'order' => $this->order,
                'items' => $this->order->items()->with('material:id,name,measure_unit')->get(),
            ],
        );
    }
}
