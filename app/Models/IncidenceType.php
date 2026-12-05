<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Catálogo: vacaciones, incapacidad IMSS, permiso con/sin goce, festivo… */
class IncidenceType extends Model
{
    protected $fillable = ['nombre', 'pagada', 'activo'];

    protected function casts(): array
    {
        return ['pagada' => 'boolean', 'activo' => 'boolean'];
    }

    public function incidences(): HasMany
    {
        return $this->hasMany(Incidence::class, 'type_id');
    }
}
