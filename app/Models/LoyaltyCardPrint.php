<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * P2 · Bitácora de impresiones y reposiciones del plástico.
 *
 * La reposición NO toca la tarjeta ni su saldo: el monedero es el mismo, lo que se
 * repuso es el pedazo de plástico. Por eso la constancia vive aquí y no como una
 * bandera en `loyalty_cards`.
 */
class LoyaltyCardPrint extends Model
{
    public const KIND_PRINT = 'impresion';

    public const KIND_REPLACEMENT = 'reposicion';

    protected $fillable = [
        'loyalty_card_id',
        'patient_id',
        'printed_at',
        'user_id',
        'kind',
        'reason',
        'batch',
    ];

    protected $casts = ['printed_at' => 'datetime'];

    public function card(): BelongsTo
    {
        return $this->belongsTo(LoyaltyCard::class, 'loyalty_card_id');
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
