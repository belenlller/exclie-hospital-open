<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Categoría de producto (nivel 1: QUÉ es).
 *
 * `is_medication` es la bandera que enciende los campos clínicos del material
 * (genérico, concentración, fracción COFEPRIS, caducidad). Las categorías
 * canónicas se siembran idénticas en toda la familia de sistemas para poder
 * comparar consumos entre unidades; nunca se borran (FK restrict) — se
 * desactivan, porque el consumo histórico las referencia.
 */
class ProductCategory extends Model
{
    protected $fillable = ['name', 'slug', 'is_medication', 'price_factor', 'sort', 'active'];

    protected $casts = [
        'is_medication' => 'boolean',
        // Factor de precio de venta de la FAMILIA (el «factor X» del documento).
        // Es el nivel al que la clínica negocia de verdad; el producto solo lo
        // sobrescribe cuando hay excepción. NULL = usa el de configuración.
        'price_factor' => 'decimal:3',
        'active' => 'boolean',
    ];

    public function subcategories(): HasMany
    {
        return $this->hasMany(ProductSubcategory::class)->orderBy('sort')->orderBy('name');
    }

    public function materials(): HasMany
    {
        return $this->hasMany(Material::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('active', true);
    }
}
