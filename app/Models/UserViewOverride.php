<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Ajuste fino de visibilidad de una vista para un usuario (gana sobre la plantilla del rol). */
class UserViewOverride extends Model
{
    protected $fillable = ['user_id', 'view_key', 'capability', 'enabled'];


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

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
