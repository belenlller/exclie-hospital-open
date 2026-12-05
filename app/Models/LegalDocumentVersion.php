<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Versión inmutable de un documento legal (LFPDPPP).
 *
 * Append-only: una versión publicada es lo que la paciente pudo haber recibido y firmado; si se
 * pudiera editar o borrar, el acuse dejaría de probar qué aceptó. Cambiar el texto = versión nueva
 * (ver LegalDocument::publishVersion()).
 */
class LegalDocumentVersion extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'legal_document_id', 'version', 'title', 'content', 'content_hash', 'created_by',
    ];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Una versión de documento legal es inmutable.'));
        static::deleting(fn () => throw new LogicException('Una versión de documento legal no se borra.'));
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(LegalDocument::class, 'legal_document_id');
    }

    /** Huella corta que se imprime al pie para cotejar el papel contra la versión guardada. */
    public function fingerprint(): string
    {
        return strtoupper(substr($this->content_hash, 0, 12));
    }
}
