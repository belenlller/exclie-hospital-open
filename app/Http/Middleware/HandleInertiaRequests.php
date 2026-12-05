<?php

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            // Tope por archivo de config/subidas.php, para que cada pantalla de subida diga el real.
            'subidas' => ['maxMb' => \App\Support\Subidas::maxMb(), 'maxTexto' => \App\Support\Subidas::maxTexto()],
            'auth' => [
                'user' => $request->user() ? [
                    'id' => $request->user()->id,
                    'name' => $request->user()->name,
                    'email' => $request->user()->email,
                    'role' => $request->user()->role?->value ?? $request->user()->role,
                    // Fuente única de la etiqueta de rol — evita mapas duplicados en Vue.
                    // `role_label` se conserva por compatibilidad con las pantallas que ya lo
                    // pintan; lo que manda desde el 2026-08-28 es el PERFIL.
                    'role_label' => $request->user()->profileLabel(),
                    'access_profile_id' => $request->user()->access_profile_id,
                    'profile_label' => $request->user()->profileLabel(),
                    'branch_id' => $request->user()->branch_id,
                    // SIN UNIDAD = SIN ALCANCE. `User::scopedBranch()` devuelve -1 cuando la
                    // cuenta no tiene unidad y no puede ver todas: ninguna fila tiene
                    // `branch_id = -1`, así que la persona entra y NO VE NADA en ninguna
                    // pantalla. Es un endurecimiento correcto, pero era invisible: la bandeja
                    // decía «No se encontraron procedimientos» y nadie podía adivinar por qué.
                    // Con esta bandera el sistema lo dice en voz alta.
                    'sin_unidad' => ! $request->user()->seesAllBranches() && ! $request->user()->branch_id,
                ] : null,
                // Permisos por rol (C-2) para ocultar en la UI lo que el usuario no puede hacer.
                // La seguridad real vive en el backend (middleware can: + Gate); esto es solo UX.
                'can' => $request->user() ? [
                    'es_admin' => $request->user()->can('es-admin'),
                    'catalogos' => $request->user()->can('gestionar-catalogos'),
                    'finanzas' => $request->user()->can('ver-finanzas'),
                    'reportes' => $request->user()->can('ver-reportes'),
                    'marketing' => $request->user()->can('gestionar-marketing'),
                    'legales' => $request->user()->can('gestionar-legales'),
                    'inventario' => $request->user()->can('gestionar-inventario'),
                    'cobrar' => $request->user()->can('cobrar'),
                    'corte' => $request->user()->can('ver-corte'),
                    'facturar' => $request->user()->can('facturar'),
                    'gestionar_facturacion' => $request->user()->can('gestionar-facturacion'),
                    'dicom' => $request->user()->can('gestionar-dicom'),
                    'creditos' => $request->user()->can('ver-creditos'),
                    'aprobar_interpretacion' => $request->user()->can('aprobar-interpretacion'),
                    'entregar_resultados' => $request->user()->can('entregar-resultados'),
                    'todas_sucursales' => $request->user()->can('ver-todas-sucursales'),
                    // Acceso por pantalla (matriz 2026-06-18, PDF de cambios)
                    'agenda' => $request->user()->can('ver-agenda'),
                    'agenda_qx' => $request->user()->can('ver-agenda-qx'),
                    'worklist' => $request->user()->can('ver-worklist'),
                    'pacientes' => $request->user()->can('ver-pacientes'),
                    'interpretaciones' => $request->user()->can('ver-interpretaciones'),
                    // Acciones transversales: el capturista NO edita ni elimina (perfil solo-agregar).
                    'editar' => $request->user()->can('editar'),
                    // Firma con e.firma del SAT (módulo encendido + rol médico): botones Firmar y Configuración → e.firma.
                    'firmar' => \App\Domain\Signing\Services\SigningRollout::enabledFor($request->user()),
                    'eliminar' => $request->user()->can('eliminar'),
                ] : [],
                // Visibilidad efectiva (ver) por usuario/rol — usada por menú y pestañas.
                'views' => \App\Support\ViewAccess::for($request->user()),
                // Capacidades efectivas { ver, crear, editar, eliminar } por vista — gatean botones.
                'caps' => \App\Support\ViewAccess::capabilities($request->user()),
                // ¿Ve todas las unidades? Decide si se muestra el selector de Unidad (si no, casado).
                'sees_all_branches' => $request->user() ? $request->user()->seesAllBranches() : false,
            ],
            // Ajustes de instalación (feature flags + región) para que la UI muestre/oculte
            // módulos (separación RIS/LIS). La seguridad real vive en el backend (middleware
            // feature.worklist); esto es solo para el menú lateral y la página de Configuración.
            'settings' => [
                // Nombre de la clínica para los textos que la app compone y salen HACIA AFUERA
                // (hoy, el mensaje de WhatsApp con el enlace de resultados). Los impresos ya lo
                // tomaban de `ClinicIdentity`; la pantalla no, y por eso el mensaje al paciente
                // iba firmado con el nombre de OTRA clínica, heredado del sistema de origen.
                // Una sola fuente de identidad, también para lo que no se imprime.
                'clinic_name' => \App\Support\ClinicIdentity::current()->name,
                'worklist_enabled' => (bool) \App\Models\Setting::get('worklist_enabled', true),
                'quirofano_enabled' => (bool) \App\Models\Setting::get('quirofano_enabled', false),
                'expediente_qx_enabled' => (bool) \App\Models\Setting::get('expediente_qx_enabled', false),
                'inventario_avanzado_enabled' => (bool) \App\Models\Setting::get('inventario_avanzado_enabled', false),
                // Personal + checador (art. 132 LFT). El candado real es el middleware
                // `feature.personal` (404); esto solo decide si el menú se pinta.
                'personal_enabled' => (bool) \App\Models\Setting::get('personal_enabled', false),
                'firma_electronica_enabled' => \App\Domain\Signing\Services\SigningRollout::moduleEnabled(),
                'country' => \App\Models\Setting::get('country', 'MX'),
                'language' => \App\Models\Setting::get('language', 'es'),
                // Perfil de la App Procedimientos (qué tabs se muestran).
                'proc_radiologia' => (bool) \App\Models\Setting::get('proc_radiologia', true),
                'proc_hospitalario' => (bool) \App\Models\Setting::get('proc_hospitalario', false),
                // Modo demo: oculta logo y nombre de la clínica (ver config/app.php).
                'demo_hide_branding' => (bool) config('app.demo_hide_branding'),
                // Nombre con marca desde DATOS (Emisor raíz activo); null en demo o sin emisor.
                'institution_name' => \App\Support\Institution::brandedName(),
                // Accesos rápidos del login (ver config/app.php): bandera apagable, no un
                // borrado. Mientras se prueba la matriz de perfiles hacen falta.
                'login_quick_access' => (bool) config('app.login_quick_access'),
            ],
            // Imágenes de la marca de la instalación (config/brand.php). Sin imagen configurada,
            // las pantallas pintan el nombre de la clínica (`settings.clinic_name`).
            'brand' => \App\Support\Brand::forFrontend(),
            // Unidades para el selector global de la barra superior (solo si ve todas).
            'branches' => ($request->user() && $request->user()->seesAllBranches())
                ? \App\Models\Branch::orderBy('name')->get(['id', 'name'])
                : [],
            // Mensajes flash (ej. confirmación neutra de recuperación de contraseña).
            'flash' => [
                'status' => fn () => $request->session()->get('status'),
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
            ],
            // `errors` NO se redefine aquí: lo comparte `parent::share()` con UN mensaje (texto) por
            // campo. Desde el clon del RIS de origen se mandaba la LISTA completa de cada campo y las pantallas
            // pintaban `[ "mensaje" ]`; en /registro/medico, con dos reglas fallando en la CURP, el
            // formulario mutaba esa lista al pintarla y Firefox se congelaba (10-nov, en una prueba de uso).
        ];
    }
}
