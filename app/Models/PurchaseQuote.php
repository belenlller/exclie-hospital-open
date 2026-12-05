<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Cotización del proveedor para una orden de compra.
 *
 * Es el requisito para mandar la orden a autorizar: quien autoriza tiene que
 * ver un precio de un proveedor con nombre y fecha. Autorizar sin cotización es
 * firmar en blanco, y el documento de la clínica lo pide explícitamente
 * («almacén la envía a autorizar, con cotización previa»).
 */
class PurchaseQuote extends Model
{
    protected $fillable = [
        'purchase_order_id', 'supplier_id', 'folio', 'quote_date', 'valid_until',
        'amount', 'file_path', 'notes', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'quote_date' => 'date',
            'valid_until' => 'date',
            'amount' => 'decimal:2',
        ];
    }

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** ¿Sigue vigente hoy? Sin fecha de vigencia se asume que sí. */
    public function estaVigente(): bool
    {
        return $this->valid_until === null || $this->valid_until->gte(now()->startOfDay());
    }
}
