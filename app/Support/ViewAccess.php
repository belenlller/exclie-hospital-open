<?php

namespace App\Support;

use App\Enums\UserRole;
use App\Models\AccessProfile;
use App\Models\RoleViewSetting;
use App\Models\Setting;
use App\Models\User;
use App\Models\UserViewOverride;
use Illuminate\Support\Facades\Gate;

/**
 * Resuelve la VISIBILIDAD y las CAPACIDADES (ver/crear/editar/eliminar) de cada vista para un
 * usuario. Hay DOS caminos, y el que manda es el primero que aplique:
 *
 *  A) PERFIL DE ACCESO (`users.access_profile_id`) — el modelo nuevo (spec §2, decisión de
 *     el responsable del producto 2026-08-28). El perfil es la AUTORIDAD y es de mundo cerrado:
 *
 *         efectivo(cap) = globalOk AND ( override_del_usuario ?? capacidad_del_perfil ?? FALSE )
 *
 *     Lo que el perfil no concede, no existe. Por eso un perfil da 403 en todo lo que su
 *     matriz no menciona, sin depender de qué rol traía la persona.
 *
 *  B) ROL (legado) — para quien todavía no tiene perfil. Se conserva intacto:
 *
 *         efectivo(cap) = globalOk AND ( override ?? plantilla_de_rol ?? línea_base(gate) )
 *
 * En ambos: el ADMIN ve/puede todo lo globalmente activo; las vistas SENSIBLES no escalan
 * (un override solo puede restringir, nunca conceder); y crear/editar/eliminar exigen VER.
 */
class ViewAccess
{
    /**
     * Memo por petición. Los Gates ahora consultan al perfil, así que este mapa se pide
     * decenas de veces por request; sin memo serían decenas de pares de consultas.
     * La llave incluye rol y perfil para que un cambio en memoria no lea un mapa viejo, y
     * los modelos de permisos llaman a flush() al guardarse.
     */
    private static array $memo = [];

    /** Tira el memo (lo llaman los modelos de permisos al guardar/borrar). */
    public static function flush(): void
    {
        self::$memo = [];
    }

    /** Mapa key => bool de VISIBILIDAD (ver). Compatibilidad con el menú y las pestañas. */
    public static function for(?User $user): array
    {
        $caps = self::capabilities($user);

        return array_map(fn ($c) => (bool) ($c['ver'] ?? false), $caps);
    }

    /** Mapa key => { ver, crear, editar, eliminar } (solo las capacidades soportadas). */
    public static function capabilities(?User $user): array
    {
        return $user ? self::resolveAll($user)['caps'] : [];
    }

    /**
     * Capacidad del PERFIL ignorando el feature flag global — la que consultan los Gates.
     *
     * Los gates nunca supieron de flags: cuando un módulo está apagado, quien devuelve 404
     * es el middleware `feature.*`/`view:`, y ese 404 es deliberado (un módulo apagado no
     * anuncia que existe). Si el gate mirara el flag, la misma URL contestaría 403 y le diría
     * a quien pregunta que la ruta está ahí, solo que sin permiso. Se conserva el 404.
     */
    public static function profileAllowsCap(?User $user, string $key, string $cap): bool
    {
        if (! $user || ! $user->access_profile_id) {
            return false;
        }

        return (bool) (self::resolveAll($user)['raw'][$key . '|' . $cap] ?? false);
    }

    /** Resuelve (y memoiza) el mapa efectivo y el crudo de un usuario. */
    private static function resolveAll(User $user): array
    {
        $memoKey = $user->id
            ? 'u' . $user->id . ':' . ($user->role?->value ?? (int) $user->role) . ':' . ($user->access_profile_id ?? 0)
            : null;
        if ($memoKey !== null && array_key_exists($memoKey, self::$memo)) {
            return self::$memo[$memoKey];
        }

        $out = $user->access_profile_id
            ? self::fromProfile($user)
            : ['caps' => self::fromRole($user), 'raw' => []];

        if ($memoKey !== null) {
            self::$memo[$memoKey] = $out;
        }

        return $out;
    }

