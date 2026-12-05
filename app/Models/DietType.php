<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Catálogo de dietas hospitalarias (white label: datos, no código). */
class DietType extends Model
{
    protected $fillable = [
        'name', 'description', 'default_indications', 'is_npo', 'tags', 'sort_order', 'active',
    ];

    protected function casts(): array
    {
        return ['is_npo' => 'boolean', 'tags' => 'array', 'active' => 'boolean'];
    }

    public function orders(): HasMany
    {
        return $this->hasMany(DietOrder::class);
    }

    public function scopeActive(Builder $q): Builder
    {
        return $q->where('active', true);
    }
}
