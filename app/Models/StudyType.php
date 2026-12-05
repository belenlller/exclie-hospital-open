<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Laravel\Scout\Searchable;

class StudyType extends Model
{
    use HasFactory;
    use Searchable; // Buscador de estudios en agenda/worklist (Meili o database según SCOUT_DRIVER)

    protected $fillable = [
        'modality_id',
        'name',
        'sat_product_key', // override de clave ProdServ (CFDI); el default vive en `emisores`
        'is_interpretable',
        'is_qx', // a qué agenda va: true = quirófano (AgendaQX), false = consultorio (Consulta Externa)
        'points_percent', // % de la Tarjeta Cliente Frecuente (default 2; 0 = no da puntos)
        'active',
        'consent_template',
        'photo_views',
        'followup_plan',
        // Honorarios SUGERIDOS: punto de partida de la cotización (patrón de otro sistema de la familia).
        'suggested_doctor_fee',
        'suggested_anesthesia_fee',
        'suggested_commission',
        // F2 · IVA propio (NULL = configuración) y modo de cobro (paquete | desglosada).
        'iva_rate',
        'billing_mode',
        'billing_mode_manual',
    ];

    protected $casts = [
        'photo_views' => 'array',
        'followup_plan' => 'array',
        'is_interpretable' => 'boolean',
        'is_qx' => 'boolean',
        'points_percent' => 'float',
        'active' => 'boolean',
        'suggested_doctor_fee' => 'decimal:2',
        'suggested_anesthesia_fee' => 'decimal:2',
        'suggested_commission' => 'decimal:2',
        'iva_rate' => 'decimal:4',
        'billing_mode_manual' => 'boolean',
    ];

    /** F2 · Modos de cobro. Ver `cobraDesglosado()`. */
    public const BILLING_MODES = [
        'paquete' => 'Paquete (precio de lista)',
        'desglosada' => 'Cuenta desglosada',
    ];

    public function modality(): BelongsTo
    {
        return $this->belongsTo(Modality::class);
    }

    public function prices(): HasMany
    {
        return $this->hasMany(PriceList::class);
    }

    public function feeRules(): HasMany
    {
        return $this->hasMany(FeeRule::class);
    }

    public function studies(): BelongsToMany
    {
        return $this->belongsToMany(Study::class, 'study_study_type');
    }

    public function studyCosts(): HasMany
    {
        return $this->hasMany(StudyCost::class);
    }

    public function interpretations(): HasMany
    {
        return $this->hasMany(Interpretation::class);
    }

    public function paymentCategories(): HasMany
    {
        return $this->hasMany(PaymentCategory::class);
    }

    /**
     * BOM de insumos del servicio (paridad CR v1: material necesario + cantidad).
     */
    public function materials(): BelongsToMany
    {
        return $this->belongsToMany(Material::class, 'study_type_materials')
            ->withPivot('quantity')
            ->withTimestamps();
    }

    /** Plantilla de cargos hospitalarios del servicio (uso de sala, monitoreo…), con cantidad. */
    public function hospitalCharges(): BelongsToMany
    {
        return $this->belongsToMany(HospitalCharge::class, 'study_type_hospital_charges')
            ->withPivot('quantity')
            ->withTimestamps();
    }

    /**
     * Documento buscable. Solo columnas reales de texto (el engine `database`
     * hace LIKE sobre cada clave — mismo criterio que Patient).
     */
    public function toSearchableArray(): array
    {
        return [
            'name' => $this->name,
        ];
    }

    /** Solo estudios activos en el índice. */
    public function shouldBeSearchable(): bool
    {
        return (bool) $this->active;
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('active', true);
    }

    public function scopeInterpretable(Builder $query): Builder
    {
        return $query->where('is_interpretable', true);
    }

    /**
     * M1 · Servicios de QUIRÓFANO: los únicos que AgendaQX ofrece y acepta.
     * La separación de agendas se resuelve aquí, no en el <select> de la pantalla.
     */
    public function scopeQuirurgico(Builder $query): Builder
    {
        return $query->where('is_qx', true);
    }

    /** Servicios de CONSULTORIO: los únicos que la agenda estándar (Consulta Externa) acepta. */
    public function scopeConsultorio(Builder $query): Builder
    {
        return $query->where('is_qx', false);
    }

    /**
     * F2 · ¿Se cobra con CUENTA DESGLOSADA? Entonces el servicio en sí vale $0 (los honorarios
     * los cobra el médico, que es arrendatario) y la cuenta son los insumos, medicamentos y
     * cargos hospitalarios del procedimiento. En `paquete` todo sigue como siempre.
     */
    public function cobraDesglosado(): bool
    {
        return $this->billing_mode === 'desglosada';
    }

    /** A dónde va este servicio, en palabras (columna «Agenda» de Catálogos). */
    public function getAgendaLabelAttribute(): string
    {
        return $this->is_qx ? 'Quirófano' : 'Consultorio';
    }
}
