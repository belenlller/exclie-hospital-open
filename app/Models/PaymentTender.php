<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Una forma de pago de un cobro (paridad v1 Pagostipos). Varias por Payment.
 */
class PaymentTender extends Model
{
    protected $fillable = [
        'payment_id',
        'method',
        'amount',
        'card_last4',
        'card_bank',
        'reference',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
    ];

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }
}
