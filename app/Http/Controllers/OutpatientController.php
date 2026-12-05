<?php

namespace App\Http\Controllers;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\Appointment;
use App\Models\AppointmentType;
use App\Models\AuditLog;
use App\Models\ConsultingRoom;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Study;
use App\Models\StudyType;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

/**
 * CONSULTA EXTERNA: agenda del día por consultorio con el ciclo completo de la
 * cita (tipo, estado, hora de llegada, tiempo de espera,
 * colectivo, observaciones). "Pasar a consulta" convierte la cita en episodio
 * (Study, servicio de la modalidad CON) reusando expediente/notas/recetas/cobro.
 * Escrituras de PHI → audit_log. Impresos: comprobante CIT- y hoja del día.
 *
 * M1 (22-ago-2026): ésta es la AGENDA ESTÁNDAR del hospital. Solo ofrece y solo
 * acepta servicios de CONSULTORIO (`study_types.is_qx = false`); lo quirúrgico
 * se programa en AgendaQX. El rechazo es del servidor, no del <select>.
 */
class OutpatientController extends Controller
{
    public function index(Request $request)
    {
        $date = $request->date('date') ?? today();

        $appointments = $this->dayAppointments($date, $request->user());

        return Inertia::render('Outpatient', [
            'date' => $date->toDateString(),
            'appointments' => $appointments,
            'statusCatalog' => Appointment::STATUSES,
            'rooms' => ConsultingRoom::query()
                ->when($this->unidad($request->user()), fn ($q, $b) => $b === -1
                    ? $q->whereRaw('1 = 0')
                    : $q->where(fn ($w) => $w->where('branch_id', $b)->orWhereNull('branch_id')))
                ->orderBy('sort_order')->orderBy('name')->get(),
            'types' => AppointmentType::orderBy('sort_order')->orderBy('name')->get(),
            // M1: solo servicios de consultorio. Lo QX ni aparece aquí ni se acepta.
            'services' => StudyType::where('active', true)->consultorio()
                ->orderBy('name')->get(['id', 'name']),
            'payers' => Payer::orderBy('name')->get(['id', 'name']),
            'doctors' => User::whereIn('role', [UserRole::MEDICO, UserRole::DOCTOR, UserRole::DOCTOR_EXTERNO])
                ->orderBy('name')->get(['id', 'name']),
            // M1: los RECIENTES que PatientPicker muestra al abrir, sin teclear nada.
            // A partir del 2º carácter el componente consulta /patients/autocomplete,
            // así que acotar aquí a 50 no esconde a nadie.
            'patients' => $this->recentPatients(),
            'kpis' => [
                'hoy' => $appointments->count(),
                'espera' => $appointments->where('status', 'espera')->count(),
                'consulta' => $appointments->where('status', 'consulta')->count(),
                'atendidas' => $appointments->where('status', 'atendida')->count(),
                'no_acudio' => $appointments->where('status', 'no_acudio')->count(),
            ],
            'successMessage' => session('success'),
        ]);
    }

    /**
     * Pacientes recientes para PatientPicker: el listado que se ve AL ABRIR el
     * modal, sin teclear. Mismo contrato que AgendaQX (`label`, `full_name`).
     */
    private function recentPatients()
    {
        return Patient::orderBy('created_at', 'desc')->limit(50)->get()
            ->map(fn (Patient $p) => [
                'id' => $p->id,
                'full_name' => $p->fullName,
                'fullName' => $p->fullName,
                'age' => $p->age,
                'birth_date' => $p->birth_date?->toDateString(),
                'phone_primary' => $p->phone_primary,
                'label' => "{$p->fullName} (".($p->phone_primary ?: 'Sin teléfono').')',
            ]);
    }

    /** Unidad a la que queda casado el usuario (null = ve todas). Fuente única: `scopedBranch()`. */
    private function unidad(User $user): ?int
    {
        return $user->scopedBranch(null);
    }

