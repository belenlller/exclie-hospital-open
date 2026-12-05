<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * e.firma (FIEL) del médico en custodia. La .key nunca se guarda en claro: sobre cifrado + KMS + contraseña del SAT.
 * Nunca se borra; al subir otra queda "superseded".
 */
class SigningCertificate extends Model
{
    public const STATUS_ACTIVE = 'active';

    public const STATUS_SUPERSEDED = 'superseded';

    public const STATUS_REVOKED = 'revoked';

    /** Bloqueada porque el OCSP del SAT no respondió más allá de la gracia; vuelve a active si responde "good". */
    public const STATUS_BLOCKED = 'blocked';

    protected $fillable = [
        'user_id', 'provider', 'is_demo', 'serial_number', 'issuer_dn', 'subject_rfc', 'subject_curp', 'subject_name',
        'valid_from', 'valid_to', 'cer_der', 'cer_sha256', 'key_ciphertext', 'key_nonce', 'dek_wrapped', 'kek_ref',
        'revocation_status', 'revocation_checked_at', 'revocation_unknown_since', 'status', 'consent_version', 'consent_accepted_at', 'consent_ip',
    ];

    protected $hidden = ['cer_der', 'key_ciphertext', 'key_nonce', 'dek_wrapped'];

    protected $casts = [
        'is_demo' => 'boolean',
        'valid_from' => 'datetime',
        'valid_to' => 'datetime',
        'revocation_checked_at' => 'datetime',
        'revocation_unknown_since' => 'datetime',
        'consent_accepted_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isUsable(): bool
    {
        // El certificado de demostración deja de servir en cuanto la instalación ya no es demo (clinic_live).
        if ($this->is_demo && ! \App\Domain\Signing\Services\SigningDemo::active()) {
            return false;
        }

        return $this->status === self::STATUS_ACTIVE
            && $this->revocation_status !== 'revoked'
            && now()->between($this->valid_from, $this->valid_to);
    }

    public function certificatePem(): string
    {
        return "-----BEGIN CERTIFICATE-----\n".chunk_split(base64_encode($this->cer_der), 64, "\n")."-----END CERTIFICATE-----\n";
    }

    public static function activeFor(User $user): ?self
    {
        return self::where('user_id', $user->id)->where('status', self::STATUS_ACTIVE)->latest('id')->first();
    }
}
