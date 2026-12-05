<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\ClinicalNote;
use App\Models\ConsultingRoom;
use App\Models\Interconsultation;
use App\Models\Study;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;

/**
 * INTERCONSULTAS: bandeja transversal (urgencias/hospitalización/consulta
 * comparten el troncal Study, así que una sola bandeja cubre todo el hospital).
 * Ciclo: solicitada → en_atencion → respondida | cancelada. La respuesta se
 * sella como ClinicalNote tipo 'interconsulta' FINALIZADA (NOM-004: nota
 * firmada e inmutable; corregirla = nueva versión desde el folio). Escrituras
 * → audit_log. Impreso ITC- con solicitud y respuesta.
 */
class InterconsultController extends Controller
{
    /** Especialidades sugeridas además de las de consultorios (white label: solo sugerencias). */
    private const BASE_SPECIALTIES = [
        'Medicina Interna', 'Cardiología', 'Cirugía General', 'Anestesiología',
        'Nefrología', 'Neurología', 'Endocrinología', 'Psiquiatría', 'Nutrición clínica',
        'Infectología', 'Geriatría', 'Hematología',
    ];

    public function index(Request $request)
    {
        $filter = $request->string('estado')->toString() ?: 'abiertas';

        $user = $request->user();
        $query = $this->alcance(Interconsultation::with([
            'patient:id,first_name,paternal_last_name,maternal_last_name',
            'requestedBy:id,name', 'assignedTo:id,name', 'responseNote:id,finalized_at',
            'study:id,radiologist_id',
        ]), $user);
        match ($filter) {
            'abiertas' => $query->open(),
            'respondidas' => $query->where('status', 'respondida'),
            'canceladas' => $query->where('status', 'cancelada'),
            default => null,
        };

        $items = $query->orderByRaw("CASE WHEN priority = 'urgente' AND status IN ('solicitada','en_atencion') THEN 0 ELSE 1 END")
            ->orderByDesc('requested_at')->limit(200)->get()
            ->map(fn (Interconsultation $ic) => [
                // M8: ¿esta cuenta puede atenderla o responderla? (misma regla que `autorizar`).
                'can_take' => self::puedeTomar($user, $ic),
                'can_cancel' => self::puedeCancelar($user, $ic),
                'id' => $ic->id,
                'folio' => $ic->folio,
                'patient_name' => $ic->patient?->full_name,
                'study_id' => $ic->study_id,
                'specialty' => $ic->specialty,
                'priority' => $ic->priority,
                'priority_label' => $ic->priority_label,
                'status' => $ic->status,
                'status_label' => $ic->status_label,
                'reason' => $ic->reason,
                'summary' => $ic->summary,
                'requested_by' => $ic->requestedBy?->name,
                'assigned_to' => $ic->assignedTo?->name,
                'requested_at' => $ic->requested_at?->format('d/m/Y H:i'),
                'responded_at' => $ic->responded_at?->format('d/m/Y H:i'),
                'elapsed_hours' => $ic->elapsed_hours,
                'cancel_reason' => $ic->cancel_reason,
                'has_note' => (bool) $ic->response_note_id,
            ]);

        $specialties = ConsultingRoom::active()->whereNotNull('specialty')->pluck('specialty')
            ->merge(self::BASE_SPECIALTIES)->unique()->sort()->values();

        return Inertia::render('Interconsults', [
            'items' => $items,
            'filter' => $filter,
            'statusCatalog' => Interconsultation::STATUSES,
            'priorityCatalog' => Interconsultation::PRIORITIES,
            'specialties' => $specialties,
            'doctors' => User::whereIn('role', [UserRole::MEDICO, UserRole::DOCTOR, UserRole::DOCTOR_EXTERNO])
                ->orderBy('name')->get(['id', 'name']),
            // M8: solo episodios que el usuario alcanza (unidad y, para el médico, los suyos):
            // la lista lleva nombre del paciente y es la puerta para pedir la interconsulta.
            'episodes' => \App\Policies\StudyPolicy::constrain(Study::query(), $user)
                ->with('patient:id,first_name,paternal_last_name,maternal_last_name')
                ->whereNotNull('patient_id')->orderByDesc('study_date')->limit(80)
                ->get(['id', 'patient_id', 'study_date'])
                ->map(fn (Study $s) => [
                    'id' => $s->id,
                    'label' => "#{$s->id} — " . ($s->patient?->full_name ?? '¿?')
                        . ' · ' . optional($s->study_date)->format('d/m/Y'),
                ]),
            'kpis' => [
                'abiertas' => $this->alcance(Interconsultation::open(), $user)->count(),
                'urgentes' => $this->alcance(Interconsultation::open(), $user)->where('priority', 'urgente')->count(),
                'en_atencion' => $this->alcance(Interconsultation::where('status', 'en_atencion'), $user)->count(),
                'respondidas_hoy' => $this->alcance(Interconsultation::where('status', 'respondida'), $user)
                    ->whereDate('responded_at', today())->count(),
            ],
            'successMessage' => session('success'),
        ]);
    }