    /**
     * M8 (revisión 2026-11-23): qué citas alcanza el usuario. Antes, todas las del hospital.
     *  · UNIDAD: la de la cita; si la cita no la trae (las de este módulo nacían sin ella), la
     *    de su consultorio. Una cita sin unidad por ningún lado (dato viejo) no se puede atribuir
     *    a nadie y sigue a la vista de quien entra al módulo.
     *  · MÉDICO: el que solo alcanza sus procedimientos (`StudyPolicy::onlyAssigned`) ve las
     *    citas que atiende y las que aún no tienen médico; no las de otro médico. Las citas de
     *    Agendas se apartan por consultorio y llegan sin médico con cuenta (`doctor_id` es del
     *    catálogo, sin usuario): esconderlas dejaría al médico sin su consulta del día.
     */
    private function alcance($query, User $user)
    {
        $b = $this->unidad($user);
        if ($b === -1) {
            return $query->whereRaw('1 = 0'); // sin unidad asignada = sin alcance
        }
        if ($b) {
            $query->where(function ($w) use ($b) {
                $w->where('branch_id', $b)
                    ->orWhere(function ($n) use ($b) {
                        $n->whereNull('branch_id')->where(function ($r) use ($b) {
                            $r->whereNull('consulting_room_id')
                                ->orWhereHas('consultingRoom', fn ($c) => $c->where(fn ($x) => $x->where('branch_id', $b)->orWhereNull('branch_id')));
                        });
                    });
            });
        }
        if (\App\Policies\StudyPolicy::onlyAssigned($user)) {
            $query->where(fn ($w) => $w->where('attending_id', $user->id)->orWhereNull('attending_id'));
        }

        return $query;
    }

    /** M8: el mismo criterio que `alcance()`, para el acceso por número de cita. */
    private function autorizar(Request $request, Appointment $appointment): void
    {
        $user = $request->user();
        $unidadCita = $appointment->branch_id ?? $appointment->consultingRoom?->branch_id;
        $b = $this->unidad($user);

        abort_if($b === -1 || ($b && $unidadCita !== null && (int) $unidadCita !== (int) $b), 403);
        abort_if(\App\Policies\StudyPolicy::onlyAssigned($user)
            && $appointment->attending_id !== null && (int) $appointment->attending_id !== (int) $user->id, 403);
    }

    private function dayAppointments(\Carbon\CarbonInterface $date, User $user)
    {
        return $this->alcance(Appointment::query(), $user)->with([
            'patient:id,first_name,paternal_last_name,maternal_last_name',
            'consultingRoom:id,name,specialty', 'appointmentType:id,name',
            'studyType:id,name', 'attending:id,name', 'payer:id,name', 'doctor:id,name',
        ])
            ->whereDate('scheduled_at', $date)
            ->orderBy('scheduled_at')
            ->get()
            ->map(fn (Appointment $a) => [
                'id' => $a->id,
                'folio' => $a->folio,
                // Una cita de Agendas puede apartar horario solo con nombre de contacto.
                'patient_name' => $a->patient?->full_name ?? $a->contact_name,
                'room' => $a->consultingRoom?->name,
                'specialty' => $a->consultingRoom?->specialty,
                'type' => $a->appointmentType?->name,
                'service' => $a->studyType?->name,
                'doctor' => $a->attending?->name ?? $a->doctor?->name,
                'payer' => $a->payer?->name,
                'status' => $a->status,
                'status_label' => $a->status_label,
                'scheduled_at' => $a->scheduled_at->format('H:i'),
                'arrived_at' => $a->arrived_at?->format('H:i'),
                'wait_minutes' => $a->wait_minutes,
                'study_id' => $a->study_id,
                'reason' => $a->reason,
                'observations' => $a->observations,
                'cancel_reason' => $a->cancel_reason,
            ]);
    }

    /**
     * M1 · La compuerta de la agenda estándar, del lado del SERVIDOR.
     *
     * Filtrar el <select> no basta: un POST directo (o un formulario viejo en
     * caché) podía colar una abdominoplastia en el consultorio 101. Si el
     * servicio es quirúrgico, el mensaje dice a dónde va — no solo que no va aquí.
     *
     * @return array<int, mixed> reglas de validación de `study_type_id`
     */
    private function consultorioServiceRule(): array
    {
        return ['nullable', 'integer', 'exists:study_types,id', function ($attribute, $value, $fail) {
            $service = StudyType::find($value);
            if ($service && $service->is_qx) {
                $fail("El servicio «{$service->name}» es quirúrgico: se programa en AgendaQX (/agenda-qx), no en consulta externa.");
            }
        }];
    }

    /** Nueva cita. */
    public function store(Request $request)
    {
        $data = $request->validate([
            'patient_id' => 'required|integer|exists:patients,id',
            'consulting_room_id' => 'required|integer|exists:consulting_rooms,id',
            'appointment_type_id' => 'required|integer|exists:appointment_types,id',
            'study_type_id' => $this->consultorioServiceRule(),
            'attending_id' => 'nullable|integer|exists:users,id',
            'payer_id' => 'nullable|integer|exists:payers,id',
            'scheduled_at' => 'required|date',
            'duration_min' => 'nullable|integer|min:5|max:240',
            'reason' => 'nullable|string|max:500',
            'observations' => 'nullable|string|max:1000',
        ]);

        $appointment = Appointment::create($data + [
            // M8: la cita nace en la unidad de su consultorio (o, si el consultorio no la
            // tiene, en la de quien agenda), para que el alcance por unidad la encuentre.
            'branch_id' => ConsultingRoom::find($data['consulting_room_id'])?->branch_id ?? $request->user()->branch_id,
            'status' => 'programada',
            'duration_min' => $data['duration_min']
                ?? AppointmentType::find($data['appointment_type_id'])?->duration_min ?? 30,
            'created_by' => Auth::id(),
        ]);

        $this->audit($request, $appointment, 'APPOINTMENT_NEW', "Cita {$appointment->folio} agendada");

        return redirect()->back()->with('success', "Cita {$appointment->folio} agendada.");
    }

