<?php

namespace App\Models;

use App\Enums\CofeprisFraction;
use App\Enums\ReuseType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Material extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        // Clasificación de dos niveles (Catálogos → Categorías de producto).
        'product_category_id',
        'product_subcategory_id',
        'provider',
        'supplier_id',
        'measure_unit',
        'presentation',
        // Identificación: lo que lee la pistola y lo que pide la autoridad.
        'barcode',
        'sanitary_reg',
        'manufacturer_ref',
        'is_sterile',
        // Cómo se consume: desechable / reutilizable con vida finita / reutilizable.
        // Decide si lleva piezas individuales y cuánto le toca a cada procedimiento.
        'reuse_type',
        'max_uses',
        // Solo medicamentos (la categoría con is_medication enciende estos campos):
        'generic_name',
        'brand_name',
        'pharmaceutical_form',
        'concentration',
        'administration_route',
        'cofepris_fraction',
        'is_high_risk',
        'expiry_date',
        'cost',
        // Precio de venta: factor propio (excepción) y precio fijado a mano.
        'price_factor',
        'sale_price',
        'min_quantity',
        'active',
        // F2 · IVA propio del producto (NULL = el de su tipo: medicamento / insumo).
        'iva_rate',
    ];

    protected $casts = [
        'reuse_type' => ReuseType::class,
        'max_uses' => 'integer',
        'cost' => 'decimal:2',
        'price_factor' => 'decimal:3',
        'sale_price' => 'decimal:2',
        'min_quantity' => 'decimal:2',
        'active' => 'boolean',
        'is_sterile' => 'boolean',
        'is_high_risk' => 'boolean',
        'cofepris_fraction' => 'integer',
        'expiry_date' => 'date',
        'iva_rate' => 'decimal:4',
    ];

    public function stocks(): HasMany
    {
        return $this->hasMany(MaterialStock::class);
    }

    public function entries(): HasMany
    {
        return $this->hasMany(MaterialEntry::class);
    }

    public function lots(): HasMany
    {
        return $this->hasMany(MaterialLot::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ProductCategory::class, 'product_category_id');
    }

    public function subcategory(): BelongsTo
    {
        return $this->belongsTo(ProductSubcategory::class, 'product_subcategory_id');
    }

    /** Piezas físicas (solo instrumental reutilizable). */
    public function pieces(): HasMany
    {
        return $this->hasMany(MaterialPiece::class);
    }

    /** El tipo de uso, con `desechable` si la fila es anterior a la columna. */
    public function reuseType(): ReuseType
    {
        return $this->reuse_type instanceof ReuseType
            ? $this->reuse_type
            : (ReuseType::tryFrom((string) $this->reuse_type) ?? ReuseType::DESECHABLE);
    }

    /** ¿Se rastrea pieza por pieza? Solo el instrumental reutilizable. */
    public function llevaPiezas(): bool
    {
        return $this->reuseType()->llevaPiezas();
    }

    /**
     * Lo que le toca a UN procedimiento del costo de este producto.
     *
     * Es lo que hace honesto el costeo: un kit de $2,880 que aguanta 20 usos aporta
     * $144, no $2,880; y un instrumento reutilizable aporta cero, porque es activo
     * fijo y no es insumo del procedimiento.
     */
    public function costoPorUso(): float
    {
        return $this->reuseType()->costoPorUso((float) ($this->cost ?? 0), $this->max_uses);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('active', true);
    }

    /** ¿Es un medicamento? Lo decide la CATEGORÍA, no el nombre del producto. */
    public function isMedication(): bool
    {
        return (bool) $this->category?->is_medication;
    }

    /** La fracción del art. 226 como enum, o null si no está clasificado. */
    public function fraction(): ?CofeprisFraction
    {
        return $this->cofepris_fraction === null
            ? null
            : CofeprisFraction::tryFrom((int) $this->cofepris_fraction);
    }

    /**
     * ¿Exige LIBRO DE CONTROL? Fracciones I–III (estupefacientes y
     * psicotrópicos). Es la pregunta que hace una revisión COFEPRIS y por eso se
     * responde desde el producto, no desde la receta.
     */
    public function requiresControlBook(): bool
    {
        return (bool) $this->fraction()?->requiresControlBook();
    }

    // ── Precio de venta: costo × factor, con escape manual ───────────────
    //
    // El «factor X» del documento de la clínica. Se resuelve en TRES escalones,
    // del más específico al más general, y el primero que exista gana:
    //   1. el del producto  — la excepción (un implante con convenio propio),
    //   2. el de su categoría — el nivel normal, que es como se negocia,
    //   3. el de configuración — el piso, para que nunca falte precio.
    // Los tres se editan desde la pantalla; ninguno vive en el código.

    /** Factor por defecto de la instalación (configuración, no constante). */
    public static function defaultPriceFactor(): float
    {
        $factor = (float) Setting::get('precio_venta_factor', 1.4);

        // Un factor de 0 o negativo regalaría el producto: se ignora y vuelve
        // al 1.4 de referencia. Un dato mal capturado no debe poder vaciar la caja.
        return $factor > 0 ? $factor : 1.4;
    }

    /** El factor que aplica a ESTE producto, con su origen resuelto. */
    public function priceFactor(): float
    {
        if ($this->price_factor !== null && (float) $this->price_factor > 0) {
            return (float) $this->price_factor;
        }

        $categoria = $this->relationLoaded('category') ? $this->category : $this->category()->first();
        if ($categoria?->price_factor !== null && (float) $categoria->price_factor > 0) {
            return (float) $categoria->price_factor;
        }

        return static::defaultPriceFactor();
    }

    /** De dónde salió el factor: producto / categoría / configuración. */
    public function priceFactorSource(): string
    {
        if ($this->price_factor !== null && (float) $this->price_factor > 0) {
            return 'producto';
        }

        $categoria = $this->relationLoaded('category') ? $this->category : $this->category()->first();

        return ($categoria?->price_factor !== null && (float) $categoria->price_factor > 0)
            ? 'categoria'
            : 'configuracion';
    }

    /** Precio que propone el sistema al capturar el costo: costo × factor. */
    public function suggestedSalePrice(): float
    {
        return round((float) $this->cost * $this->priceFactor(), 2);
    }

    /** ¿El precio lo fijó una persona (y por eso el cálculo no lo pisa)? */
    public function salePriceIsManual(): bool
    {
        return $this->sale_price !== null;
    }

    /** El precio de venta vigente: el manual si lo hay, el calculado si no. */
    public function salePrice(): float
    {
        return $this->salePriceIsManual()
            ? (float) $this->sale_price
            : $this->suggestedSalePrice();
    }

    /**
     * F2 · Precio AL PACIENTE por UN uso, sin IVA: el precio de venta repartido igual que el
     * costo (`ReuseType::costoPorUso`). Un desechable se cobra completo, un kit de 10 usos un
     * décimo y un instrumento reutilizable NADA (es activo fijo: se cobra como cargo
     * hospitalario «instrumental», no pieza por pieza).
     */
    public function patientPricePerUse(): float
    {
        return $this->reuseType()->costoPorUso($this->salePrice(), $this->max_uses);
    }

    /** ¿Ya caducó lo que hay de este producto (fase 1: fecha por producto)? */
    public function isExpired(): bool
    {
        return (bool) $this->expiry_date?->isPast();
    }

    /** ¿Caduca dentro de los próximos $dias (o ya caducó)? */
    public function expiresWithin(int $dias): bool
    {
        return $this->expiry_date !== null
            && $this->expiry_date->lte(now()->startOfDay()->addDays($dias));
    }
}
