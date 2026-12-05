<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Payment extends Model
{
    use HasFactory;

    protected $fillable = [
        'branch_id',
        'collected_by',
        'payment_method',
        'card_last4',
        'card_bank',
        'reference',
        'subtotal',
        'tax',
        'discount_amount',
        'discount_type',
        'discount_reason_id',
        'total',
        'amount_tendered', // importe recibido (efectivo); NULL si no aplica
        'change_given',     // cambio entregado = max(0, tendered - total)
        'receipt_folio', // folio consecutivo global de la nota de venta (ReceiptFolioService)
        'billing_folio',
        'notes',
        'tax_breakdown', // F2 · base e IVA por tasa tal como se cobró (NULL = cobro al 16 % parejo)
    ];

    protected $casts = [
        'subtotal' => 'decimal:2',
        'tax' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'total' => 'decimal:2',
        'amount_tendered' => 'decimal:2',
        'change_given' => 'decimal:2',
        'tax_breakdown' => 'array',
    ];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function collectedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'collected_by');
    }

    public function studies(): BelongsToMany
    {
        return $this->belongsToMany(Study::class, 'payment_study');
    }

    public function categories(): HasMany
    {
        return $this->hasMany(PaymentCategory::class);
    }

    public function tenders(): HasMany
    {
        return $this->hasMany(PaymentTender::class);
    }

    public function incomeEntry(): HasOne
    {
        return $this->hasOne(IncomeEntry::class);
    }

    public function discountReason(): BelongsTo
    {
        return $this->belongsTo(DiscountReason::class);
    }

    public function invoices(): BelongsToMany
    {
        return $this->belongsToMany(Invoice::class, 'invoice_payment')->withTimestamps();
    }
}
