<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Documento escaneado del médico credencializado: título, cédula, certificación del consejo,
 * póliza de responsabilidad civil, identificación. El archivo vive en el disco PRIVADO de
 * subidas — nunca en `public`, porque una cédula profesional servible por URL es el dato de
 * una persona real quedando abierto en internet.
 */
class DoctorDocument extends Model
{
    /** Tipos que ofrece la pestaña. `otro` es la salida para lo que no encaja. */
    public const TYPES = [
        'cedula' => 'Cédula profesional',
        'titulo' => 'Título',
        'especialidad' => 'Cédula de especialidad',
        'certificacion' => 'Certificación del consejo',
        'identificacion' => 'Identificación oficial',
        'curriculum' => 'Currículum',
        'poliza' => 'Póliza de responsabilidad civil',
        'csf' => 'Constancia de situación fiscal',
        'bancario' => 'Carátula bancaria',
        'otro' => 'Otro',
    ];

    /**
     * 🔴 Documentos que contienen los mismos datos que `Doctor::CAMPOS_SENSIBLES`: la carátula
     * bancaria trae la CLABE y la constancia fiscal el domicilio del médico. Un documento no
     * puede ser más público que el campo que contiene, así que ni se listan ni se descargan
     * sin la vista `medicos.bancarios`.
     */
    public const TIPOS_SENSIBLES = ['bancario', 'csf'];

    protected $fillable = [
        'doctor_id',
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

    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class);
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function typeLabel(): string
    {
        return self::TYPES[$this->type] ?? self::TYPES['otro'];
    }

    public function esSensible(): bool
    {
        return in_array($this->type, self::TIPOS_SENSIBLES, true);
    }
}
