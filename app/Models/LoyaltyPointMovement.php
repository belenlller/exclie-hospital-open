<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * M6 · Un movimiento del estado de cuenta de puntos (paridad `Creditosmovimientos`
 * del RIS legacy).
 *
 * `points` va CON SIGNO: positivo cuando se gana, negativo cuando se canjea. Así el
 * saldo es un SUM() y el saldo corriente del estado de cuenta es una suma acumulada,
 * sin ramas por tipo. `type` es descriptivo (lo que lee el humano); la aritmética la
 * manda el signo.
 */
class LoyaltyPointMovement extends Model
{
    use HasFactory;

    public const TYPE_EARN = 'gana';

    public const TYPE_REDEEM = 'canje';

    /** P2 · Ajuste manual del módulo de administración (crea o destruye pasivo). */
    public const TYPE_ADJUST = 'ajuste';

    /** P2 · CONTRAPARTIDA de otro movimiento (deshacer = insertar el inverso). */
    public const TYPE_REVERSAL = 'reverso';

    /** P2 · Caducidad por inactividad (por lote, y solo con el interruptor encendido). */
    public const TYPE_EXPIRY = 'caduca';

    protected $fillable = [
        'loyalty_card_id',
        'type',
        'points',
        'occurred_on',
        'payment_id',
        'user_id',
        'reason_id',
        'authorized_by',
        'reverses_movement_id',
        'batch',
        'concept',
        'origin',
        'reference',
    ];

    protected $casts = [
        'points' => 'decimal:2',
        'occurred_on' => 'date',
    ];

    public function card(): BelongsTo
    {
        return $this->belongsTo(LoyaltyCard::class, 'loyalty_card_id');
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** P2 · Motivo tipificado del ajuste (con su signo). */
    public function reason(): BelongsTo
    {
        return $this->belongsTo(LoyaltyReason::class, 'reason_id');
    }

    /** P2 · El movimiento que ESTE anula, si es una contrapartida. */
    public function reverses(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reverses_movement_id');
    }
}
