<?php

namespace App\Support;

/**
 * Imágenes de la marca de la instalación (config/brand.php).
 *
 * Una imagen solo se ofrece si su archivo existe dentro de public/: una ruta mal escrita deja el
 * logotipo tipográfico en vez de una imagen rota. Las rutas con «..» o absolutas se rechazan.
 */
final class Brand
{
    public const IMAGES = ['logo', 'logo_dark', 'symbol', 'pattern'];

    /** Ruta en disco del archivo de la imagen, o null si no está configurada o no existe. */
    public static function path(string $key): ?string
    {
        $rel = trim((string) config('brand.'.$key, ''), '/ ');
        if ($rel === '' || str_contains($rel, '..') || str_contains($rel, '\\')) {
            return null;
        }
        $path = public_path($rel);

        return is_file($path) ? $path : null;
    }

    /** URL pública de la imagen, o null. */
    public static function url(string $key): ?string
    {
        return self::path($key) ? '/'.trim((string) config('brand.'.$key), '/ ') : null;
    }

    /** Lo que la interfaz necesita de la marca (se comparte con Inertia). */
    public static function forFrontend(): array
    {
        $out = [
            'product' => (string) config('brand.product'),
            'tagline' => (string) config('brand.tagline', ''),
        ];
        foreach (self::IMAGES as $key) {
            $out[$key] = self::url($key);
        }

        return $out;
    }
}
