<?php

namespace App\Support\Manuals;

use App\Enums\UserRole;
use App\Models\AccessProfile;
use App\Models\User;
use Database\Seeders\AccessProfileSeeder;

/**
 * BIBLIOTECA DE MANUALES — la zona «Entrenamiento» por dentro.
 *
 * ── DÓNDE VIVEN LOS MANUALES ─────────────────────────────────────────────────────────────
 * En `resources/manuales/<slug>/manual.json`, versionados en el repo. La razón está escrita
 * en `resources/manuales/README.md` y viene del plan del 29-ago §4: la regla «el manual se
 * actualiza con CADA cambio del sistema» solo es verificable si el manual vive donde vive el
 * código. Si cambia una pantalla y el manual no, se ve en el diff. En una base de datos o en
 * un Drive, esa regla sería una buena intención que nadie puede probar.
 *
 * Esta clase NO escribe nada: lee el repo. No hay alta, ni edición, ni borrado de manuales
 * desde el sistema — igual que el libro de controlados, y por el mismo motivo: un artefacto
 * que se puede tocar desde la pantalla deja de servir como constancia de nada.
 *
 * ── QUIÉN VE QUÉ ─────────────────────────────────────────────────────────────────────────
 * Los manuales son POR PERFIL, no por persona (plan §5.1). Un cuadernillo declara los slugs
 * de `access_profiles` que lo reciben; el administrador los ve todos.
 *
 * La excepción es deliberada y del responsable del producto (plan §5.3): un manual con `audiencia: todos` —hoy
 * la hojita del checador— lo ve CUALQUIER usuario autenticado, incluido el médico que solo
 * entra y sale de Procedimientos, «porque es bueno para saber los movimientos de la clínica».
 * Por eso la autorización de la hojita NO cuelga de `menu.entrenamiento`: si colgara, un
 * perfil al que le quitaran la zona se quedaría también sin saber cómo checar su entrada.
 *
 * ── USUARIOS SIN PERFIL (camino de rol legado) ───────────────────────────────────────────
 * Se traducen con el mismo mapa que usa el seeder de perfiles (`ROLE_TO_PROFILE`). Sin eso,
 * quien todavía no ha sido migrado se quedaría sin manual por un detalle de implementación
 * que a esa persona no le consta.
 */
final class ManualLibrary
{
    /** Memo por petición: la pantalla y el buscador leen la misma biblioteca varias veces. */
    private static ?array $memo = null;

    /** Tira el memo (lo usan las pruebas y cualquier regeneración en caliente). */
    public static function flush(): void
    {
        self::$memo = null;
    }

    /** Carpeta raíz del contenido. Configurable para que una prueba pueda apuntar a otra. */
    public static function basePath(): string
    {
        return (string) config('manuales.path', resource_path('manuales'));
    }

    /**
     * Todos los manuales del repo, indexados por slug y en orden estable.
     *
     * Los transversales van primero: son los que le sirven a todo el mundo, y en una lista
     * corta el orden es la única jerarquía que hay.
     *
     * @return array<string, Manual>
     */
    public static function all(): array
    {
        if (self::$memo !== null) {
            return self::$memo;
        }

        $out = [];
        foreach (glob(self::basePath() . '/*/manual.json') ?: [] as $archivo) {
            $manual = self::leer($archivo);
            if ($manual !== null) {
                $out[$manual->slug] = $manual;
            }
        }

        uasort($out, fn (Manual $a, Manual $b) => [$a->esTransversal() ? 0 : 1, $a->titulo]
            <=> [$b->esTransversal() ? 0 : 1, $b->titulo]);

        return self::$memo = $out;
    }

    public static function find(string $slug): ?Manual
    {
        return self::all()[$slug] ?? null;
    }

