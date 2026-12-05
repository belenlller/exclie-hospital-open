<?php

namespace App\Http\Middleware;

use App\Models\AccessProfile;
use App\Support\ViewAccess;
use App\Support\ViewRegistry;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuerza una CAPACIDAD (crear/editar/eliminar) sobre una vista. Uso: `cap:menu.catalogos,editar`.
 * Se monta sobre los Gates por rol (defensa en profundidad).
 *
 * ── POR QUÉ NO ES UN `abort(403)` A SECAS ────────────────────────────────────────────
 * Lo era, y en pantalla se veía como un modal blanco con «403 Forbidden» en inglés, sin
 * explicación y con el formulario perdido (beta test 03-sep-2026, BT-020: Admisión llenó
 * trece campos de una Hoja de Programación Quirúrgica y eso fue todo lo que obtuvo).
 *
 * El bloqueo se mantiene —lo que no se puede hacer, no se hace— pero el usuario merece saber
 * QUÉ pasó y A QUIÉN pedírselo. En una petición de Inertia se responde con una redirección
 * de vuelta y el mensaje como error de sesión: el formulario sobrevive y el aviso se lee
 * donde estaba trabajando.
 */
class EnsureCapAllowed
{
    /** Cómo se llama en español lo que se intentó hacer. */
    private const VERBOS = [
        'crear' => 'dar de alta',
        'editar' => 'modificar',
        'eliminar' => 'eliminar',
    ];

    public function handle(Request $request, Closure $next, string $viewKey, string $capability): Response
    {
        if (ViewAccess::allowsCap($request->user(), $viewKey, $capability)) {
            return $next($request);
        }

        $mensaje = $this->explicacion($viewKey, $capability);

        // Peticiones de Inertia que NO son de navegación: el usuario está dentro de una
        // pantalla, con un formulario abierto. Devolverle una página de error lo tira todo.
        if ($request->header('X-Inertia') && ! $request->isMethod('GET')) {
            return back()->withInput()->withErrors(['permiso' => $mensaje]);
        }

        abort(403, $mensaje);
    }

    /**
     * El mensaje: qué no se puede hacer, y quién sí puede.
     *
     * Nombrar a los puestos que sí tienen la capacidad ahorra la vuelta de «pregúntale a
     * alguien»: la clínica es chica y quien captura sabe a quién ir a buscar.
     */
    private function explicacion(string $viewKey, string $capability): string
    {
        $pantalla = ViewRegistry::byKey()[$viewKey]['label'] ?? $viewKey;
        $verbo = self::VERBOS[$capability] ?? $capability;

        $puestos = AccessProfile::query()
            ->where('active', true)
            ->where(fn ($q) => $q->where('is_admin', true)->orWhereHas(
                'capabilities',
                fn ($c) => $c->where('view_key', $viewKey)->where('capability', $capability)->where('enabled', true),
            ))
            ->orderBy('name')
            ->pluck('name')
            ->all();

        $quien = $puestos === []
            ? 'Ningún puesto la tiene configurada; se habilita en Perfiles de acceso.'
            : 'Lo puede hacer: '.implode(', ', $puestos).'.';

        return "Tu puesto no puede {$verbo} en «{$pantalla}». {$quien}";
    }
}
