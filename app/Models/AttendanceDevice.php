<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Checador registrado. Un renglón por aparato (o por kiosco web).
 *
 * `serial` es el SN con el que un equipo ADMS se identifica al empujar checadas;
 * es la llave con la que se acepta o se rechaza lo que llega por HTTP.
 */
class AttendanceDevice extends Model
{
    public const TIPOS = ['kiosk', 'adms', 'csv', 'manual'];

    protected $fillable = ['branch_id', 'nombre', 'tipo', 'serial', 'activo', 'last_seen_at'];

    protected function casts(): array
    {
        return ['activo' => 'boolean', 'last_seen_at' => 'datetime'];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(AttendanceEvent::class, 'device_id');
    }
}