    /**
     * Lee y valida un `manual.json`.
     *
     * Un archivo mal formado se ignora en silencio en producción —una zona de manuales que
     * revienta la sesión de quien entra es peor que un manual faltante—, pero la prueba
     * `TrainingManualsTest` valida la estructura de TODOS los manuales del repo: el error se
     * ve al correr la suite, no cuando un usuario abre la pantalla.
     */
    private static function leer(string $archivo): ?Manual
    {
        $dir = dirname($archivo);
        $datos = json_decode((string) file_get_contents($archivo), true);

        if (! is_array($datos)) {
            return null;
        }

        $slug = (string) ($datos['slug'] ?? '');
        // El slug manda en la URL: si no coincide con la carpeta, los enlaces mienten.
        if ($slug === '' || $slug !== basename($dir) || ! preg_match('/^[a-z0-9-]+$/', $slug)) {
            return null;
        }

        $audiencia = (string) ($datos['audiencia'] ?? Manual::AUDIENCIA_PERFIL);
        if (! in_array($audiencia, [Manual::AUDIENCIA_PERFIL, Manual::AUDIENCIA_TODOS], true)) {
            return null;
        }

        $capitulos = array_values(array_filter(
            $datos['capitulos'] ?? [],
            fn ($c) => is_array($c) && ! empty($c['titulo']),
        ));

        if ($capitulos === []) {
            return null; // un manual sin capítulos no es un manual
        }

        return new Manual(
            slug: $slug,
            dir: $dir,
            titulo: (string) ($datos['titulo'] ?? $slug),
            subtitulo: (string) ($datos['subtitulo'] ?? ''),
            audiencia: $audiencia,
            perfiles: array_values(array_filter(array_map('strval', $datos['perfiles'] ?? []))),
            resumen: (string) ($datos['resumen'] ?? ''),
            flujo: is_array($datos['flujo'] ?? null) ? $datos['flujo'] : [],
            version: (string) ($datos['version'] ?? ''),
            ejemplo: (bool) ($datos['ejemplo'] ?? false),
            capitulos: $capitulos,
        );
    }

    // ── Quién es quién ───────────────────────────────────────────────────────────────────

    /** Slug del perfil de la persona (o su equivalente por rol, si aún no tiene perfil). */
    public static function profileSlugFor(?User $user): ?string
    {
        if (! $user) {
            return null;
        }

        if ($user->access_profile_id) {
            $p = AccessProfile::find($user->access_profile_id);

            // Perfil borrado o desactivado: sin manuales de puesto. Mismo fallo seguro que
            // ViewAccess — más vale que alguien llame al administrador a que herede lo ajeno.
            return $p && $p->active ? $p->slug : null;
        }

        return AccessProfileSeeder::ROLE_TO_PROFILE[$user->role?->value ?? (int) $user->role] ?? null;
    }

    /** ¿Es administrador? (perfil `is_admin`, o el rol ADMIN para quien no tiene perfil). */
    public static function isAdmin(?User $user): bool
    {
        if (! $user) {
            return false;
        }

        if ($user->access_profile_id) {
            $p = AccessProfile::find($user->access_profile_id);

            return (bool) ($p && $p->active && $p->is_admin);
        }

        return ($user->role?->value ?? (int) $user->role) === UserRole::ADMIN->value;
    }

    /** Nombre legible del perfil, para que la pantalla diga de quién es el cuadernillo. */
    public static function profileNameFor(?User $user): string
    {
        if ($user?->access_profile_id) {
            $p = AccessProfile::find($user->access_profile_id);
            if ($p && $p->active) {
                return $p->name;
            }
        }

        $slug = self::profileSlugFor($user);
        if ($slug === null) {
            return 'Sin perfil asignado';
        }

        return AccessProfileSeeder::MATRIX[$slug]['name'] ?? $slug;
    }

    // ── Autorización ─────────────────────────────────────────────────────────────────────

    /** ¿Esta persona puede abrir este manual? */
    public static function allows(?User $user, Manual $manual): bool
    {
        if (! $user) {
            return false;
        }

        // Hojita transversal: la ve cualquiera que haya iniciado sesión (decisión de producto).
        if ($manual->esTransversal()) {
            return true;
        }

        if (self::isAdmin($user)) {
            return true;
        }

        $slug = self::profileSlugFor($user);

        return $slug !== null && in_array($slug, $manual->perfiles, true);
    }

    /**
     * Los manuales que esta persona puede abrir, en orden.
     *
     * @return array<int, Manual>
     */
    public static function visibleFor(?User $user): array
    {
        return array_values(array_filter(
            self::all(),
            fn (Manual $m) => self::allows($user, $m),
        ));
    }

    // ── Buscador ─────────────────────────────────────────────────────────────────────────

    /**
     * Normaliza para buscar: sin acentos, minúsculas y con los espacios colapsados.
     *
     * Quien va a usar esto tiene poco nivel de informática y escribe «factura» buscando
     * «Facturación», o «cirugia» sin acento. Un buscador que exige escribir el acento
     * correcto es un buscador que la gente deja de usar a la segunda vez.
     */
    public static function normaliza(string $texto): string
    {
        $t = mb_strtolower(trim($texto), 'UTF-8');
        $t = strtr($t, [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n',
        ]);

        return (string) preg_replace('/\s+/', ' ', $t);
    }

