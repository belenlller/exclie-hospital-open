<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Factura DE PROVEEDOR, ligada a su orden de compra, con estatus de pago.
 *
 * Es lo que almacén «recibe y carga para programación de pagos» en el documento
 * de la clínica, y de aquí sale el reporte de facturas de compra por proveedor.
 * No se confunde con `Invoice` (CFDI que la clínica EMITE a sus pacientes):
 * aquella es ingreso, esta es pasivo.
 */
class SupplierInvoice extends Model
{
    public const STATUSES = ['pendiente', 'pagada'];

    protected $fillable = [
        'supplier_id', 'purchase_order_id', 'invoice_number', 'invoice_date', 'due_date',
        'amount', 'status', 'paid_at', 'paid_by', 'payment_reference', 'file_path', 'notes', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'invoice_date' => 'date',
            'due_date' => 'date',
            'paid_at' => 'datetime',
            'amount' => 'decimal:2',
        ];
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    public function payer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'paid_by');
    }

    public function scopePendientes(Builder $query): Builder
    {
        return $query->where('status', 'pendiente');
    }

    /** Pendiente y con fecha de pago ya pasada: el renglón que cuesta recargos. */
    public function estaVencida(): bool
    {
        return $this->status === 'pendiente'
            && $this->due_date !== null
            && $this->due_date->lt(now()->startOfDay());
    }
}
