<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Documento adjunto a una solicitud de credencialización. Vive en el disco PRIVADO de subidas
 * (GCS en Cloud Run): una cédula profesional servible por URL es el dato de una persona real
 * quedando abierto en internet.
 */
class CredentialRequestDocument extends Model
{
    /**
     * La lista de la carta de credencialización, tal cual la pide la clínica. El orden es el de
     * la carta, para que el formulario y la revisión se lean igual que el papel.
     */
    public const TYPES = [
        // Académica y profesional
        'titulo_medicina' => 'Título de Medicina General',
        'titulo_enfermeria' => 'Título de Enfermería',
        'cedula_estatal_profesional' => 'Cédula Estatal Profesional',
        'cedula_federal_profesional' => 'Cédula Federal Profesional',
        'titulo_especialidad' => 'Título de Especialidad',
        'cedula_estatal_especialidad' => 'Cédula Estatal de Especialidad',
        'cedula_federal_especialidad' => 'Cédula Federal de Especialidad',
        'diploma_especialidad' => 'Diploma o Certificado de Especialidad',
        'certificado_consejo' => 'Certificado vigente del Consejo Mexicano de la Especialidad',
        'recertificacion_consejo' => 'Re-certificación vigente del Consejo Mexicano de la Especialidad',
        // Personal y administrativa
        'fotografia' => 'Fotografía reciente',
        'identificacion' => 'Identificación oficial (INE o pasaporte)',
        'curp' => 'CURP',
        'rfc' => 'RFC / Constancia de situación fiscal',
        'comprobante_domicilio' => 'Comprobante de domicilio',
        'curriculum' => 'Currículum Vitae actualizado',
        'poliza_rc' => 'Póliza de responsabilidad civil vigente',
        'caratula_bancaria' => 'Carátula bancaria (cuenta, CLABE, banco)',
    ];

    /** Los que la carta pide «ambos lados». */
    public const AMBOS_LADOS = [
        'titulo_medicina', 'titulo_enfermeria',
        'cedula_estatal_profesional', 'cedula_federal_profesional',
        'titulo_especialidad', 'cedula_estatal_especialidad', 'cedula_federal_especialidad',
        'identificacion',
    ];

    /** Los que sólo aplican a médicos (no a enfermería). */
    public const SOLO_MEDICOS = [
        'titulo_medicina', 'titulo_especialidad', 'cedula_estatal_especialidad',
        'cedula_federal_especialidad', 'diploma_especialidad', 'certificado_consejo',
        'recertificacion_consejo',
    ];

    /** Los que sólo aplican a enfermería. */
    public const SOLO_ENFERMERIA = ['titulo_enfermeria'];

    /** Contienen los mismos datos que los campos sensibles: no se listan ni se descargan sin `medicos.bancarios`. */
    // B2 (revisión 2026-11-25): el documento de la CURP es tan sensible como el campo CURP de la
    // solicitud (`CredentialRequest::CAMPOS_SENSIBLES`); antes lo descargaba quien no ve bancarios.
    public const TIPOS_SENSIBLES = ['caratula_bancaria', 'rfc', 'curp'];

    /**
     * Cómo se traduce cada tipo al catálogo de `doctor_documents` cuando la solicitud se aprueba.
     * Lo que no tiene equivalente entra como `otro` conservando su nombre.
     */
    public const A_DOCTOR_DOCUMENT = [
        'titulo_medicina' => 'titulo',
        'cedula_federal_profesional' => 'cedula',
        'cedula_federal_especialidad' => 'especialidad',
        'certificado_consejo' => 'certificacion',
        'identificacion' => 'identificacion',
        'curriculum' => 'curriculum',
        'poliza_rc' => 'poliza',
        'rfc' => 'csf',
        'caratula_bancaria' => 'bancario',
    ];

    protected $fillable = [
        'credential_request_id', 'type', 'side', 'file_path', 'original_name', 'mime', 'size_bytes',
    ];

    protected function casts(): array
    {
        return ['size_bytes' => 'integer'];
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(CredentialRequest::class, 'credential_request_id');
    }

    /** Tipos que ofrece el formulario según el puesto. */
    public static function tiposPara(string $kind): array
    {
        $excluir = $kind === 'enfermeria' ? self::SOLO_MEDICOS : self::SOLO_ENFERMERIA;

        return array_diff_key(self::TYPES, array_flip($excluir));
    }

    public function typeLabel(): string
    {
        return self::TYPES[$this->type] ?? $this->type;
    }

    public function esSensible(): bool
    {
        return in_array($this->type, self::TIPOS_SENSIBLES, true);
    }
}