    /**
     * Busca texto SOLO dentro de lo que esta persona puede ver, y devuelve en qué capítulo
     * está cada coincidencia.
     *
     * Lo importante para el usuario no es la lista de manuales: es la frase «Manual de
     * Almacén · capítulo 3: Recibir una orden de compra». Por eso cada resultado carga el
     * número y el título del capítulo, y un fragmento del texto alrededor de la coincidencia.
     *
     * Lo importante para la seguridad es que el filtro por permiso se aplique ANTES de
     * buscar: un buscador que dice «hay 4 coincidencias en un manual que no puedes abrir»
     * ya filtró de más.
     */
    public static function search(?User $user, string $consulta, int $limite = 40): array
    {
        $q = self::normaliza($consulta);
        if (mb_strlen($q) < 2) {
            return [];
        }

        // Se busca por PALABRAS, no por la frase literal. Encontrado al probar el buscador ya
        // desplegado (01-sep-2026): «puntos» daba 5 resultados y «cobrar puntos» daba CERO,
        // porque esas dos palabras juntas no aparecen seguidas en ningún lado. Y quien tiene
        // poco nivel de informática no escribe una palabra suelta: escribe lo que necesita
        // hacer. Un buscador que castiga eso es un buscador que se deja de usar.
        // Todas las palabras deben aparecer en el capítulo (Y, no O): con O, «cobrar puntos»
        // devolvería todo lo que hable de cobrar, y la lista larga es tan inútil como la vacía.
        $terminos = array_values(array_filter(
            explode(' ', $q),
            fn (string $t) => mb_strlen($t) >= 2,
        )) ?: [$q];

        $resultados = [];
        foreach (self::visibleFor($user) as $manual) {
            foreach ($manual->toArray()['capitulos'] as $cap) {
                $partes = array_merge(
                    [$cap['titulo'], $cap['ruta'], $cap['descripcion']],
                    $cap['pasos'],
                    array_map(
                        fn ($f) => trim(($f['problema'] ?? '') . ' ' . ($f['solucion'] ?? '')),
                        $cap['si_algo_sale_mal'],
                    ),
                );

                $texto = trim(implode(' · ', array_filter($partes)));
                $pos = self::posicionDe($terminos, self::normaliza($texto));
                if ($pos === false) {
                    continue;
                }

                $resultados[] = [
                    'manual_slug' => $manual->slug,
                    'manual_titulo' => $manual->titulo,
                    'manual_transversal' => $manual->esTransversal(),
                    'capitulo_id' => $cap['id'],
                    'capitulo_numero' => $cap['numero'],
                    'capitulo_titulo' => $cap['titulo'],
                    'fragmento' => self::fragmento($texto, $pos),
                    'url' => '/entrenamiento/' . $manual->slug . '#' . $cap['id'],
                ];

                if (count($resultados) >= $limite) {
                    return $resultados;
                }
            }
        }

        return $resultados;
    }

    /**
     * ¿Están TODAS las palabras en este texto? Si sí, dónde conviene recortar el fragmento.
     *
     * Se ancla en la palabra MÁS LARGA de la consulta, no en la primera: en «cobrar puntos»,
     * «puntos» es la que distingue, y es junto a ella donde está la frase que le sirve a quien
     * buscó. Anclar en la primera dejaría el fragmento sobre la palabra más común.
     *
     * @param  list<string>  $terminos
     * @return int|false
     */
    private static function posicionDe(array $terminos, string $texto): int|false
    {
        $ancla = false;
        $masLargo = -1;

        foreach ($terminos as $termino) {
            $pos = mb_strpos($texto, $termino);
            if ($pos === false) {
                return false; // falta una palabra: este capítulo no es.
            }
            if (mb_strlen($termino) > $masLargo) {
                $masLargo = mb_strlen($termino);
                $ancla = $pos;
            }
        }

        return $ancla;
    }

    /** Un pedazo de texto alrededor de la coincidencia, para que se vea el contexto. */
    private static function fragmento(string $texto, int $pos, int $ancho = 140): string
    {
        $inicio = max(0, $pos - 40);
        $trozo = mb_substr($texto, $inicio, $ancho);

        return ($inicio > 0 ? '…' : '') . trim($trozo) . (mb_strlen($texto) > $inicio + $ancho ? '…' : '');
    }
}
