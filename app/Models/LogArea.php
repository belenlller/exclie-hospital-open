<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Área de bitácora (especificación de la clínica, §3: «una pestaña para cada una»).
 *
 * Es CATÁLOGO y no enum porque la clasificación definitiva todavía no existe: la spec pide
 * expresamente pedírsela a enfermería y biomédica. Un enum obligaría a tocar código el día
 * que la entreguen; una tabla se captura desde la pantalla.
 *
 * `provisional` distingue lo que el seeder supuso de lo que el cliente confirmó. Mientras
 * esté encendida, la pantalla la etiqueta como provisional: es la diferencia entre un dato
 * y una suposición que envejeció bien.
 */
class LogArea extends Model
{
    protected $fillable = ['name', 'description', 'sort', 'active', 'provisional', 'retired_at', 'kind'];

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'provisional' => 'boolean',
            'sort' => 'integer',
            'retired_at' => 'datetime',
        ];
    }

    public function entries(): HasMany
    {
        return $this->hasMany(LogEntry::class);
    }

    /**
     * Personal cuyo ÁMBITO incluye esta área (spec §2: «las demás enfermeras, las de su
     * ámbito»). Quien tiene `scope.bitacoras_todas` no necesita estar aquí.
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'log_area_user')->withTimestamps();
    }

    /** Solo las que se ofrecen para capturas nuevas (lo retirado sigue vivo en el histórico). */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('active', true)->whereNull('retired_at');
    }
}
