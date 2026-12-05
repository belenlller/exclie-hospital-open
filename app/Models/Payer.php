<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Payer extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'active',
        'category',
        // CONVENIOS (§3 de la spec): con quién y de qué tipo.
        'entity_type',
        'agreement_type',
        'contact_name',
        'phone',
        'email',
        'agreement_start',
        'agreement_end',
        'notes',
    ];

    /** Particular / convenio / aseguradora — Hoja Médica Quirúrgica A. */
    public const CATEGORIES = [
        'particular' => 'Particular',
        'convenio' => 'Convenio',
        'aseguradora' => 'Aseguradora',
    ];

    /**
     * CON QUIÉN se tiene el convenio. El documento de la clínica lo enumera así:
     * «con qué empresas, hospitales y laboratorios tenemos convenios».
     *
     * Es un eje DISTINTO de `category`: aquélla clasifica al PACIENTE (particular /
     * convenio / aseguradora) para la hoja quirúrgica; ésta clasifica a la
     * CONTRAPARTE. Una aseguradora es las dos cosas a la vez, y por eso no caben en
     * la misma columna.
     */
    public const ENTITY_TYPES = [
        'empresa' => 'Empresa',
        'hospital' => 'Hospital',
        'laboratorio' => 'Laboratorio',
        'aseguradora' => 'Aseguradora',
        'dependencia' => 'Dependencia / gobierno',
        'otro' => 'Otro',
    ];

    /** DE QUÉ TIPO es el convenio: qué se pactó, no con quién. */
    public const AGREEMENT_TYPES = [
        'tarifa' => 'Tarifa preferente (lista de precios)',
        'credito' => 'Crédito / facturación por periodo',
        'referencia' => 'Referencia de pacientes',
        'subrogacion' => 'Prestación de servicios (subrogación)',
        'intercambio' => 'Intercambio de servicios',
        'otro' => 'Otro',
    ];

    protected $casts = [
        'active' => 'boolean',
        'agreement_start' => 'date',
        'agreement_end' => 'date',
    ];

    public function entityTypeLabel(): string
    {
        return self::ENTITY_TYPES[$this->entity_type] ?? self::ENTITY_TYPES['otro'];
    }

    /** Sin tipo capturado no se inventa uno: se dice que falta. */
    public function agreementTypeLabel(): ?string
    {
        return self::AGREEMENT_TYPES[$this->agreement_type] ?? null;
    }

    /**
     * ¿El convenio sigue vigente HOY? Sin fecha de fin se asume que sí (muchos
     * convenios son indefinidos); con fecha pasada, no. La comparación se hace en el
     * SERVIDOR y con la zona horaria de la clínica: dejarla al navegador significa
     * que a las 6 de la tarde en Chihuahua el convenio ya venció «en UTC».
     */
    public function estaVigente(): bool
    {
        return $this->agreement_end === null || $this->agreement_end->gte(now()->startOfDay());
    }

    public function prices(): HasMany
    {
        return $this->hasMany(PriceList::class);
    }

    public function feeRules(): HasMany
    {
        return $this->hasMany(FeeRule::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('active', true);
    }
}
