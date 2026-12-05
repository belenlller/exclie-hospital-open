<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * Enlace opaco al portal de resultados (QR del PDF, correo, WhatsApp, enlace pedido por el paciente).
 *
 * DISEÑO (revisado en M6, revisión de seguridad 2026-11-23): el enlace es REUTILIZABLE dentro de su
 * vigencia. El mismo token viaja en el QR impreso, en el correo que cita su fecha de caducidad y en
 * `issueFor()`, que reutiliza el vigente; la paciente puede volver a abrirlo mientras dure. Lo que
 * NO se reinicia es el segundo factor: los intentos fallidos de la fecha de nacimiento se cuentan
 * en el propio enlace (`failed_attempts`), no en la sesión, y al llegar al tope el enlace deja de
 * servir (`used_at` = momento en que se agotó) y hay que pedir otro.
 */
class ResultToken extends Model
{
    // El token y su vigencia nunca cambian; solo se anotan el contador de intentos y el agotamiento.
    public const UPDATED_AT = null;

    /** Intentos fallidos del segundo factor que aguanta un enlace antes de agotarse. */
    public const MAX_2FA_ATTEMPTS = 5;

    protected $fillable = [
        'study_id',
        'token',
        'expires_at',
        'used_at',
    ];

    protected $casts = [
        'expires_at' => 'datetime',
        'used_at' => 'datetime',
        'failed_attempts' => 'integer',
    ];

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function isValid(): bool
    {
        return is_null($this->used_at)
            && (int) $this->failed_attempts < self::MAX_2FA_ATTEMPTS
            && $this->expires_at->isFuture();
    }

    /**
     * Anota un intento fallido del segundo factor (atómico en la base, para que dos pestañas no
     * se repartan el cupo) y devuelve cuántos lleva. Al llegar al tope el enlace se agota.
     */
    public function registrarIntentoFallido(): int
    {
        static::whereKey($this->getKey())->increment('failed_attempts');
        $this->refresh();

        if ($this->failed_attempts >= self::MAX_2FA_ATTEMPTS && $this->used_at === null) {
            $this->forceFill(['used_at' => now()])->save();
        }

        return (int) $this->failed_attempts;
    }

    /** Vigencia por defecto (horas) de los enlaces emitidos por el staff: QR del PDF, correo y WhatsApp. */
    public const DEFAULT_TTL_HOURS = 72;

    /** Vigencia (horas) del magic-link que el paciente solicita por correo desde el portal (7 días). */
    public const SELF_SERVICE_TTL_HOURS = 168;

    /**
     * Reutiliza el token vigente del estudio o emite uno nuevo (Str::random(40)).
     * Mecanismo único de acceso tokenizado a resultados: lo usan el QR del PDF,
     * el correo al paciente, el botón de WhatsApp y el magic-link de autoservicio (C-1).
     *
     * $ttlHours aplica solo al token NUEVO: el flujo del staff conserva 72 h y el
     * magic-link solicitado por el paciente usa 7 días, sin tocar la vigencia de los
     * QR ya impresos. Si existe un token vigente se reutiliza con su expiración
     * original (los tokens nunca se editan en sitio: UPDATED_AT = null); por eso los
     * correos citan siempre `expires_at` real y no un plazo fijo.
     */
    public static function issueFor(Study $study, int $ttlHours = self::DEFAULT_TTL_HOURS): self
    {
        $token = $study->resultTokens()
            ->whereNull('used_at')
            ->where('failed_attempts', '<', self::MAX_2FA_ATTEMPTS)
            ->where('expires_at', '>', now())
            ->first();

        if (! $token) {
            $token = self::create([
                'study_id' => $study->id,
                'token' => Str::random(40),
                'expires_at' => now()->addHours($ttlHours),
            ]);
        }

        return $token;
    }
}
