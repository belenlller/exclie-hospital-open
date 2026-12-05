<?php

namespace App\Http\Controllers;

use App\Models\AccessProfile;
use App\Models\AccessProfileCapability;
use App\Models\User;
use App\Support\ViewAccess;
use App\Support\ViewRegistry;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * PERFILES DE ACCESO — la pantalla donde la clínica arma sus puestos sin programador.
 *
 * Es la contraparte visible del «borrón y cuenta nueva» (decisión de producto, 2026-08-28): el enum de
 * roles dejó de ser la fuente de permisos y en su lugar hay perfiles, que son datos. Crear el
 * puesto «Coordinadora de quirófano» ya no es una tarea de desarrollo: es una fila y unas
 * casillas.
 *
 * Tres candados que no se negocian, y los tres existen por la misma razón —que nadie se
 * quede fuera de su propio sistema:
 *  1. Siempre debe quedar UN perfil administrador activo.
 *  2. Siempre debe quedar UN usuario activo con ese perfil.
 *  3. Los perfiles del sistema (los siete de la spec) se editan pero no se borran.
 */
class AccessProfileController extends Controller
{
    public function index(Request $request)
    {
        $this->authorizeAdmin($request);

        return Inertia::render('AccessProfiles', [
            'profiles' => AccessProfile::withCount('users')->orderByDesc('is_admin')->orderBy('name')->get()
                ->map(fn (AccessProfile $p) => [
                    'id' => $p->id,
                    'name' => $p->name,
                    'slug' => $p->slug,
                    'description' => $p->description,
                    'is_admin' => $p->is_admin,
                    'is_system' => $p->is_system,
                    'active' => $p->active,
                    'users_count' => $p->users_count,
                    'capabilities' => $p->capabilityMap(),
                ]),
            // El mismo registro que consume el editor de permisos por usuario: una sola
            // fuente de apartados para todo el sistema.
            'viewGroups' => $this->viewGroups(),
            'users' => User::with('accessProfile:id,name')->orderBy('name')->get()
                ->map(fn (User $u) => [
                    'id' => $u->id,
                    'name' => $u->name,
                    'email' => $u->email,
                    'active' => (bool) $u->active,
                    'access_profile_id' => $u->access_profile_id,
                    'profile' => $u->accessProfile?->name,
                    // Se muestra el rol viejo mientras exista gente sin migrar: es la lista
                    // de pendientes de la limpieza, a la vista y no en un documento.
                    'role_label' => $u->role?->label() ?? 'Personal',
                ]),
        ]);
    }

    public function store(Request $request)
    {
        $this->authorizeAdmin($request);

        $data = $request->validate([
            'name' => 'required|string|max:80',
            'description' => 'nullable|string|max:255',
        ]);

        $profile = AccessProfile::create([
            'name' => $data['name'],
            'slug' => $this->uniqueSlug($data['name']),
            'description' => $data['description'] ?? null,
            // Un perfil nuevo nace SIN capacidades y sin poder de administrador. Que el
            // punto de partida sea "no puede nada" es deliberado: quien lo crea decide qué
            // abrir, en vez de descubrir qué se le olvidó cerrar.
            'is_admin' => false,
            'is_system' => false,
            'active' => true,
        ]);

        return back()->with('success', "Perfil «{$profile->name}» creado. Ahora marca lo que puede ver y editar.");
    }

    public function update(Request $request, AccessProfile $accessProfile)
    {
        $this->authorizeAdmin($request);
        // D1 (revisión 2026-11-25): el acceso rápido «Administrador» no cambia perfiles de la casa.
        if ($bloqueo = \App\Support\DemoOutbound::bloqueoDePerfil($request->user(), $accessProfile)) {
            return back()->with('error', $bloqueo);
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'description' => 'nullable|string|max:255',
            'active' => 'required|boolean',
        ]);

        // Candado 1: no se apaga el último administrador.
        if ($accessProfile->is_admin && ! $data['active'] && ! $this->otroAdminActivoExiste($accessProfile)) {
            return back()->with('error', 'No se puede desactivar el único perfil de administrador: el sistema se quedaría sin quién entre.');
        }

        $accessProfile->update([
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'active' => $data['active'],
        ]);

