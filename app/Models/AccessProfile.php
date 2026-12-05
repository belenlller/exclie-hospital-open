<?php

namespace App\Models;

use App\Support\ViewAccess;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * PERFIL DE ACCESO: un puesto de la clínica expresado como conjunto de CAPACIDADES.
 *
 * Sustituye al enum de roles como fuente de permisos (spec §2 + decisión de producto
 * 2026-08-28). El único perfil con poder cableado es el que trae `is_admin`; los demás
 * valen exactamente lo que digan sus filas de `access_profile_capabilities`, y esas se
 * editan desde pantalla.
 */
class AccessProfile extends Model
{
    protected $fillable = ['name', 'slug', 'description', 'is_admin', 'is_system', 'active'];

    protected function casts(): array
    {
        return [
            'is_admin' => 'boolean',
            'is_system' => 'boolean',
            'active' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        // Cambiar un perfil cambia lo que ve MUCHA gente: se tira el memo de permisos para
        // que nadie siga viendo el mapa viejo dentro de la misma petición o del mismo test.
        static::saved(fn () => ViewAccess::flush());
        static::deleted(fn () => ViewAccess::flush());
    }

    public function capabilities(): HasMany
    {
        return $this->hasMany(AccessProfileCapability::class);
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /** Mapa "vista|capacidad" => bool de este perfil. */
    public function capabilityMap(): array
    {
        return $this->capabilities()->get()
            ->mapWithKeys(fn (AccessProfileCapability $c) => [
                $c->view_key . '|' . $c->capability => (bool) $c->enabled,
            ])->all();
    }

    /** ¿Este perfil concede la capacidad? El admin concede todo por definición. */
    public function grants(string $viewKey, string $capability = 'ver'): bool
    {
        if ($this->is_admin) {
            return true;
        }

        return (bool) ($this->capabilityMap()[$viewKey . '|' . $capability] ?? false);
    }
}