    /** Nueva solicitud de interconsulta sobre un episodio. */
    public function store(Request $request)
    {
        $data = $request->validate([
            'study_id' => 'required|integer|exists:studies,id',
            'specialty' => 'required|string|max:120',
            'priority' => 'required|in:ordinaria,urgente',
            'reason' => 'required|string|max:500',
            'summary' => 'nullable|string|max:2000',
            'assigned_to' => 'nullable|integer|exists:users,id',
        ]);

        $study = Study::findOrFail($data['study_id']);
        // M8: se pide interconsulta sobre un episodio que uno alcanza (StudyPolicy).
        \Illuminate\Support\Facades\Gate::authorize('view', $study);
        $ic = Interconsultation::create($data + [
            'patient_id' => $study->patient_id,
            'status' => ! empty($data['assigned_to']) ? 'en_atencion' : 'solicitada',
            'attended_at' => ! empty($data['assigned_to']) ? now() : null,
            'requested_by' => Auth::id(),
            'requested_at' => now(),
        ]);

        $this->audit($request, $ic, 'INTERCONSULT_NEW', "Interconsulta {$ic->folio} a {$ic->specialty} solicitada");

        return redirect()->back()->with('success', "Interconsulta {$ic->folio} a {$ic->specialty} solicitada.");
    }

    /** Tomar la interconsulta (el interconsultante se la asigna). */
    public function attend(Request $request, Interconsultation $interconsultation)
    {
        $this->autorizar($request, $interconsultation, tomar: true);
        if (! in_array($interconsultation->status, ['solicitada', 'en_atencion'], true)) {
            return redirect()->back()->withErrors(['status' => 'Esta interconsulta ya no está abierta.']);
        }

        $interconsultation->update([
            'status' => 'en_atencion',
            'assigned_to' => Auth::id(),
            'attended_at' => $interconsultation->attended_at ?? now(),
        ]);

        $this->audit($request, $interconsultation, 'INTERCONSULT_ATTEND', "Interconsulta {$interconsultation->folio} en atención");

        return redirect()->back()->with('success', "Interconsulta {$interconsultation->folio} en atención.");
    }

    /**
     * Responder: sella la nota NOM-004 (ClinicalNote tipo 'interconsulta',
     * finalizada e inmutable) y cierra el ciclo.
     */
    public function respond(Request $request, Interconsultation $interconsultation)
    {
        $this->autorizar($request, $interconsultation, tomar: true);
        if (! in_array($interconsultation->status, ['solicitada', 'en_atencion'], true)) {
            return redirect()->back()->withErrors(['status' => 'Esta interconsulta ya fue respondida o cancelada.']);
        }

        $data = $request->validate([
            'findings' => 'required|string|max:4000',
            'diagnosis' => 'nullable|string|max:1000',
            'recommendations' => 'required|string|max:4000',
        ]);

        DB::transaction(function () use ($interconsultation, $data) {
            $content = "INTERCONSULTA {$interconsultation->folio} — {$interconsultation->specialty}\n"
                . "Motivo de la solicitud: {$interconsultation->reason}\n\n"
                . "HALLAZGOS Y VALORACIÓN:\n{$data['findings']}\n\n"
                . (filled($data['diagnosis']) ? "IMPRESIÓN DIAGNÓSTICA:\n{$data['diagnosis']}\n\n" : '')
                . "RECOMENDACIONES / PLAN SUGERIDO:\n{$data['recommendations']}";

            $note = ClinicalNote::create([
                'patient_id' => $interconsultation->patient_id,
                'study_id' => $interconsultation->study_id,
                'user_id' => Auth::id(),
                'type' => 'interconsulta',
                'content' => $content,
                'note_group' => (string) Str::uuid(),
                'is_current' => true,
                'version' => 1,
                // Respuesta firmada: inmutable desde su emisión (corregir = nueva
                // versión desde el folio, mecanismo ya existente).
                'finalized_at' => now(),
                'approved_by' => Auth::id(),
            ]);

            $interconsultation->update([
                'status' => 'respondida',
                'assigned_to' => $interconsultation->assigned_to ?? Auth::id(),
                'attended_at' => $interconsultation->attended_at ?? now(),
                'responded_at' => now(),
                'response_note_id' => $note->id,
            ]);
        });

        $this->audit($request, $interconsultation, 'INTERCONSULT_RESPOND', "Interconsulta {$interconsultation->folio} respondida (nota NOM-004 sellada)");

        return redirect()->back()->with('success', "Interconsulta {$interconsultation->folio} respondida; nota sellada en el expediente.");
    }

