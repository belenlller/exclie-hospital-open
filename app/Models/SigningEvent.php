<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/** Bitácora append-only de la e.firma (subida, desbloqueo, firma, cancelación…). */
class SigningEvent extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['user_id', 'certificate_id', 'unlock_id', 'issued_document_id', 'event', 'ip', 'user_agent', 'meta'];

    protected $casts = ['meta' => 'array'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('signing_events es de solo inserción.'));
        static::deleting(fn () => throw new LogicException('signing_events es de solo inserción.'));
    }

    public static function record(string $event, ?User $user, array $attrs = [], array $meta = []): self
    {
        return self::create($attrs + [
            'event' => $event,
            'user_id' => $user?->id,
            'ip' => request()?->ip(),
            'user_agent' => mb_substr((string) request()?->userAgent(), 0, 255),
            'meta' => $meta ?: null,
        ]);
    }
}
