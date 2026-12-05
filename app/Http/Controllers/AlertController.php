<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Models\Alert;
use App\Models\AlertRead;
use App\Models\AuditLog;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Motor de alertas: alertas manuales entre usuarios (a un usuario, a un rol o a
 * todos) con registro de lectura por usuario. La campana de la topbar consume
 * index() como JSON.
 */
class AlertController extends Controller
{
    /** Alertas del usuario autenticado (últimas 50) + catálogos para crear nuevas. */
    public function index(Request $request)
    {
        $user = Auth::user();

        $readIds = AlertRead::where('user_id', $user->id)->pluck('alert_id');
        $alerts = Alert::forUser($user)->with('creator:id,name')
            ->orderByDesc('created_at')->limit(50)->get()
            ->map(fn ($a) => [
                'id' => $a->id,
                'title' => $a->title,
                'message' => $a->message,
                'severity' => $a->severity,
                'kind' => $a->kind,
                'creator' => $a->creator?->name,
                'created_at' => $a->created_at->toIso8601String(),
                'read' => $readIds->contains($a->id),
            ]);

        return response()->json([
            'alerts' => $alerts,
            'unread' => $alerts->where('read', false)->count(),
            'users' => User::where('active', true)->orderBy('name')->get(['id', 'name']),
            'roles' => collect(UserRole::cases())->map(fn ($r) => ['value' => $r->value, 'label' => $r->label()])->values(),
            'severities' => Alert::SEVERITIES,
            // B5: la campana ofrece «Para: todos» solo a quien puede difundir.
            'can_broadcast' => self::puedeDifundir($user),
        ]);
    }

    /**
     * ¿Puede mandar una alerta a TODOS o a un puesto entero? (B5, revisión de seguridad 2026-11-23).
     * Antes cualquier sesión, incluida una cuenta de demostración, pintaba una alerta «crítica» en
     * la campana de todo el hospital. Difundir es de administración: el perfil administrador o
     * quien gestiona al personal. A una persona concreta le sigue escribiendo cualquiera.
     */
    private static function puedeDifundir(User $user): bool
    {
        return \Illuminate\Support\Facades\Gate::forUser($user)->any(['es-admin', 'gestionar-personal']);
    }

    /** Crear alerta manual (a un usuario, a un rol o a todos). */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'message' => 'nullable|string|max:2000',
            'severity' => 'required|in:' . implode(',', array_keys(Alert::SEVERITIES)),
            'target_user_id' => ['nullable', \Illuminate\Validation\Rule::exists('users', 'id')->where('active', true)],
            'target_role' => ['nullable', 'integer', \Illuminate\Validation\Rule::in(array_map(fn (UserRole $r) => $r->value, UserRole::cases()))],
            'expires_at' => 'nullable|date',
        ]);

        // A todos (sin destinatario) o a un puesto entero: solo quien puede difundir (B5).
        $difusion = empty($validated['target_user_id']) || isset($validated['target_role']);
        if ($difusion && ! self::puedeDifundir($request->user())) {
            return response()->json([
                'error' => 'Solo administración envía alertas a todos o a un puesto. Elija a la persona a quien va dirigida.',
            ], 403);
        }

        $alert = Alert::create([
            ...$validated,
            'created_by' => Auth::id(),
            'kind' => 'manual',
        ]);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'ALERT_CREATE',
            'description' => "Alerta '{$alert->title}' ({$alert->severity}) creada",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return response()->json(['ok' => true]);
    }

    /** Marcar una alerta (o todas) como leídas por el usuario actual. */
    public function markRead(Request $request)
    {
        $validated = $request->validate(['alert_id' => 'nullable|exists:alerts,id']);
        $user = Auth::user();

        $ids = $validated['alert_id'] ?? null
            ? [(int) $validated['alert_id']]
            : Alert::forUser($user)->pluck('id')->all();

        foreach ($ids as $id) {
            AlertRead::firstOrCreate(['alert_id' => $id, 'user_id' => $user->id], ['read_at' => Carbon::now()]);
        }

        return response()->json(['ok' => true]);
    }
}
