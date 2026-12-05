<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Emisión de un impreso membretado. El `code` es el folio opaco que viaja en el QR del
 * pie; `content_hash` es la huella SHA-256 del cuerpo tal como se emitió.
 */
class PrintedDocument extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'code', 'document_type', 'route_name', 'path', 'content_hash', 'issued_by', 'issued_at',
    ];

    protected function casts(): array
    {
        return ['issued_at' => 'datetime'];
    }

    /**
     * Append-only: una emisión ya entregada en papel no se reescribe ni se borra; si se pudiera,
     * el QR de esa hoja dejaría de probar nada.
     */
    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new \RuntimeException('printed_documents es append-only: una emisión no se puede modificar.');
        });

        static::deleting(function (): void {
            throw new \RuntimeException('printed_documents es append-only: una emisión no se puede borrar.');
        });
    }

    public function issuer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by');
    }

    /** Código para leer en papel: XXXX-XXXX-XXXX. */
    public function displayCode(): string
    {
        return implode('-', str_split($this->code, 4));
    }
}
