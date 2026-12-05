<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * M6 · Tarjeta Cliente Frecuente: UNA por paciente, ligada por EXPEDIENTE.
 *
 * NO guarda saldo. El saldo es la suma de sus movimientos — un contador cacheado
 * es exactamente lo que hace que un programa de puntos se desincronice y deje de
 * ser auditable.
 */
class LoyaltyCard extends Model
{
    use HasFactory;

    protected $fillable = [
        'patient_id',
        'active',
        'issued_on',
        'origin',
        // P2 · Impresión del plástico: `print_count` es CONTADOR, no booleano.
        'printed_at',
        'print_count',
        // P2 · Baja LÓGICA: fecha, motivo y responsable. Reactivar limpia los tres.
        'deactivated_at',
        'deactivation_reason',
        'deactivated_by',
    ];

    protected $casts = [
        'active' => 'boolean',
        'issued_on' => 'date',
        'printed_at' => 'datetime',
        'print_count' => 'integer',
        'deactivated_at' => 'datetime',
    ];

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function movements(): HasMany
    {
        return $this->hasMany(LoyaltyPointMovement::class);
    }

    /** P2 · Bitácora de impresiones y reposiciones del plástico. */
    public function prints(): HasMany
    {
        return $this->hasMany(LoyaltyCardPrint::class, 'loyalty_card_id');
    }

    /** P2 · Quién dio de baja la tarjeta: la baja tiene responsable, no solo fecha. */
    public function deactivatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'deactivated_by');
    }

    /**
     * Saldo de puntos: la suma de TODOS los movimientos, con signo y SIN filtrar
     * por tipo. Nunca se cachea ni se deriva por ramas «gana − canje».
     */
    public function balance(): float
    {
        return round((float) $this->movements()->sum('points'), 2);
    }
}
