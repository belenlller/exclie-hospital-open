<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Ajuste del sistema (clave/valor JSON) a nivel instalación.
 * Feature flags y región. Memoiza la tabla completa por request (es diminuta)
 * para no consultar la BD por cada lectura desde el middleware de Inertia.
 */
class Setting extends Model
{
    protected $fillable = ['key', 'value'];

    protected $casts = ['value' => 'json'];

    /** Cache en memoria por request: key => value. */
    protected static ?array $cache = null;

    protected static function loadAll(): array
    {
        if (static::$cache === null) {
            static::$cache = static::query()->pluck('value', 'key')->all();
        }
        return static::$cache;
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        return static::loadAll()[$key] ?? $default;
    }

    public static function set(string $key, mixed $value): void
    {
        static::updateOrCreate(['key' => $key], ['value' => $value]);
        if (static::$cache !== null) {
            static::$cache[$key] = $value;
        }
    }
}