    /** Cancelar una solicitud abierta. */
    public function cancel(Request $request, Interconsultation $interconsultation)
    {
        $this->autorizar($request, $interconsultation, cancelar: true);
        if (! in_array($interconsultation->status, ['solicitada', 'en_atencion'], true)) {
            return redirect()->back()->withErrors(['status' => 'Solo se cancela una interconsulta abierta.']);
        }

        $data = $request->validate(['reason' => 'nullable|string|max:255']);
        $interconsultation->update(['status' => 'cancelada', 'cancel_reason' => $data['reason'] ?? null]);

        $this->audit($request, $interconsultation, 'INTERCONSULT_CANCEL', "Interconsulta {$interconsultation->folio} cancelada");

        return redirect()->back()->with('success', "Interconsulta {$interconsultation->folio} cancelada.");
    }

    /** Impreso ITC-: solicitud + respuesta (si existe). */
    public function print(Request $request, Interconsultation $interconsultation)
    {
        $this->autorizar($request, $interconsultation);
        $interconsultation->load(['patient', 'requestedBy', 'assignedTo', 'responseNote.user']);

        return view('print.interconsult', ['ic' => $interconsultation]);
    }

    /**
     * M8 (revisión 2026-11-23): qué interconsultas alcanza el usuario. Antes, las de todo el
     * hospital, con nombre del paciente y motivo.
     *  · UNIDAD: la del episodio (Study) del que cuelga — `study_id` es obligatorio al pedirla.
     *  · MÉDICO que solo alcanza sus procedimientos (`StudyPolicy::onlyAssigned`): las que pidió,
     *    las que tiene asignadas, las de sus pacientes y las abiertas SIN interconsultante (la
     *    fila de la que el especialista toma la suya; si no la viera, nadie la tomaría). No las
     *    que ya atiende otro médico.
     */
    private function alcance($query, \App\Models\User $user)
    {
        if (\App\Policies\StudyPolicy::excluded($user)) {
            return $query->whereRaw('1 = 0');
        }
        if (! $user->seesAllBranches()) {
            $query->whereHas('study', fn ($s) => $s->where('branch_id', $user->branch_id ?? -1));
        }
        if (\App\Policies\StudyPolicy::onlyAssigned($user)) {
            $query->where(fn ($w) => $w->where('requested_by', $user->id)
                ->orWhere('assigned_to', $user->id)
                ->orWhereHas('study', fn ($s) => $s->where('radiologist_id', $user->id))
                ->orWhere(fn ($libre) => $libre->whereNull('assigned_to')->where('status', 'solicitada')));
        }

        return $query;
    }

    /**
     * M8: el mismo criterio que `alcance()` para el acceso por número. Con `tomar` (atender o
     * responder) el médico limitado a lo suyo además no se mete en la que ya atiende otro; con
     * `cancelar`, solo retira la que él pidió o la de su paciente (ver la fila libre no es
     * poder retirarla).
     */
    private function autorizar(Request $request, Interconsultation $ic, bool $tomar = false, bool $cancelar = false): void
    {
        $user = $request->user();
        abort_unless($this->alcance(Interconsultation::whereKey($ic->id), $user)->exists(), 403);

        if ($tomar) {
            abort_unless(self::puedeTomar($user, $ic), 403, 'Esta interconsulta ya la atiende otro médico.');
        }
        if ($cancelar) {
            abort_unless(self::puedeCancelar($user, $ic), 403, 'Solo quien pidió la interconsulta (o el médico del paciente) la cancela.');
        }
    }

    private static function puedeTomar(\App\Models\User $user, Interconsultation $ic): bool
    {
        return ! \App\Policies\StudyPolicy::onlyAssigned($user)
            || $ic->assigned_to === null || (int) $ic->assigned_to === (int) $user->id;
    }

    private static function puedeCancelar(\App\Models\User $user, Interconsultation $ic): bool
    {
        return ! \App\Policies\StudyPolicy::onlyAssigned($user)
            || (int) $ic->requested_by === (int) $user->id
            || ($ic->study && (int) $ic->study->radiologist_id === (int) $user->id);
    }

    private function audit(Request $request, Interconsultation $ic, string $action, string $description): void
    {
        AuditLog::create([
            'user_id' => Auth::id(),
            'patient_id' => $ic->patient_id,
            'study_id' => $ic->study_id,
            'action' => $action,
            'description' => $description,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
    }
}
