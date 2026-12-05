<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Plantilla de visibilidad de una vista para un rol. */
class RoleViewSetting extends Model
{
    protected $fillable = ['role', 'view_key', 'capability', 'enabled'];


    protected static function booted(): void
    {
        // Cambiar un permiso tiene que verse en la MISMA petición: ViewAccess memoiza el
        // mapa por usuario y aquí se le avisa que quedó viejo.
        static::saved(fn () => \App\Support\ViewAccess::flush());
        static::deleted(fn () => \App\Support\ViewAccess::flush());
    }

    protected function casts(): array
    {
        return ['enabled' => 'boolean'];
    }
}