    /** Reagendar / editar mientras la cita no haya iniciado. */
    public function update(Request $request, Appointment $appointment)
    {
        $this->autorizar($request, $appointment);
        if (! in_array($appointment->status, ['programada', 'confirmada'], true)) {
            return redirect()->back()->withErrors(['status' => 'Solo se puede reagendar una cita que no ha iniciado.']);
        }

        $data = $request->validate([
            'consulting_room_id' => 'sometimes|integer|exists:consulting_rooms,id',
            'appointment_type_id' => 'sometimes|integer|exists:appointment_types,id',
            'study_type_id' => $this->consultorioServiceRule(),
            'attending_id' => 'nullable|integer|exists:users,id',
            'payer_id' => 'nullable|integer|exists:payers,id',
            'scheduled_at' => 'sometimes|date',
            'duration_min' => 'nullable|integer|min:5|max:240',
            'reason' => 'nullable|string|max:500',
            'observations' => 'nullable|string|max:1000',
        ]);

        $appointment->update($data);
        $this->audit($request, $appointment, 'APPOINTMENT_EDIT', "Cita {$appointment->folio} reagendada/editada");

        return redirect()->back()->with('success', "Cita {$appointment->folio} actualizada.");
    }

    /**
     * Transiciones del ciclo: confirmar / llegada / iniciar (crea el episodio) /
     * terminar / no_acudio / cancelar.
     */
    public function action(Request $request, Appointment $appointment)
    {
        $this->autorizar($request, $appointment);
        $data = $request->validate([
            'action' => 'required|in:confirmar,llegada,iniciar,terminar,no_acudio,cancelar',
            'reason' => 'nullable|string|max:255',
        ]);

        $ok = match ($data['action']) {
            'confirmar' => $this->transition($appointment, ['programada'], ['status' => 'confirmada']),
            'llegada' => $this->transition($appointment, ['programada', 'confirmada'], ['status' => 'espera', 'arrived_at' => now()]),
            'iniciar' => $this->start($appointment),
            'terminar' => $this->transition($appointment, ['consulta'], ['status' => 'atendida', 'finished_at' => now()]),
            'no_acudio' => $this->transition($appointment, ['programada', 'confirmada', 'espera'], ['status' => 'no_acudio']),
            'cancelar' => $this->transition($appointment, ['programada', 'confirmada', 'espera'], ['status' => 'cancelada', 'cancel_reason' => $data['reason'] ?? null]),
        };

        if (! $ok) {
            return redirect()->back()->withErrors(['action' => "La cita está «{$appointment->status_label}»: esa transición no aplica."]);
        }

        $appointment->refresh();
        $this->audit($request, $appointment, 'APPOINTMENT_'.strtoupper($data['action']), "Cita {$appointment->folio} → {$appointment->status_label}");

        return redirect()->back()->with('success', "Cita {$appointment->folio}: {$appointment->status_label}.");
    }

    private function transition(Appointment $appointment, array $from, array $set): bool
    {
        if (! in_array($appointment->status, $from, true)) {
            return false;
        }
        $appointment->update($set);

        return true;
    }

