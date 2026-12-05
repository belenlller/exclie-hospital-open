<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Empareja PERSONAS por nombre sin depender de cómo se escribió: sin «Dr./Dra.», acentos,
 * mayúsculas ni espacios dobles. Una sola regla para el directorio médico y para la
 * aprobación de solicitudes de credencialización: si cada lado comparara distinto, la misma
 * persona terminaría dos veces en el catálogo.
 */
class NombrePersona
{
    public static function normalizar(string $s): string
    {
        $s = mb_strtolower(trim($s));
        $s = strtr($s, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
        $s = preg_replace('/^(dr|dra)\.?\s+/u', '', $s);
        $s = preg_replace('/[^a-z0-9 ]/u', ' ', $s);

        return trim(preg_replace('/\s+/', ' ', $s));
    }

    /**
     * El registro cuyo nombre coincide: exacto (normalizado), o uno contenido en el otro con 2+
     * palabras — «Luis Arturo Ejemplo» ↔ «Luis Arturo Ejemplo Ficticio» — y SOLO si hay un
     * candidato. Con dos, no se adivina.
     */
    public static function buscar(Collection $registros, string $nombre): ?Model
    {
        $buscado = self::normalizar($nombre);
        $exacto = $registros->first(fn ($r) => self::normalizar((string) $r->name) === $buscado);
        if ($exacto) {
            return $exacto;
        }

        $palabras = explode(' ', $buscado);
        $candidatos = $registros->filter(function ($r) use ($palabras) {
            $otras = explode(' ', self::normalizar((string) $r->name));
            [$corto, $largo] = count($otras) < count($palabras) ? [$otras, $palabras] : [$palabras, $otras];

            return count($corto) >= 2 && array_diff($corto, $largo) === [];
        });

        return $candidatos->count() === 1 ? $candidatos->first() : null;
    }
}
