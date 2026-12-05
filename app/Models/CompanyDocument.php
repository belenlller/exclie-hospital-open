<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Documento de la empresa: constancia de situación fiscal, carátula bancaria, licencia,
 * permiso. Se sube en Configuración y se descarga desde ahí; el archivo vive en el disco
 * privado de subidas, nunca en `public` (la CSF trae el RFC y el domicilio fiscal).
 */
class CompanyDocument extends Model
{
    /** Tipos que la pantalla ofrece. `otro` es la salida para lo que no encaja. */
    public const TYPES = [
        'csf' => 'Constancia de situación fiscal',
        'bancario' => 'Cuenta bancaria',
        'licencia' => 'Licencia',
        'permiso' => 'Permiso',
        'otro' => 'Otro',
    ];

    protected $fillable = [
        'type',
        'name',
        'file_path',
        'original_name',
        'mime',
        'size_bytes',
        'issued_on',
        'expires_on',
        'notes',
        'uploaded_by',
    ];

    protected function casts(): array
    {
        return [
            'issued_on' => 'date',
            'expires_on' => 'date',
            'size_bytes' => 'integer',
        ];
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function typeLabel(): string
    {
        return self::TYPES[$this->type] ?? self::TYPES['otro'];
    }
}
