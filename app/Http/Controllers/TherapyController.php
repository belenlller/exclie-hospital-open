<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Study;
use App\Models\TherapySession;
use App\Models\TherapyType;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

/**
 * TERAPIAS DE REHABILITACIÓN — captura dentro de PROCEDIMIENTOS (SPEC §3).
 *
 * DECISIONES DE PRODUCTO (2026-08-28) QUE ESTE CONTROLADOR MATERIALIZA:
 *
 *  1. La terapia va DENTRO del tab de Procedimientos, no en un módulo aparte. Por eso todo
 *     cuelga de `/studies/{study}/therapies` y usa el mismo gate `ver-interpretaciones` +
 *     `StudyPolicy` que el resto de la estación: quien no alcanza el procedimiento tampoco
 *     alcanza sus terapias, ni escribiendo la URL.
 *  2. EL MÉDICO LA VE. No se le inventa un gate propio: es parte de su vista clínica normal.
 *  3. El «consultorio de un médico» NO es un rol nuevo — es un MÉDICO. No hay aquí ni un
 *     tenant separado ni un scope especial: el médico no ve finanzas ni administración
 *     porque NINGÚN médico las ve, y eso ya lo resuelven los gates existentes.
 *  4. La paciente de rehabilitación es la MISMA paciente de la clínica: la sesión se liga al
 *     expediente existente (`study_id` + `patient_id` tomados del procedimiento, nunca del
 *     request — un `patient_id` que viniera del cliente permitiría colgar la sesión de otra
 *     paciente).
 *
 * Acceso a PHI auditado, igual que los demás documentos del procedimiento.
 */
class TherapyController extends Controller
{
    /** Sesiones del procedimiento + catálogo vigente (JSON para la estación). */
    public function index(Study $study): JsonResponse
    {
        Gate::authorize('view', $study);

        return response()->json([
            'sessions' => $study->therapySessions()
                ->with(['therapyType:id,name', 'therapist:id,name'])
                ->get()
                ->map(fn (TherapySession $s) => $this->row($s))
                ->values(),
            // El catálogo viaja junto: la pestaña necesita el `<select>` y el tipo activo
            // puede cambiar sin recargar la página completa.
            'types' => TherapyType::active()->orderBy('sort')->orderBy('name')
                ->get(['id', 'name', 'default_minutes']),
        ]);
    }

    /**
     * Registra una sesión. `patient_id` NO se acepta del cliente: se toma del procedimiento.
     *
     * `session_number` se autonumera cuando no viene: es lo que el consultorio espera
     * («sesión 3 de rehabilitación») y teclearlo a mano se desincroniza al primer descuido.
     */
    public function store(Request $request, Study $study)
    {
        Gate::authorize('view', $study);

        $data = $request->validate([
            'therapy_type_id' => 'required|exists:therapy_types,id',
            'scheduled_at' => 'required|date',
            'session_number' => 'nullable|integer|min:1|max:999',
            'notes' => 'nullable|string|max:2000',
            'therapist_user_id' => 'nullable|exists:users,id',
            // La asistencia puede marcarse al capturar (la sesión que ya se dio) o después
            // desde la agenda (la que estaba citada).
            'attended' => 'nullable|boolean',
        ]);

        $number = $data['session_number']
            ?? ((int) TherapySession::where('study_id', $study->id)->max('session_number') + 1);

        $session = TherapySession::create([
            'study_id' => $study->id,
            'patient_id' => $study->patient_id,
            'therapy_type_id' => $data['therapy_type_id'],
            'session_number' => $number,
            'scheduled_at' => Carbon::parse($data['scheduled_at']),
            'attended_at' => $request->boolean('attended') ? now() : null,
            'notes' => $data['notes'] ?? null,
            'therapist_user_id' => $data['therapist_user_id'] ?? Auth::id(),
            'created_by' => Auth::id(),
        ]);

        $this->audit('THERAPY_SESSION_CREATE', $study, $session);

        return redirect()->back()->with('success', "Sesión de terapia #{$number} registrada.");
    }

    /**
     * Marca (o desmarca) la ASISTENCIA de una sesión citada.
     *
     * Es el gesto que alimenta el reporte semanal: sin él, «cuántas asistieron» sería
     * «cuántas estaban citadas», que es otro número.
     */
    public function attend(Request $request, TherapySession $therapySession)
    {
        $study = $therapySession->study;
        Gate::authorize('view', $study);

        $attended = $request->boolean('attended', true);
        $therapySession->update(['attended_at' => $attended ? now() : null]);

        $this->audit('THERAPY_SESSION_ATTEND', $study, $therapySession);

        return redirect()->back()->with(
            'success',
            $attended ? 'Asistencia registrada.' : 'Asistencia retirada de la sesión.'
        );
    }

    /** Corrige la nota / el tipo / la fecha de una sesión ya capturada. */
    public function update(Request $request, TherapySession $therapySession)
    {
        $study = $therapySession->study;
        Gate::authorize('view', $study);

        $data = $request->validate([
            'therapy_type_id' => 'required|exists:therapy_types,id',
            'scheduled_at' => 'required|date',
            'notes' => 'nullable|string|max:2000',
            'therapist_user_id' => 'nullable|exists:users,id',
        ]);

        $therapySession->update([
            'therapy_type_id' => $data['therapy_type_id'],
            'scheduled_at' => Carbon::parse($data['scheduled_at']),
            'notes' => $data['notes'] ?? null,
            'therapist_user_id' => $data['therapist_user_id'] ?? $therapySession->therapist_user_id,
        ]);

        $this->audit('THERAPY_SESSION_UPDATE', $study, $therapySession);

        return redirect()->back()->with('success', 'Sesión de terapia actualizada.');
    }

    public function destroy(TherapySession $therapySession)
    {
        $study = $therapySession->study;
        Gate::authorize('view', $study);

        $this->audit('THERAPY_SESSION_DELETE', $study, $therapySession);
        $therapySession->delete();

        return redirect()->back()->with('success', 'Sesión de terapia eliminada.');
    }

    /** Fila de la sesión con la HORA YA FORMATEADA en el servidor. */
    private function row(TherapySession $s): array
    {
        return [
            'id' => (int) $s->id,
            'session_number' => (int) $s->session_number,
            'therapy_type_id' => (int) $s->therapy_type_id,
            'therapy' => $s->therapyType?->name ?? '—',
            'date' => $s->scheduled_at?->toDateString(),
            'time' => $s->scheduled_at?->format('H:i'),
            'scheduled_at' => $s->scheduled_at?->format('Y-m-d\TH:i'),
            'attended' => $s->attended_at !== null,
            'attended_at' => $s->attended_at?->format('d/m/Y H:i'),
            'therapist' => $s->therapist?->name ?? '—',
            'notes' => (string) ($s->notes ?? ''),
        ];
    }

    private function audit(string $action, ?Study $study, TherapySession $session): void
    {
        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => $action,
            'patient_id' => $session->patient_id,
            'study_id' => $session->study_id,
            'model_type' => TherapySession::class,
            'model_id' => $session->id,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }
}
