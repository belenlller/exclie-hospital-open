<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * P2 · Motivo tipificado de un ajuste manual de puntos.
 *
 * El `sign` no es decorativo: es un CANDADO. Un motivo de bonificación no puede
 * usarse para cargar puntos, ni uno de «cargo por error del sistema» para regalarlos.
 * Así el catálogo de motivos explica el pasivo por sí solo cuando alguien lo audite.
 */
class LoyaltyReason extends Model
{
    /** Solo abona (+). */
    public const SIGN_ABONA = 1;

    /** Solo carga (−). */
    public const SIGN_CARGA = -1;

    /** Ambos sentidos. */
    public const SIGN_AMBOS = 0;

    protected $fillable = ['name', 'sign', 'active', 'sort'];

    protected $casts = [
        'sign' => 'integer',
        'active' => 'boolean',
        'sort' => 'integer',
    ];
}
