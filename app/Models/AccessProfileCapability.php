<?php

namespace App\Models;

use App\Support\ViewAccess;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Una capacidad (ver/crear/editar/eliminar) de un perfil sobre un apartado del sistema. */
class AccessProfileCapability extends Model
{
    protected $fillable = ['access_profile_id', 'view_key', 'capability', 'enabled'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::saved(fn () => ViewAccess::flush());
        static::deleted(fn () => ViewAccess::flush());
    }

    public function profile(): BelongsTo
    {
        return $this->belongsTo(AccessProfile::class, 'access_profile_id');
    }
}
