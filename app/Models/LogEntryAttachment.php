<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Adjunto de una bitácora («y adjuntos si aplica», SPEC §3).
 *
 * El archivo vive en el disco PRIVADO de subidas y se descarga por el controlador, nunca por
 * URL pública: una bitácora de recuperación puede traer la hoja del turno con nombres de
 * pacientes, y `public/` no pregunta quién eres.
 */
class LogEntryAttachment extends Model
{
    protected $fillable = [
        'log_entry_id',
        'file_path',
        'original_name',
        'mime',
        'size_bytes',
        'uploaded_by',
    ];

    protected function casts(): array
    {
        return ['size_bytes' => 'integer'];
    }

    public function entry(): BelongsTo
    {
        return $this->belongsTo(LogEntry::class, 'log_entry_id');
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
