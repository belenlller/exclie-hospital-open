<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * P2 · Constancia de una corrida de caducidad de puntos.
 *
 * La SIMULACIÓN deja una fila en estado `previo` y NO escribe un solo movimiento de
 * puntos. Aplicar exige que esa fila exista y que el recálculo con los MISMOS
 * parámetros dé el mismo importe (±0.01): si el mundo cambió entre simular y aplicar,
 * se vuelve a simular en vez de aplicar a ciegas.
 */
class LoyaltyExpiryRun extends Model
{
    public const STATUS_PREVIEW = 'previo';

    public const STATUS_APPLIED = 'aplicada';

    public const STATUS_REVERTED = 'revertida';

    protected $fillable = [
        'cutoff',
        'months',
        'base',
        'patients_count',
        'points_total',
        'status',
        'batch',
        'user_id',
    ];

    protected $casts = [
        'cutoff' => 'date',
        'months' => 'integer',
        'patients_count' => 'integer',
        'points_total' => 'decimal:2',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
