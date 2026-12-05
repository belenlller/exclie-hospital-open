<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Archivo subido al registro público ANTES del envío final, atado a un token del navegador.
 * Ver la migración para el porqué. Vive en el disco privado igual que los documentos.
 */
class CredentialRequestUpload extends Model
{
    /** Un borrador que nadie consumió en este plazo se borra con su archivo. */
    public const HORAS_DE_VIDA = 48;

    protected $fillable = [
        'token', 'kind', 'type', 'side', 'file_path', 'original_name', 'mime', 'size_bytes', 'ip_address',
    ];

    protected function casts(): array
    {
        return ['size_bytes' => 'integer'];
    }

    public function scopeDelToken(Builder $q, string $token): Builder
    {
        return $q->where('token', $token);
    }

    public function scopeVencidos(Builder $q): Builder
    {
        return $q->where('created_at', '<', now()->subHours(self::HORAS_DE_VIDA));
    }

    /** Lo que la pantalla necesita para pintar la fila. Nunca la ruta del archivo. */
    public function paraLaPantalla(): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type,
            'side' => $this->side,
            'original_name' => $this->original_name,
            'size_kb' => (int) round($this->size_bytes / 1024),
        ];
    }
}
