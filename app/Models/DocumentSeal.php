<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Sello criptográfico de un documento clínico finalizado. Cadena tamper-evident:
 * seal_hash = sha256(content_hash + prev_hash + meta); alterar el documento o
 * cualquier eslabón rompe la verificación.
 */
class DocumentSeal extends Model
{
    protected $fillable = [
        'sealable_type', 'sealable_id', 'algorithm', 'content_hash',
        'prev_hash', 'seal_hash', 'signed_by', 'sealed_at',
    ];

    protected function casts(): array
    {
        return ['sealed_at' => 'datetime'];
    }

    /**
     * Append-only: un sello es inmutable e imborrable. Borrarlo o editarlo
     * rompería la cadena tamper-evident (prev_hash) sin dejar rastro, anulando
     * su valor probatorio (NOM-024 integridad/no repudio, GIIS-A004).
     * Rehacer el esquema (migrate:fresh) usa DROP TABLE, no estos eventos.
     */
    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new \RuntimeException(
                'document_seals es append-only: un sello no se puede modificar (rompería la cadena de integridad NOM-024).'
            );
        });

        static::deleting(function (): void {
            throw new \RuntimeException(
                'document_seals es append-only: un sello no se puede borrar (rompería la cadena de integridad NOM-024).'
            );
        });
    }

    public function sealable(): MorphTo
    {
        return $this->morphTo();
    }

    public function signer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'signed_by');
    }
}
