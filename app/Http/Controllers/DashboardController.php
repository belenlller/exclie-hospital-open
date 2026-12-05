<?php

namespace App\Http\Controllers;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Setting;
use App\Models\User;
use App\Services\DashboardWidgetService;
use App\Support\DashboardWidgets;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Tablero modular por widgets. Cada usuario ve un conjunto de widgets resuelto así:
 *   preferencia del USUARIO  ??  default del ROL (que el admin configura)  ??  default del catálogo.
 * El admin además puede editar el default de cada rol. Ver App\Support\DashboardWidgets.
 */
class DashboardController extends Controller
{
    public function index(Request $request): Response
    {
        $user = Auth::user();
        $branchId = $user->scopedBranch($request->input('branch_id'));
        // Periodo por defecto: la SEMANA ACTIVA de lunes a viernes (sin fin de semana).
        // Si hoy es jueves, muestra de lunes a viernes de esta misma semana.
        $startDate = $request->input('start_date', Carbon::now()->startOfWeek(Carbon::MONDAY)->toDateString());
        $endDate = $request->input('end_date', Carbon::now()->startOfWeek(Carbon::MONDAY)->addDays(4)->toDateString());

        $catalog = DashboardWidgets::all();
        $enabled = $this->enabledFor($user);

        // Solo se computan los widgets activos (eficiencia).
        $svc = new DashboardWidgetService($branchId ?: null, $startDate, $endDate, $user->id);
        $data = $svc->compute($enabled);

        // B3: gate `es-admin` (perfil, o rol si no tiene perfil), igual que saveRoleDefaults().
        $isAdmin = $user->can('es-admin');

        return Inertia::render('Dashboard', [
            'catalog' => $catalog,
            'enabled' => array_values($enabled),
            'widgetData' => $data,
            'isAdmin' => $isAdmin,
            // Para el editor de defaults por rol (solo admin).
            'roleDefaults' => $isAdmin ? $this->allRoleDefaults() : null,
            'roles' => $isAdmin ? collect(UserRole::cases())->map(fn ($r) => ['value' => $r->value, 'label' => $r->label()])->values() : null,
            'filters' => [
                'branch_id' => (int) $branchId ?: null,
                'start_date' => $startDate,
                'end_date' => $endDate,
            ],
            'statuses' => collect(StudyStatus::cases())->map(fn ($s) => ['value' => $s->value, 'label' => $s->label()]),
        ]);
    }

    /**
     * Resuelve los widgets activos: override propio → default de su PUESTO → default del rol.
     *
     * El puesto manda. Antes se resolvía sólo por rol legado y cuatro personas con el
     * mismo perfil veían cuatro tableros distintos; a la Capturista le tocaban CERO widgets y
     * entraba a una pantalla muerta. El rol queda como camino de compatibilidad para quien
     * todavía no tiene perfil asignado.
     */
    private function enabledFor(User $user): array
    {
        if (is_array($user->dashboard_widgets)) {
            return $this->filterValid($user->dashboard_widgets);
        }

        $slug = $user->accessProfile?->slug
            ?? (\Database\Seeders\AccessProfileSeeder::ROLE_TO_PROFILE[$user->role?->value] ?? null);

        if ($slug !== null) {
            $porPuesto = $this->profileDefault($slug);
            if ($porPuesto !== []) {
                return $porPuesto;
            }
        }

        return $this->roleDefault($user->role->value);
    }

    /** Default del puesto: lo que el admin guardó en settings, o el del catálogo. */
    private function profileDefault(string $slug): array
    {
        $saved = Setting::get("dashboard.defaults.profile.{$slug}");
        if ($saved !== null) {
            $arr = is_array($saved) ? $saved : (json_decode($saved, true) ?: []);

            return $this->filterValid($arr);
        }

        return DashboardWidgets::defaultForProfile($slug);
    }

    /** Default del rol: lo que el admin guardó en settings, o el del catálogo. */
    private function roleDefault(int $roleValue): array
    {
        $saved = Setting::get("dashboard.defaults.{$roleValue}");
        if ($saved !== null) {
            $arr = is_array($saved) ? $saved : (json_decode($saved, true) ?: []);
            return $this->filterValid($arr);
        }
        return DashboardWidgets::defaultForRole($roleValue);
    }

    private function allRoleDefaults(): array
    {
        $out = [];
        foreach (UserRole::cases() as $role) {
            $out[$role->value] = $this->roleDefault($role->value);
        }
        return $out;
    }

    private function filterValid(array $keys): array
    {
        $valid = DashboardWidgets::keys();
        return array_values(array_filter($keys, fn ($k) => in_array($k, $valid, true)));
    }

    /** Guarda la preferencia de widgets del usuario actual (lista de keys). */
    public function saveWidgets(Request $request)
    {
        $data = $request->validate(['widgets' => ['present', 'array'], 'widgets.*' => ['string']]);
        $user = User::find(Auth::id());
        $user->dashboard_widgets = $this->filterValid($data['widgets']);
        $user->save();

        return redirect()->back()->with('success', 'Tu tablero se actualizó.');
    }

    /** Restablece la preferencia del usuario al default de su rol. */
    public function resetWidgets(Request $request)
    {
        $user = User::find(Auth::id());
        $user->dashboard_widgets = null;
        $user->save();

        return redirect()->back()->with('success', 'Tablero restablecido al default de tu rol.');
    }

    /** Admin: guarda el default de un rol. */
    public function saveRoleDefaults(Request $request)
    {
        // B3 (revisión 2026-11-23): era `role !== ADMIN`; con perfil manda el perfil.
        abort_unless(Auth::user()?->can('es-admin'), 403);
        // D2 (revisión 2026-11-25): el tablero por rol lo heredan las cuentas reales de ese rol.
        if ($bloqueo = \App\Support\DemoOutbound::bloqueoDeConfiguracion($request->user(), 'el tablero por rol')) {
            return redirect()->back()->withErrors(['widgets' => $bloqueo]);
        }
        $data = $request->validate([
            'role' => ['required', 'integer'],
            'widgets' => ['present', 'array'],
            'widgets.*' => ['string'],
        ]);
        Setting::set("dashboard.defaults.{$data['role']}", $this->filterValid($data['widgets']));

        return redirect()->back()->with('success', 'Default del rol actualizado.');
    }
}