    /**
     * Pasar a consulta: inicia atención y crea el episodio (Study) si no existe.
     *
     * Médico responsable (revisión 2026-11-25): el episodio nacía sin `radiologist_id`, y la
     * bandeja de Procedimientos de un médico de planta solo trae SUS asignados
     * (`StudyPolicy::onlyAssigned`): quien pasaba a consulta no encontraba la consulta. Ahora
     * responde el médico tratante de la cita (`attending_id`) y, si la cita no lo trae, el
     * médico de planta que la pasa a consulta. Si la pasa la recepción y la cita no trae médico,
     * se queda sin asignar, igual que antes (ninguno es honestamente el responsable).
     */
    private function start(Appointment $appointment): bool
    {
        if (! in_array($appointment->status, ['espera', 'programada', 'confirmada'], true)) {
            return false;
        }

        DB::transaction(function () use ($appointment) {
            $set = [
                'status' => 'consulta',
                'started_at' => now(),
                // Llegada implícita si recepción no la registró (walk-in directo).
                'arrived_at' => $appointment->arrived_at ?? now(),
            ];

            if (! $appointment->study_id) {
                $study = Study::create([
                    'patient_id' => $appointment->patient_id,
                    // M8: el episodio nace en la unidad de la cita (antes, siempre en la primera
                    // unidad de la tabla, fuera del alcance de la recepción de otra unidad).
                    'branch_id' => $appointment->branch_id ?? $appointment->consultingRoom?->branch_id
                        ?? Auth::user()?->branch_id ?? \App\Models\Branch::first()?->id,
                    'payer_id' => $appointment->payer_id
                        ?? Payer::where('name', 'Público en General')->first()?->id,
                    'study_date' => now(),
                    'radiologist_id' => $appointment->attending_id
                        ?? (Auth::user() && \App\Policies\StudyPolicy::onlyAssigned(Auth::user()) ? Auth::id() : null),
                    'status' => StudyStatus::EN_PROCESO,
                    'notes' => 'Consulta externa — '.($appointment->reason ?: 'sin motivo registrado')
                        .' ('.$appointment->consultingRoom?->name.')',
                ]);
                // M1: el servicio elegido al agendar manda. Solo si la cita es
                // anterior a la columna (o vino sin servicio) se cae al viejo
                // camino por nombre, que adivinaba y por eso se está retirando.
                $service = $appointment->studyType
                    ?? StudyType::where('name', $appointment->appointmentType?->name === 'Primera vez'
                        ? 'Consulta externa primera vez' : 'Consulta externa subsecuente')->first()
                    ?? StudyType::where('name', 'like', 'Consulta externa%')->first();
                if ($service) {
                    $study->studyTypes()->syncWithoutDetaching([$service->id]);
                }
                $set['study_id'] = $study->id;
            }

            $appointment->update($set);
        });

        return true;
    }

    /** Catálogo: consultorios. */
    public function storeRoom(Request $request)
    {
        $data = $this->validateRoom($request);
        $room = ConsultingRoom::create($data);

        return redirect()->back()->with('success', "Consultorio «{$room->name}» agregado.");
    }

    public function updateRoom(Request $request, ConsultingRoom $consultingRoom)
    {
        $consultingRoom->update($this->validateRoom($request, $consultingRoom->id));

        return redirect()->back()->with('success', "Consultorio «{$consultingRoom->name}» actualizado.");
    }

    private function validateRoom(Request $request, ?int $ignoreId = null): array
    {
        return $request->validate([
            'name' => 'required|string|max:80|unique:consulting_rooms,name'.($ignoreId ? ",{$ignoreId}" : ''),
            'specialty' => 'nullable|string|max:120',
            'sort_order' => 'nullable|integer|min:0|max:65535',
            'active' => 'boolean',
        ]);
    }

    /** Catálogo: tipos de cita. */
    public function storeType(Request $request)
    {
        $data = $this->validateType($request);
        $type = AppointmentType::create($data);

        return redirect()->back()->with('success', "Tipo de cita «{$type->name}» agregado.");
    }

    public function updateType(Request $request, AppointmentType $appointmentType)
    {
        $appointmentType->update($this->validateType($request, $appointmentType->id));

        return redirect()->back()->with('success', "Tipo de cita «{$appointmentType->name}» actualizado.");
    }

    private function validateType(Request $request, ?int $ignoreId = null): array
    {
        return $request->validate([
            'name' => 'required|string|max:80|unique:appointment_types,name'.($ignoreId ? ",{$ignoreId}" : ''),
            'duration_min' => 'nullable|integer|min:5|max:240',
            'sort_order' => 'nullable|integer|min:0|max:65535',
            'active' => 'boolean',
        ]);
    }

    /** Impreso: comprobante de cita (folio CIT-). */
    public function print(Request $request, Appointment $appointment)
    {
        $this->autorizar($request, $appointment);
        $appointment->load(['patient', 'consultingRoom', 'appointmentType', 'attending', 'payer']);

        return view('print.appointment', ['appointment' => $appointment]);
    }

    /** Impreso: hoja del día por consultorio. */
    public function dayPrint(Request $request)
    {
        $date = $request->date('date') ?? today();

        return view('print.outpatient-day', [
            'date' => $date,
            'appointments' => $this->dayAppointments($date, $request->user()),
            'printedAt' => now(),
        ]);
    }

    private function audit(Request $request, Appointment $appointment, string $action, string $description): void
    {
        AuditLog::create([
            'user_id' => Auth::id(),
            'patient_id' => $appointment->patient_id,
            'study_id' => $appointment->study_id,
            'action' => $action,
            'description' => $description,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
    }
}
