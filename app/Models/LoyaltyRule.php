<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * P2 · Una regla del programa de puntos, EN LA BASE DE DATOS (clave → valor).
 *
 * El tope de un ajuste, el interruptor de la caducidad y su tope de pasivo son DATOS,
 * no constantes de PHP: que estuvieran quemados en el código fue la queja que originó
 * este programa. Cambiar una regla no debe exigir un despliegue.
 */
class LoyaltyRule extends Model
{
    /** Tope de puntos (valor absoluto) por operación de ajuste manual. */
    public const AJUSTE_TOPE = 'ajuste_tope_puntos';

    /** Interruptor de la caducidad. '1' = encendida. Nace en '0'. */
    public const CADUCIDAD_ACTIVA = 'caducidad_activa';

    /** Máximo % del pasivo que UNA corrida de caducidad puede llevarse. */
    public const CADUCIDAD_TOPE_PCT = 'caducidad_tope_pct';

    protected $fillable = ['key', 'value', 'description'];
}