    /**
     * Camino A — el usuario tiene PERFIL. Ojo: aquí NO se consulta ningún Gate, y es a
     * propósito: los Gates ahora preguntan por el perfil, así que llamarlos desde aquí
     * sería una recursión infinita. El perfil se basta solo.
     */
    private static function fromProfile(User $user): array
    {
        $profile = AccessProfile::with('capabilities')->find($user->access_profile_id);

        // Perfil borrado o desactivado = sin permisos. Es el fallo seguro: preferimos que
        // alguien se quede fuera y llame al administrador, a que herede permisos de nadie.
        if (! $profile || ! $profile->active) {
            return ['caps' => self::denyAll(), 'raw' => []];
        }

        $isAdmin = (bool) $profile->is_admin;
        $rows = $profile->capabilityMap();
        $overrides = UserViewOverride::where('user_id', $user->id)->get()
            ->mapWithKeys(fn ($r) => [$r->view_key . '|' . $r->capability => (bool) $r->enabled])->all();

        $out = [];
        $raw = [];
        foreach (ViewRegistry::all() as $def) {
            $key = $def['key'];
            $globalOk = $def['feature'] === null || (bool) Setting::get($def['feature'], false);
            $adminOnly = ! empty($def['admin_only']);
            $sensitive = ! empty($def['sensitive']);

            $pick = function (string $cap) use ($key, $rows, $overrides, $isAdmin, $adminOnly, $sensitive): bool {
                if ($adminOnly) {
                    return $isAdmin;
                }
                if ($isAdmin) {
                    return true;
                }
                $k = $key . '|' . $cap;
                $fromProfile = (bool) ($rows[$k] ?? false);
                $val = array_key_exists($k, $overrides) ? $overrides[$k] : $fromProfile;

                // Sensible: el ajuste por usuario solo RESTRINGE lo que el perfil concede.
                return $sensitive ? ($val && $fromProfile) : $val;
            };

            $verRaw = $pick('ver');
            $caps = ['ver' => $verRaw && $globalOk];
            $raw[$key . '|ver'] = $verRaw;

            foreach (ViewRegistry::capsFor($key) as $cap) {
                if ($cap === 'ver') {
                    continue;
                }
                // No se puede crear/editar/eliminar lo que no se ve.
                $valRaw = $pick($cap) && $verRaw;
                $raw[$key . '|' . $cap] = $valRaw;
                $caps[$cap] = $valRaw && $globalOk;
            }

            $out[$key] = $caps;
        }

        return ['caps' => $out, 'raw' => $raw];
    }

    /** Camino B — LEGADO por rol (para usuarios que aún no tienen perfil asignado). */
    private static function fromRole(User $user): array
    {
        $isAdmin = ($user->role?->value ?? $user->role) === UserRole::ADMIN->value;
        $roleVal = $user->role?->value ?? (int) $user->role;

        $roleSettings = RoleViewSetting::where('role', $roleVal)->get()
            ->keyBy(fn ($r) => $r->view_key . '|' . $r->capability);
        $userOverrides = UserViewOverride::where('user_id', $user->id)->get()
            ->keyBy(fn ($r) => $r->view_key . '|' . $r->capability);

        $out = [];
        foreach (ViewRegistry::all() as $def) {
            $key = $def['key'];
            $globalOk = $def['feature'] === null || (bool) Setting::get($def['feature'], false);

            // Pantallas de administración pura: no se conceden por plantilla ni por override.
            if (! empty($def['admin_only'])) {
                $out[$key] = array_fill_keys(ViewRegistry::capsFor($key), $isAdmin && $globalOk);
                continue;
            }

            $supported = ViewRegistry::capsFor($key);
            $caps = [];

            // VER primero (las demás capacidades dependen de él).
            $verBaseline = $def['gate'] === null || Gate::forUser($user)->allows($def['gate']);
            $ver = self::resolve($key, 'ver', $verBaseline, $def, $globalOk, $isAdmin, $verBaseline, $roleSettings, $userOverrides);
            $caps['ver'] = $ver;

            foreach ($supported as $cap) {
                if ($cap === 'ver') {
                    continue;
                }
                $baseline = match ($cap) {
                    'crear' => $verBaseline, // si puede ver el módulo, por defecto puede agregar
                    'editar' => Gate::forUser($user)->allows('editar'),
                    'eliminar' => Gate::forUser($user)->allows('eliminar'),
                    default => false,
                };
                $val = self::resolve($key, $cap, $baseline, $def, $globalOk, $isAdmin, $verBaseline, $roleSettings, $userOverrides);
                $caps[$cap] = $val && $ver; // no se puede crear/editar/eliminar lo que no se ve
            }

            $out[$key] = $caps;
        }

        return $out;
    }

    /** Todo apagado (perfil ausente o desactivado). */
    private static function denyAll(): array
    {
        $out = [];
        foreach (ViewRegistry::all() as $def) {
            $out[$def['key']] = array_fill_keys(ViewRegistry::capsFor($def['key']), false);
        }

        return $out;
    }

    /** Resuelve una (vista, capacidad) por el camino de ROL. */
    private static function resolve(string $key, string $cap, bool $baseline, array $def, bool $globalOk, bool $isAdmin, bool $verBaseline, $roleSettings, $userOverrides): bool
    {
        if (! $globalOk) {
            return false;
        }
        if ($isAdmin) {
            return true;
        }

        $k = $key . '|' . $cap;
        $choice = $userOverrides->has($k)
            ? (bool) $userOverrides->get($k)->enabled
            : ($roleSettings->has($k) ? (bool) $roleSettings->get($k)->enabled : $baseline);

        // Sensible: no escala (override/plantilla solo puede restringir respecto al rol).
        if (! empty($def['sensitive'])) {
            $choice = $choice && $verBaseline;
        }

        return $choice;
    }

    /** ¿El usuario puede VER una vista? */
    public static function allows(?User $user, string $key): bool
    {
        return (bool) (self::for($user)[$key] ?? false);
    }

    /** ¿El usuario tiene una CAPACIDAD concreta sobre una vista? */
    public static function allowsCap(?User $user, string $key, string $cap): bool
    {
        return (bool) (self::capabilities($user)[$key][$cap] ?? false);
    }
}
