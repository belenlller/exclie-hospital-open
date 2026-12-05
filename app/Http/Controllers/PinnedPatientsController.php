<?php

namespace App\Http\Controllers;

use App\Models\Patient;
use App\Models\UserPinnedPatient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * M-006 (2ª parte) — "Seguimientos activos": pacientes fijados por usuario, servidos
 * al atajo del header (pin verde presente en TODAS las pantallas).
 *
 * Seguridad (sin IDOR):
 *  - `index` devuelve SOLO los pines del usuario autenticado y vuelve a pasar cada
 *    paciente por PatientPolicy::view: si el usuario perdió el acceso, su pin deja de
 *    mostrar el nombre en vez de filtrarlo.
 *  - `store` autoriza con PatientPolicy::view → no se fija (ni se filtra así el nombre
 *    de) un paciente que no le corresponde.
 *  - `update`/`destroy` verifican ownership del pin antes de tocarlo.
 *
 * El nivel de color se resuelve AQUÍ, no en Vue, y tolera grafías con/sin acento.
 */
class PinnedPatientsController extends Controller
{
    /** Estado normalizado → token semántico de color (el front lo pinta con su tema). */
    private const LEVELS = [
        'critico' => 'critical',
        'observacion' => 'warning',
        'estable' => 'success',
        'nuevo' => 'info',
    ];

    /** Lista ligera de los pines del usuario, con el color ya resuelto. */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        $pinned = $user->pinnedPatients()
            ->with('patient')
            ->orderBy('sort_order')
            ->orderByDesc('id')
            ->get()
            ->filter(fn (UserPinnedPatient $p) => $p->patient !== null && $user->can('view', $p->patient))
            ->map(fn (UserPinnedPatient $p) => [
                'id' => $p->id,
                'patient_id' => $p->patient_id,
                'name' => $p->patient->full_name,
                'status' => $p->status,
                'level' => $this->levelFor($p->status),
                'reason' => $p->reason,
            ])
            ->values();

        return response()->json([
            'count' => $pinned->count(),
            'patients' => $pinned,
        ]);
    }

    /** Fija un paciente para el usuario actual (idempotente ante duplicado). */
    public function store(Request $request, Patient $patient): RedirectResponse
    {
        // Control a nivel de objeto: solo se fija lo que el usuario puede ver.
        Gate::authorize('view', $patient);

        $data = $request->validate([
            'status' => ['nullable', 'string', 'max:20'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        UserPinnedPatient::firstOrCreate(
            ['user_id' => $request->user()->id, 'patient_id' => $patient->id],
            [
                'status' => $this->normalizeStatus($data['status'] ?? null),
                'reason' => $data['reason'] ?? null,
            ],
        );

        return back()->with('success', 'Paciente agregado a tus seguimientos.');
    }

    /** Cambia nivel/razón de un pin propio. */
    public function update(Request $request, UserPinnedPatient $pinnedPatient): RedirectResponse
    {
        $this->ownOrForbid($request, $pinnedPatient);

        $data = $request->validate([
            'status' => ['nullable', 'string', 'max:20'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $pinnedPatient->update([
            'status' => $this->normalizeStatus($data['status'] ?? $pinnedPatient->status),
            'reason' => array_key_exists('reason', $data) ? $data['reason'] : $pinnedPatient->reason,
        ]);

        return back()->with('success', 'Seguimiento actualizado.');
    }

    /** Quita un pin propio. */
    public function destroy(Request $request, UserPinnedPatient $pinnedPatient): RedirectResponse
    {
        $this->ownOrForbid($request, $pinnedPatient);
        $pinnedPatient->delete();

        return back()->with('success', 'Paciente quitado de tus seguimientos.');
    }

    /** 403 si el pin no es del usuario autenticado (candado anti-IDOR). */
    private function ownOrForbid(Request $request, UserPinnedPatient $pinnedPatient): void
    {
        abort_unless((int) $pinnedPatient->user_id === (int) $request->user()->id, 403);
    }

    /** Normaliza a la lista cerrada, tolerante a acentos y mayúsculas; lo desconocido es «Nuevo». */
    private function normalizeStatus(?string $status): string
    {
        $key = $this->deaccent($status ?? '');
        foreach (UserPinnedPatient::STATUSES as $canonical) {
            if ($this->deaccent($canonical) === $key) {
                return $canonical;
            }
        }

        return 'Nuevo';
    }

    private function levelFor(?string $status): string
    {
        return self::LEVELS[$this->deaccent($status ?? '')] ?? 'info';
    }

    /** Minúsculas sin acentos, para comparar estados con grafías mixtas. */
    private function deaccent(string $value): string
    {
        return strtr(mb_strtolower(trim($value)), [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u',
        ]);
    }
}
