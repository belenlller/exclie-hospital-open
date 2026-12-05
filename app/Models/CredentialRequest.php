<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Solicitud de credencialización: lo que un médico, anestesiólogo o enfermera captura desde el
 * botón «Registro» de la pantalla de entrada. Nace PENDIENTE; administración la aprueba y sólo
 * entonces existe en el catálogo. Ver la migración para el porqué.
 */
class CredentialRequest extends Model
{
    public const KINDS = [
        'medico' => 'Médico',
        'anestesiologo' => 'Médico de anestesia',
        'enfermeria' => 'Enfermería',
    ];

    public const STATUSES = [
        'pendiente' => 'Pendiente de validación',
        'aprobada' => 'Aprobada',
        'rechazada' => 'Rechazada',
    ];

    /** Cobertura mínima de la póliza de RC que pide la carta de credencialización (MXN). */
    public const COBERTURA_MINIMA_RC = 5_000_000;

    /**
     * 🔴 Mismos campos sensibles que `Doctor`: datos bancarios y fiscales de una persona real.
     * Ocultos por defecto; el controlador los hace visibles sólo a quien tiene la vista
     * `medicos.bancarios`.
     */
    public const CAMPOS_SENSIBLES = ['bank_name', 'bank_clabe', 'bank_account', 'bank_holder', 'rfc', 'curp'];

    protected $fillable = [
        'kind', 'status',
        'name', 'email', 'phone', 'curp', 'rfc', 'birth_date', 'address',
        'specialty', 'university',
        'cedula_federal', 'cedula_estatal', 'cedula_especialidad_federal', 'cedula_especialidad_estatal',
        'council', 'council_certified_on', 'council_expires_on', 'recertified_on', 'recert_expires_on',
        'insurance_company', 'insurance_policy', 'insurance_coverage', 'insurance_expires_on',
        'bank_name', 'bank_clabe', 'bank_account', 'bank_holder',
        'ip_address', 'user_agent', 'submitted_at',
        'reviewed_by', 'reviewed_at', 'review_notes',
        'doctor_id', 'nurse_id', 'anesthesiologist_id',
    ];

    protected $hidden = ['bank_name', 'bank_clabe', 'bank_account', 'bank_holder', 'rfc', 'curp', 'ip_address', 'user_agent'];

    protected function casts(): array
    {
        return [
            'birth_date' => 'date',
            'council_certified_on' => 'date',
            'council_expires_on' => 'date',
            'recertified_on' => 'date',
            'recert_expires_on' => 'date',
            'insurance_expires_on' => 'date',
            'insurance_coverage' => 'decimal:2',
            'submitted_at' => 'datetime',
            'reviewed_at' => 'datetime',
        ];
    }

    public function documents(): HasMany
    {
        return $this->hasMany(CredentialRequestDocument::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class);
    }

    public function nurse(): BelongsTo
    {
        return $this->belongsTo(Nurse::class);
    }

    public function anesthesiologist(): BelongsTo
    {
        return $this->belongsTo(Anesthesiologist::class);
    }

    public function kindLabel(): string
    {
        return self::KINDS[$this->kind] ?? $this->kind;
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    public function esMedico(): bool
    {
        return in_array($this->kind, ['medico', 'anestesiologo'], true);
    }

    /** La póliza cumple la cobertura mínima que pide la carta. Sin dato no se afirma nada. */
    public function polizaCubre(): ?bool
    {
        if ($this->insurance_coverage === null) {
            return null;
        }

        return (float) $this->insurance_coverage >= self::COBERTURA_MINIMA_RC;
    }

    /** Lo que falta para poder aprobar. Vacío = se puede. */
    public function faltantesParaAprobar(): array
    {
        $faltan = [];

        $requeridos = $this->esMedico()
            ? ['titulo_medicina', 'cedula_federal_profesional', 'identificacion', 'fotografia']
            : ['titulo_enfermeria', 'cedula_federal_profesional', 'identificacion', 'fotografia'];

        $tipos = $this->documents->pluck('type')->unique();
        foreach ($requeridos as $t) {
            if (! $tipos->contains($t)) {
                $faltan[] = CredentialRequestDocument::TYPES[$t] ?? $t;
            }
        }

        if ($this->esMedico() && blank($this->cedula_federal)) {
            $faltan[] = 'Número de cédula federal';
        }

        return $faltan;
    }
}