        return back()->with('success', 'Perfil actualizado.');
    }

    /** Guarda la matriz de capacidades del perfil (lo que la clínica marca en la pantalla). */
    public function saveCapabilities(Request $request, AccessProfile $accessProfile)
    {
        $this->authorizeAdmin($request);
        // D1 (revisión 2026-11-25): el acceso rápido «Administrador» no cambia perfiles de la casa.
        if ($bloqueo = \App\Support\DemoOutbound::bloqueoDePerfil($request->user(), $accessProfile)) {
            return back()->with('error', $bloqueo);
        }

        // El perfil administrador no tiene matriz: lo puede todo por definición, y guardarle
        // filas daría la falsa impresión de que se le puede recortar desde aquí.
        if ($accessProfile->is_admin) {
            return back()->with('error', 'El perfil de administrador lo puede todo: no se configura por capacidades.');
        }

        $data = $request->validate(['capabilities' => 'present|array']);

        DB::transaction(function () use ($accessProfile, $data) {
            foreach ($data['capabilities'] as $composite => $enabled) {
                [$key, $cap] = array_pad(explode('|', (string) $composite, 2), 2, 'ver');

                // Llave desconocida o capacidad que la vista no soporta: se ignora en
                // silencio. El cliente no dicta el registro de vistas.
                if (! ViewRegistry::exists($key) || ! in_array($cap, ViewRegistry::capsFor($key), true)) {
                    continue;
                }
                // `admin_only`: no se concede por perfil. Ver ViewRegistry.
                if (! empty(ViewRegistry::byKey()[$key]['admin_only'])) {
                    continue;
                }

                if ($enabled) {
                    AccessProfileCapability::updateOrCreate(
                        ['access_profile_id' => $accessProfile->id, 'view_key' => $key, 'capability' => $cap],
                        ['enabled' => true],
                    );
                } else {
                    AccessProfileCapability::where('access_profile_id', $accessProfile->id)
                        ->where('view_key', $key)->where('capability', $cap)->delete();
                }
            }
        });

        // Los borrados de arriba son de query builder y no disparan eventos de modelo.
        ViewAccess::flush();

        return back()->with('success', "Capacidades de «{$accessProfile->name}» guardadas.");
    }

    public function destroy(Request $request, AccessProfile $accessProfile)
    {
        $this->authorizeAdmin($request);
        // D1 (revisión 2026-11-25): el acceso rápido «Administrador» no cambia perfiles de la casa.
        if ($bloqueo = \App\Support\DemoOutbound::bloqueoDePerfil($request->user(), $accessProfile)) {
            return back()->with('error', $bloqueo);
        }

        // Candado 3: los siete perfiles de la spec se editan, no se borran.
        if ($accessProfile->is_system) {
            return back()->with('error', 'Los perfiles del sistema no se eliminan; se editan o se desactivan.');
        }
        if ($accessProfile->users()->exists()) {
            return back()->with('error', 'Ese perfil todavía tiene personas asignadas: muévelas antes de eliminarlo.');
        }

        $nombre = $accessProfile->name;
        $accessProfile->delete();

        return back()->with('success', "Perfil «{$nombre}» eliminado.");
    }

    /** Mueve a una persona de perfil (la migración diaria, no la masiva del seeder). */
    public function assignUser(Request $request, User $user)
    {
        $this->authorizeAdmin($request);
        // Revisión 2026-11-25: el acceso rápido «Administrador» no mueve de perfil una cuenta real.
        if ($bloqueo = \App\Support\DemoOutbound::bloqueoDeCuentas($request->user(), $user->id, false)) {
            return back()->with('error', $bloqueo);
        }

        $data = $request->validate([
            'access_profile_id' => ['nullable', Rule::exists('access_profiles', 'id')],
        ]);

        $destino = $data['access_profile_id'] ? AccessProfile::find($data['access_profile_id']) : null;

        // Candado 2: no se saca al último administrador activo.
        if ($this->esUltimoAdminActivo($user) && ! ($destino?->is_admin)) {
            return back()->with('error', 'Es la única persona con perfil de administrador activa: asigna otra antes de moverla.');
        }

        $user->forceFill(['access_profile_id' => $destino?->id])->save();

        return back()->with('success', "{$user->name} quedó en «" . ($destino?->name ?? 'sin perfil') . '».');
    }

    /** Vistas del registro agrupadas, sin las que no se conceden por perfil. */
    private function viewGroups(): array
    {
        $groups = [];
        foreach (ViewRegistry::all() as $v) {
            if (! empty($v['admin_only'])) {
                continue;
            }
            $groups[$v['group']][] = [
                'key' => $v['key'],
                'label' => $v['label'],
                'feature' => $v['feature'],
                'sensitive' => $v['sensitive'] ?? false,
                'caps' => ViewRegistry::capsFor($v['key']),
            ];
        }

        return collect($groups)->map(fn ($views, $group) => ['group' => $group, 'views' => $views])->values()->all();
    }

    /** ¿Existe OTRO perfil administrador activo además de este? */
    private function otroAdminActivoExiste(AccessProfile $profile): bool
    {
        return AccessProfile::where('is_admin', true)->where('active', true)
            ->whereKeyNot($profile->id)->exists();
    }

    /** ¿Esta persona es la única con perfil de administrador y activa? */
    private function esUltimoAdminActivo(User $user): bool
    {
        if (! $user->accessProfile?->is_admin || ! $user->active) {
            return false;
        }

        return ! User::where('active', true)->whereKeyNot($user->id)
            ->whereHas('accessProfile', fn ($q) => $q->where('is_admin', true))->exists();
    }

    private function authorizeAdmin(Request $request): void
    {
        abort_unless($request->user()?->can('es-admin'), 403);
    }

    /** Slug estable a partir del nombre; si choca, se numera. */
    private function uniqueSlug(string $name): string
    {
        $base = Str::slug($name) ?: 'perfil';
        $slug = $base;
        $i = 2;
        while (AccessProfile::where('slug', $slug)->exists()) {
            $slug = $base . '-' . $i++;
        }

        return Str::limit($slug, 60, '');
    }
}
