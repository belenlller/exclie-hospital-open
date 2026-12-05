<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Orden de compra a proveedor (Inventarios). Al recibirse genera entradas de stock.
 *
 * El circuito que pide el documento de la clínica:
 *
 *   borrador → por_autorizar → autorizada → enviada → recibida
 *
 * y `cancelada` desde cualquier punto antes de recibir. Antes eran tres estados
 * (borrador → enviada → recibida): almacén podía mandarle una orden al
 * proveedor sin cotización y sin que nadie la autorizara.
 *
 * Las transiciones NO son sugerencias: `puedePasarA()` es la regla y el
 * controlador la aplica. Un estado que se puede saltar no es un control.
 */
class PurchaseOrder extends Model
{
    public const STATUSES = ['borrador', 'por_autorizar', 'autorizada', 'enviada', 'recibida', 'cancelada'];

    /** Qué estados admite cada estado. Lo que no está aquí, no se puede. */
    public const TRANSITIONS = [
        'borrador' => ['por_autorizar', 'cancelada'],
        'por_autorizar' => ['autorizada', 'borrador', 'cancelada'], // devolver a borrador = rechazar
        'autorizada' => ['enviada', 'cancelada'],
        // Recibir sin enviar pasa de verdad (el proveedor trae la mercancía con
        // la orden por teléfono); lo que no pasa es recibir sin autorizar.
        'enviada' => ['recibida', 'cancelada'],
        'recibida' => [],
        'cancelada' => [],
    ];

    /** Etiquetas para pantalla: el guion bajo no se le enseña a nadie. */
    public const LABELS = [
        'borrador' => 'Borrador',
        'por_autorizar' => 'Por autorizar',
        'autorizada' => 'Autorizada',
        'enviada' => 'Enviada al proveedor',
        'recibida' => 'Recibida',
        'cancelada' => 'Cancelada',
    ];

    protected $fillable = [
        'folio', 'supplier_id', 'branch_id', 'status', 'auto_generated', 'order_date', 'expected_date',
        'total', 'notes', 'created_by', 'received_at', 'received_by',
        'authorized_by', 'authorized_at', 'sent_by', 'sent_at', 'sent_to', 'sent_from', 'send_error',
    ];

    protected function casts(): array
    {
        return [
            'order_date' => 'date',
            'expected_date' => 'date',
            'received_at' => 'datetime',
            'authorized_at' => 'datetime',
            'sent_at' => 'datetime',
            'auto_generated' => 'boolean',
            'total' => 'decimal:2',
        ];
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(PurchaseOrderItem::class);
    }

    public function quotes(): HasMany
    {
        return $this->hasMany(PurchaseQuote::class);
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(SupplierInvoice::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function authorizer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'authorized_by');
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by');
    }

    /** ¿La orden puede moverse a ese estado desde donde está? */
    public function puedePasarA(string $status): bool
    {
        return in_array($status, self::TRANSITIONS[$this->status] ?? [], true);
    }

    /** Una orden abierta es la que todavía puede terminar en mercancía. */
    public function estaAbierta(): bool
    {
        return ! in_array($this->status, ['recibida', 'cancelada'], true);
    }

    /** Correo de salida del almacén (configurable, nunca cableado). */
    public static function correoDeSalida(): string
    {
        $correo = trim((string) Setting::get('correo_almacen', ''));

        // Sin configurar cae al remitente del sistema: el sobre sale igual, pero
        // con una dirección que existe. Un correo vacío no se puede reclamar.
        return $correo !== '' ? $correo : (string) config('mail.from.address', 'no-reply@localhost');
    }
}
