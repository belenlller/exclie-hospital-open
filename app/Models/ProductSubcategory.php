<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Subcategoría de producto (nivel 2: PARA QUÉ sirve). Cada unidad administra
 * las suyas; cuelga siempre de una categoría canónica.
 */
class ProductSubcategory extends Model
{
    protected $fillable = ['product_category_id', 'name', 'slug', 'sort', 'active'];

    protected $casts = ['active' => 'boolean'];

    public function category(): BelongsTo
    {
        return $this->belongsTo(ProductCategory::class, 'product_category_id');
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
