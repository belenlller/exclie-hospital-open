<?php

namespace App\Models;

use App\Support\PublicUrl;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use LogicException;

/**
 * Documento clínico emitido y firmado con e.firma (receta, nota de egreso, solicitud de laboratorio…).
 * Inmutable: solo cambian cancelación y NOM-151. Si hay un error se cancela con motivo y se emite otro
 * (replaces_id), nunca se edita ni se borra. Se imprime SIEMPRE desde su snapshot, no desde datos vivos.
 */
class IssuedDocument extends Model
{
    public const STATUS_ISSUED = 'issued';

    public const STATUS_CANCELLED = 'cancelled';

    private const MUTABLE = [
        'status', 'cancelled_at', 'cancelled_by', 'cancellation_reason', 'cancellation_signature', 'cancellation_certificate_id', 'replaced_by_id',
        'nom151_status', 'nom151_provider', 'nom151_receipt', 'nom151_at', 'updated_at',
    ];

    protected $fillable = [
        'uuid', 'verification_token', 'emisor_id', 'issuer_user_id', 'patient_id', 'study_id', 'type', 'is_demo', 'source_type',
        'source_id', 'series', 'folio', 'folio_display', 'schema_version', 'snapshot', 'canonical_string', 'content_sha256',
        'signature', 'signature_alg', 'certificate_id', 'certificate_serial', 'issued_at', 'status', 'cancelled_at',
        'cancelled_by', 'cancellation_reason', 'cancellation_signature', 'cancellation_certificate_id', 'replaces_id', 'replaced_by_id', 'patient_visible',
        'nom151_status', 'nom151_provider', 'nom151_receipt', 'nom151_at',
    ];

    protected $hidden = ['canonical_string', 'nom151_receipt'];

    protected function casts(): array
    {
        return [
            'issued_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'nom151_at' => 'datetime',
            'patient_visible' => 'boolean',
            'is_demo' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $doc) {
            $illegal = array_diff(array_keys($doc->getDirty()), self::MUTABLE);
            if ($illegal) {
                throw new LogicException('Documento emitido inmutable; campos: '.implode(', ', $illegal));
            }
        });
        static::deleting(fn () => throw new LogicException('Un documento emitido no se borra; se cancela.'));
    }

    public function snapshotData(): array
    {
        return json_decode($this->snapshot, true) ?? [];
    }

    public function issuer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issuer_user_id');
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function certificate(): BelongsTo
    {
        return $this->belongsTo(SigningCertificate::class, 'certificate_id');
    }

    public function replacedBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'replaced_by_id');
    }

    public function source(): MorphTo
    {
        return $this->morphTo();
    }

    public function isCancelled(): bool
    {
        return $this->status === self::STATUS_CANCELLED;
    }

    /**
     * URL pública del QR: la de la instalación (white label) salvo que SIGNING_VERIFY_URL fije otra.
     * La raíz sale de APP_URL (`PublicUrl`), no del host de la petición: va impresa en el
     * documento firmado y no caduca.
     */
    public function verificationUrl(): string
    {
        $base = config('signing.verify_url') ?: PublicUrl::root().'/v';

        return rtrim($base, '/').'/'.$this->verification_token;
    }
}
