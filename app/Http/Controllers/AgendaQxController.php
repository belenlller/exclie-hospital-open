<?php

namespace App\Http\Controllers;

use App\Models\Anesthesiologist;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Nurse;
use App\Models\OperatingRoom;
use App\Models\Patient;
use App\Models\Payer;
use App\Enums\StudyStatus;
use App\Models\Study;
use App\Models\StudyType;
use App\Models\Surgeon;
use App\Models\Surgery;
use App\Models\SurgicalChecklist;
use App\Services\StudyCostService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * AgendaQX — agenda exclusiva de QUIRÓFANOS. Recicla el patrón de la Agenda radiológica
 * (vista por recurso: una columna por quirófano) pero agenda la entidad `Surgery`, separada
 * de los estudios/citas radiológicas. Gateada por el feature flag `quirofano_enabled`.
 */
class AgendaQxController extends Controller
{
    public function index(Request $request): Response
    {
        // Pacientes RECIENTES: es el listado que PatientPicker muestra AL ABRIR el modal,
        // sin teclear (M1). Desde el 2º carácter el componente va a /patients/autocomplete.
        $patients = Patient::orderBy('created_at', 'desc')
            ->limit(50)
            ->get()
            ->map(fn (Patient $p) => [
                'id' => $p->id,
                'first_name' => $p->first_name,
                'paternal_last_name' => $p->paternal_last_name,
                'maternal_last_name' => $p->maternal_last_name,
                'fullName' => $p->fullName,
                'full_name' => $p->fullName,
                'age' => $p->age,
                'birth_date' => $p->birth_date?->toDateString(),
                'phone_primary' => $p->phone_primary,
                'label' => "{$p->fullName} (".($p->phone_primary ?? 'Sin teléfono').')',
            ]);

        $branches = Branch::all();
        $payers = Payer::where('active', true)->orderBy('name')->get(['id', 'name']);
        // Servicios del catálogo (study_types) para ligar la cirugía → cobro + insumos + interpretación.
        // M1: SOLO los quirúrgicos (`is_qx`). Lo de consultorio se agenda en Consulta Externa.
        $services = StudyType::where('active', true)->quirurgico()->orderBy('name')->get(['id', 'name']);

        // Personal quirúrgico desde los catálogos SEPARADOS (cirujanos / anestesiólogos / enfermería).
        $mapStaff = fn ($s) => ['id' => $s->id, 'name' => $s->name, 'professional_id' => $s->professional_id];
        $surgeons = Surgeon::active()->orderBy('name')->get()->map($mapStaff);
        $anesthesiologists = Anesthesiologist::active()->orderBy('name')->get()->map($mapStaff);
        $nurses = Nurse::active()->orderBy('name')->get()->map($mapStaff);

        // Recursos = quirófanos (una columna por sala en la vista por recurso).
        $rooms = OperatingRoom::active()
            ->orderBy('branch_id')->orderBy('sort_order')->orderBy('name')
            ->get()
            ->map(fn (OperatingRoom $r) => [
                'id' => $r->id,
                'title' => $r->code ?: $r->name,
                'name' => $r->name,
                'branchId' => $r->branch_id,
                'color' => $r->color,
                'status' => $r->status,
                'blockedBy' => \App\Models\Equipment::blockingRoom($r->id)->pluck('name')->values(),
            ]);
        // Equipos fuera de servicio que NO bloquean (aviso en el panel de la agenda).
        $equipmentWarnings = \App\Models\Equipment::with('operatingRoom:id,name')->where('active', true)
            ->where('service_status', 'fuera_de_servicio')->where('critical_for_or', false)->orderBy('name')->get()
            ->map(fn ($e) => ['id' => $e->id, 'name' => $e->name, 'room' => $e->operatingRoom?->name])->values();

        // Unidad efectiva (fuente única): casado a su unidad si no ve todas.
        $selectedBranchId = $request->user()->scopedBranch($request->input('branch_id'));

        // ── AGENDAS (19-oct): consultorios en renta con sus médicos + agenda elegida ─────────
        $consultingRooms = \App\Models\ConsultingRoom::active()
            ->with(['doctors' => fn ($q) => $q->where('active', true)->where('has_office', true)->orderBy('name')])
            ->orderBy('sort_order')->orderBy('name')->get()
            ->map(fn ($c) => [
                'id' => $c->id, 'name' => $c->name, 'code' => $c->code, 'color' => $c->color, 'branchId' => $c->branch_id,
                'doctors' => $c->doctors->map(fn ($d) => ['id' => $d->id, 'name' => $d->name, 'specialty' => $d->specialty])->values(),
            ]);
        // Orden: lo que pide la URL (?agenda=) → la predefinida del usuario → la que fija la ruta.
        $agenda = $request->query('agenda');
        if (! \App\Http\Controllers\AppointmentController::validAgenda($agenda)) {
            $agenda = $request->routeIs('agendaqx.index') ? 'qx' : $request->user()->default_agenda;
        }
        if (! \App\Http\Controllers\AppointmentController::validAgenda($agenda)) {
            $agenda = 'qx';
        }

        return Inertia::render('AgendaQx', [
            'agenda' => $agenda,
            'defaultAgenda' => $request->user()->default_agenda,
            'consultingRooms' => $consultingRooms,
            'equipmentWarnings' => $equipmentWarnings,
            'appointmentStatuses' => collect(\App\Models\Appointment::STATUSES)->map(fn ($l, $v) => ['value' => $v, 'label' => $l])->values(),
            'patients' => $patients,
            'branches' => $branches,
            'payers' => $payers,
            'services' => $services,
            'surgeons' => $surgeons,
            'anesthesiologists' => $anesthesiologists,
            'nurses' => $nurses,
            'rooms' => $rooms,
            'statuses' => collect(Surgery::STATUSES)->map(fn ($s) => ['value' => $s, 'label' => $this->statusLabel($s)]),
            'selectedBranchId' => $selectedBranchId,
            'successMessage' => session('success'),
        ]);
    }

    /** Cirugías del rango como eventos del calendario (recurso = quirófano). */
    public function events(Request $request)
    {
        $start = $request->input('start', Carbon::now()->startOfMonth()->toDateString());
        $end = $request->input('end', Carbon::now()->endOfMonth()->toDateString());

        // `study.costs` y `study.payments` viajan aquí para que el pase de ingreso pueda decir el
        // saldo real. Van eager-loaded a propósito: calcularlo por cirugía dentro del
        // `map` haría una consulta por evento del calendario.
        // `study.surgicalChecklist` va por la misma razón: `timeOutReady()` lo leía con una
        // consulta por cirugía (N+1 que crecía con los eventos del mes).
        $surgeriesQuery = Surgery::with([
            'patient', 'branch', 'operatingRoom', 'surgeon', 'anesthesiologist',
            'study.costs', 'study.payments', 'study.surgicalChecklist',
            // M1: el resto del equipo, para decir en cada evento si esta cuenta lo opera.
            'assistantSurgeon:id,user_id', 'secondAssistantSurgeon:id,user_id',
            'instrumentista:id,user_id', 'circulante:id,user_id',
        ])
            ->whereDate('scheduled_start', '>=', $start)
            ->whereDate('scheduled_start', '<=', $end);

        // Scoping por unidad (fuente única): casado a su unidad si no ve todas.
        $branchId = $request->user()->scopedBranch($request->input('branch_id'));
        if ($branchId) {
            $surgeriesQuery->where('branch_id', $branchId);
        }

        $surgeries = $surgeriesQuery->get();
        $usuario = $request->user();

        $events = $surgeries->map(function (Surgery $s) use ($usuario) {
            $patientName = $s->patient ? $s->patient->fullName : 'Paciente Desconocido';
            $proc = $s->procedure_planned ?: 'Cirugía';
            $startAt = $s->scheduled_start;
            $endAt = $s->scheduled_end ?? (clone $startAt)->addMinutes($s->estimated_minutes ?: 60);

            return [
                'id' => $s->id,
                'title' => "{$patientName} - [{$proc}]",
                'start' => $startAt->toIso8601String(),
                'end' => $endAt->toIso8601String(),
                'resourceIds' => $s->operating_room_id ? [$s->operating_room_id] : [],
                'extendedProps' => [
                    'patient' => $patientName,
                    'procedure' => $proc,
                    'surgeon' => $s->surgeon?->name,
                    'anesthesiologist' => $s->anesthesiologist?->name,
                    'branch' => $s->branch?->name ?? 'N/A',
                    'branchId' => $s->branch_id,
                    'room' => $s->operatingRoom?->name,
                    'status' => $this->statusLabel($s->status),
                    'statusRaw' => $s->status,
                    'priority' => $s->priority,
                    'confirmed' => (bool) $s->confirmed_at,
                    // Saldo real, del servidor. La pantalla no lo calcula ni lo puede falsear:
                    // decide si el pase de ingreso pide motivo para el «financiero OK».
                    'saldo' => $this->saldoDeLaCirugia($s),
                    'fastingConfirmed' => (bool) $s->fasting_confirmed,
                    'financialOk' => (bool) $s->financial_ok,
                    'patientArrived' => (bool) $s->patient_arrived_at,
                    // Hard-stop: la incisión solo se habilita con el Time Out validado.
                    'timeOutReady' => $this->timeOutReady($s),
                    'incisionAt' => $s->incision_at?->toIso8601String(),
                    // M1: la pantalla esconde el control transoperatorio a quien el servidor
                    // se lo negaría (la regla vive en `puedeOperar()`, no aquí).
                    'canManage' => self::puedeOperar($usuario, $s),
                ],
            ];
        });

        return response()->json($events->values());
    }

    /**
     * Recursos ya ocupados en ese intervalo: quirófano, cirujano y anestesiólogo.
     *
     * La agenda aceptaba dos cirugías en el mismo quirófano a la misma hora sin un solo aviso
     *. En una clínica con un quirófano es el error operativo más caro que existe: dos
     * pacientes en ayuno, dos equipos, un quirófano. Y no era exclusivo de la clínica: ninguno
     * de los seis sistemas de la familia lo validaba.
     *
     * Se comprueban los tres recursos que no se pueden duplicar, con la misma regla de
     * traslape (`inicio < fin_ajeno AND fin > inicio_ajeno`): dos cirugías PEGADAS —una
     * termina 11:00 y la otra empieza 11:00— no chocan. Las canceladas y reprogramadas no
     * ocupan nada.
     *
     * El mensaje NOMBRA la cirugía que estorba: «ocupado» a secas obliga a ir a buscar cuál.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, string>  errores por campo, vacío si no hay choque
     */
    private function choquesDeAgenda(array $validated, Carbon $startAt, Carbon $endAt, ?int $exceptoSurgeryId = null): array
    {
        // El fin efectivo se calcula en PHP, no en SQL, A PROPÓSITO: `scheduled_end` es
        // nullable en el histórico y sumarle los minutos estimados dentro de la consulta
        // exigiría `DATETIME(...)` (SQLite) o `DATE_ADD(...)` (MySQL). La suite corre sobre
        // SQLite y la clínica sobre MySQL: una expresión de un solo motor pasaría verde aquí
        // y reventaría allá — es la lección de H-031, y no se repite.
        //
        // La ventana hacia atrás acota el universo a lo que puede seguir ocupando el recurso:
        // ninguna cirugía dura más de un día.
        $ocupadas = fn (string $columna, int $valor) => Surgery::query()
            ->where($columna, $valor)
            ->whereNotIn('status', ['cancelada', 'reprogramada'])
            ->when($exceptoSurgeryId, fn ($q) => $q->where('id', '!=', $exceptoSurgeryId))
            ->where('scheduled_start', '<', $endAt)
            ->where('scheduled_start', '>', (clone $startAt)->subDay())
            ->with('patient')
            ->get()
            ->first(function (Surgery $s) use ($startAt) {
                $fin = $s->scheduled_end ?: (clone $s->scheduled_start)->addMinutes($s->estimated_minutes ?: 60);

                return $fin->greaterThan($startAt);
            });

        $comoSeLlama = fn (Surgery $s) => trim(sprintf(
            '%s de las %s',
            $s->patient?->fullName ?: 'otra cirugía',
            $s->scheduled_start?->format('H:i') ?? '',
        ));

        $errores = [];

        // Biomédica (19-oct): equipo de PRIMERA NECESIDAD fuera de servicio → el quirófano no se agenda.
        $bloqueo = \App\Models\Equipment::blockingRoom(! empty($validated['operating_room_id']) ? (int) $validated['operating_room_id'] : null);
        if ($bloqueo->isNotEmpty()) {
            $errores['operating_room_id'] = 'Quirófano BLOQUEADO por biomédica: '.$bloqueo->pluck('name')->join(', ')
                .' fuera de servicio. Se libera cuando biomédica registre el equipo como apto en Bitácoras.';

            return $errores;
        }

        if (! empty($validated['operating_room_id']) && ($choque = $ocupadas('operating_room_id', (int) $validated['operating_room_id']))) {
            $errores['operating_room_id'] = "Ese quirófano ya está ocupado a esa hora por la {$comoSeLlama($choque)}.";
        }
        if (! empty($validated['surgeon_id']) && ($choque = $ocupadas('surgeon_id', (int) $validated['surgeon_id']))) {
            $errores['surgeon_id'] = "Ese cirujano ya tiene la {$comoSeLlama($choque)}: no puede operar dos a la vez.";
        }
        if (! empty($validated['anesthesiologist_id']) && ($choque = $ocupadas('anesthesiologist_id', (int) $validated['anesthesiologist_id']))) {
            $errores['anesthesiologist_id'] = "Ese anestesiólogo ya tiene la {$comoSeLlama($choque)}.";
        }
        // Agendas unificadas (19-oct): el cirujano no opera mientras tiene consulta en su consultorio.
        if (! isset($errores['surgeon_id']) && ($cita = \App\Services\AgendaConflicts::appointmentOfSurgeon($validated['surgeon_id'] ?? null, $startAt, $endAt))) {
            $errores['surgeon_id'] = 'Ese cirujano tiene consulta en '.($cita->consultingRoom?->name ?? 'su consultorio')
                .' de '.$cita->starts_at->format('H:i').' a '.$cita->ends_at->format('H:i').'. Mueve la cita o la cirugía.';
        }

        return $errores;
    }

    /**
     * La CUENTA de usuario del cirujano del catálogo, si la tiene.
     *
     * El catálogo quirúrgico y las cuentas del sistema son dos padrones distintos a propósito
     * (`surgeons.user_id` es nullable): se puede armar el equipo antes de darle acceso a nadie.
     * Cuando el vínculo existe, es lo que convierte al médico en dueño de su procedimiento.
     * Se liga desde Catálogos → Personal quirúrgico.
     */
    /**
     * El expediente credencializado (`doctors`) del cirujano del catálogo quirúrgico.
     *
     * Devuelve null si el cirujano no tiene expediente ligado: es preferible dejar el campo
     * vacío que apuntar a un médico equivocado.
     */
    private static function expedienteDelCirujano(?int $surgeonId): ?int
    {
        return $surgeonId ? Surgeon::find($surgeonId)?->doctor_id : null;
    }

    private static function cuentaDelCirujano(?int $surgeonId): ?int
    {
        return $surgeonId ? Surgeon::find($surgeonId)?->user_id : null;
    }

    /** Programar una cirugía (Hoja de Programación Quirúrgica — núcleo). */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'patient_id' => 'required|exists:patients,id',
            'branch_id' => 'required|exists:branches,id',
            // Servicio del catálogo (study_type): da precio, BOM de insumos e interpretación.
            // M1: la compuerta vive AQUÍ, no en el <select>. Un POST directo con un
            // servicio de consultorio se rechaza, y el mensaje dice a dónde va.
            'study_type_id' => ['required', 'exists:study_types,id', function ($attribute, $value, $fail) {
                $service = StudyType::find($value);
                if ($service && ! $service->is_qx) {
                    $fail("El servicio «{$service->name}» es de consultorio: se agenda en Consulta Externa (/consulta-externa), no en la agenda de quirófano.");
                }
            }],
            // Dependencia/convenio: requerido para cobrar la cirugía como estudio.
            'payer_id' => 'required|exists:payers,id',
            // QUIRÓFANO OBLIGATORIO.
            //
            // Era opcional, y una cirugía sin quirófano desaparecía del tablero: la vista por
            // defecto de la agenda es por RECURSO (una columna por quirófano) y sólo pinta lo
            // que tiene recurso. La cirugía existía —cobrable en Lista de Trabajo— pero el
            // quirófano no la veía, y el detalle ni siquiera decía «sin quirófano» ni permitía
            // asignarlo después. Con eso, dos cirugías podían programarse a la misma
            // hora sin que nada las cruzara: ninguna estaba en el tablero.
            'operating_room_id' => 'required|exists:operating_rooms,id',
            'surgeon_id' => 'nullable|exists:surgeons,id',
            'assistant_surgeon_id' => 'nullable|exists:surgeons,id',
            'second_assistant_surgeon_id' => 'nullable|exists:surgeons,id|different:assistant_surgeon_id',
            'anesthesiologist_id' => 'nullable|exists:anesthesiologists,id',
            'instrumentista_id' => 'nullable|exists:nurses,id',
            'circulante_id' => 'nullable|exists:nurses,id',
            'scheduled_start' => 'required|date',
            'scheduled_end' => 'nullable|date|after:scheduled_start',
            'estimated_minutes' => 'nullable|integer|min:5|max:1440',
            'priority' => 'nullable|in:electiva,urgente',
            'asa' => 'nullable|string|max:10',
            'diagnosis_pre' => 'nullable|string|max:255',
            'procedure_planned' => 'nullable|string|max:255',
            'laterality' => 'nullable|string|max:30',
            // Puede ser más de una técnica (general + local). Se acepta también el texto suelto
            // de antes por si algún cliente viejo lo sigue mandando.
            'anesthesia_types' => 'nullable|array',
            'anesthesia_types.*' => 'in:'.implode(',', array_keys(Surgery::ANESTHESIA_TYPES)),
            'anesthesia_type' => 'nullable|string|max:100',
            'notes' => 'nullable|string',
        ], [
            'second_assistant_surgeon_id.different' => 'El segundo ayudante no puede ser el mismo que el primero.',
            'operating_room_id.required' => 'Elige el quirófano: una cirugía sin quirófano no aparece en el tablero.',
        ]);

        $startAt = Carbon::parse($validated['scheduled_start']);
        $endAt = isset($validated['scheduled_end'])
            ? Carbon::parse($validated['scheduled_end'])
            : (clone $startAt)->addMinutes($validated['estimated_minutes'] ?? 60);

        if ($startAt->diffInMinutes($endAt) < 15) {
            return redirect()->back()->withErrors([
                'scheduled_end' => 'La duración mínima de una cirugía es de 15 minutos.',
            ]);
        }

        if ($choques = $this->choquesDeAgenda($validated, $startAt, $endAt)) {
            return redirect()->back()->withErrors($choques);
        }

        $surgery = DB::transaction(function () use ($validated, $request, $startAt, $endAt) {
            // 1) Estudio ligado (espina del sistema). Nace AGENDADO: visible en Lista de
            //    Trabajo (/main) y cobrable en POS; entra a Procedimientos al confirmar.
            $study = Study::create([
                'patient_id' => $validated['patient_id'],
                'branch_id' => $validated['branch_id'],
                'payer_id' => $validated['payer_id'],
                'study_date' => $startAt,
                'status' => StudyStatus::AGENDADO,
                // MÉDICO RESPONSABLE del estudio = la CUENTA del cirujano que va a operar.
                //
                // Faltaba, y costaba dos cosas a la vez: la bandeja de
                // Procedimientos y `StudyPolicy` filtran por `radiologist_id`, así que el
                // usuario médico entraba y no veía NI UNA de sus cirugías (ni podía imprimir
                // del expediente: 403); y todos los reportes «por médico responsable» salían
                // agrupados bajo «—» aunque cada cirugía tuviera cirujano asignado.
                //
                // El dato ya existía dos tablas más allá (`surgeries.surgeon_id` →
                // `surgeons.user_id`); lo que faltaba era escribirlo aquí. Si el cirujano del
                // catálogo todavía no está ligado a una cuenta, queda nulo —como hasta hoy— y
                // el reporte lo resuelve por nombre (ver `SabanaService`).
                'radiologist_id' => self::cuentaDelCirujano($validated['surgeon_id'] ?? null),
                // MÉDICO QUE ENVÍA: el cirujano, cuando no hay nadie más.
                //
                // AgendaQX no pregunta por un médico solicitante —en una clínica de cirugía
                // estética la paciente suele venir directamente con su cirujano—, así que el
                // campo nacía vacío y la cabecera del expediente decía «Envía: A QUIEN
                // CORRESPONDA» teniendo cirujano y anestesióloga asignados. En el impreso salía
                // igual.
                //
                // Se escribe el expediente credencializado del cirujano. No inventa un referente
                // externo: `Study::referringPhysician()` compara con el tratante y devuelve null
                // cuando son la misma persona, así que los impresos dejan de anunciar un envío
                // que no existió, en vez de anunciar uno falso.
                'doctor_id' => self::expedienteDelCirujano($validated['surgeon_id'] ?? null),
                'notes' => $validated['procedure_planned'] ?? $validated['notes'] ?? null,
            ]);
            $study->studyTypes()->attach($validated['study_type_id']);
            app(StudyCostService::class)->build($study, [$validated['study_type_id']], (int) $validated['payer_id']);

            // 2) Cirugía (datos de quirófano/equipo/tiempos), enlazada al estudio.
            $surgery = Surgery::create([
                'study_id' => $study->id,
                'patient_id' => $validated['patient_id'],
                'branch_id' => $validated['branch_id'],
                'operating_room_id' => $validated['operating_room_id'] ?? null,
                'surgeon_id' => $validated['surgeon_id'] ?? null,
                'assistant_surgeon_id' => $validated['assistant_surgeon_id'] ?? null,
                'second_assistant_surgeon_id' => $validated['second_assistant_surgeon_id'] ?? null,
                'anesthesiologist_id' => $validated['anesthesiologist_id'] ?? null,
                'instrumentista_id' => $validated['instrumentista_id'] ?? null,
                'circulante_id' => $validated['circulante_id'] ?? null,
                'payer_id' => $validated['payer_id'],
                'scheduled_start' => $startAt,
                'scheduled_end' => $endAt,
                'estimated_minutes' => $validated['estimated_minutes'] ?? null,
                'status' => 'por_confirmar',
                'priority' => $validated['priority'] ?? 'electiva',
                'asa' => $validated['asa'] ?? null,
                'diagnosis_pre' => $validated['diagnosis_pre'] ?? null,
                'procedure_planned' => $validated['procedure_planned'] ?? null,
                'laterality' => $validated['laterality'] ?? null,
                'anesthesia_type' => isset($validated['anesthesia_types'])
                    ? Surgery::anesthesiaLabel($validated['anesthesia_types'])
                    : ($validated['anesthesia_type'] ?? null),
                'notes' => $validated['notes'] ?? null,
                'created_by' => Auth::id(),
            ]);

            AuditLog::create([
                'user_id' => Auth::id(),
                'action' => 'SURGERY_SCHEDULE',
                'patient_id' => $validated['patient_id'],
                'study_id' => $study->id,
                'description' => 'Cirugía #'.$surgery->id.' (estudio #'.$study->id.') programada para el '.$startAt->format('d-m-Y H:i'),
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            return $surgery;
        });

        return redirect()->back()->with('success', 'Cirugía programada: aparece en Lista de Trabajo y se cobra como estudio.');
    }

    /**
     * Reportes quirúrgicos: productividad por cirujano, utilización por quirófano,
     * cancelaciones, y estadísticas por procedimiento y especialidad.
     */
    public function reports(Request $request): Response
    {
        $start = $request->date('start') ?? Carbon::now()->startOfMonth();
        $end = $request->date('end') ?? Carbon::now()->endOfMonth();
        $branchId = $request->integer('branch_id') ?: (Auth::user()?->role?->value === 1 ? null : Auth::user()?->branch_id);

        $q = Surgery::with(['surgeon', 'operatingRoom'])
            ->whereBetween('scheduled_start', [$start->copy()->startOfDay(), $end->copy()->endOfDay()]);
        if ($branchId) {
            $q->where('branch_id', $branchId);
        }
        $surgeries = $q->get();

        // Minutos de una cirugía: reales (ingreso→salida) si existen; si no, programados; si no, estimados.
        $minutes = function (Surgery $s) {
            if ($s->entered_room_at && $s->exit_at) {
                return max(0, $s->entered_room_at->diffInMinutes($s->exit_at));
            }
            if ($s->scheduled_start && $s->scheduled_end) {
                return max(0, $s->scheduled_start->diffInMinutes($s->scheduled_end));
            }
            return (int) ($s->estimated_minutes ?? 0);
        };

        $total = $surgeries->count();
        $canceladas = $surgeries->where('status', 'cancelada')->count();
        $finalizadas = $surgeries->where('status', 'finalizada')->count();

        // Productividad por cirujano.
        $bySurgeon = $surgeries->groupBy(fn ($s) => $s->surgeon?->name ?? 'Sin asignar')
            ->map(fn ($g, $name) => [
                'name' => $name,
                'count' => $g->count(),
                'minutes' => $g->sum($minutes),
                'avg' => $g->count() ? round($g->sum($minutes) / $g->count()) : 0,
            ])->sortByDesc('count')->values();

        // Utilización por quirófano. Jornada disponible estimada: 12h × días hábiles del rango.
        $days = $start->diffInDays($end) + 1;
        $availableMin = $days * 12 * 60;
        $byRoom = $surgeries->groupBy(fn ($s) => $s->operatingRoom?->name ?? 'Sin quirófano')
            ->map(fn ($g, $name) => [
                'name' => $name,
                'count' => $g->count(),
                'minutes' => $g->sum($minutes),
                'utilization' => $availableMin ? round($g->sum($minutes) / $availableMin * 100, 1) : 0,
            ])->sortByDesc('minutes')->values();

        // Por procedimiento y por especialidad.
        $byProcedure = $surgeries->groupBy(fn ($s) => $s->procedure_planned ?: 'Sin especificar')
            ->map(fn ($g, $name) => ['name' => $name, 'count' => $g->count()])->sortByDesc('count')->take(15)->values();
        $bySpecialty = $surgeries->groupBy(fn ($s) => $s->surgeon?->specialty ?: 'Sin especialidad')
            ->map(fn ($g, $name) => ['name' => $name, 'count' => $g->count()])->sortByDesc('count')->values();

        // Cancelaciones por motivo.
        $cancellations = $surgeries->where('status', 'cancelada')
            ->groupBy(fn ($s) => $s->cancellation_reason ?: 'Sin motivo')
            ->map(fn ($g, $name) => ['reason' => $name, 'count' => $g->count()])->sortByDesc('count')->values();

        return Inertia::render('AgendaQxReports', [
            'filters' => ['start' => $start->toDateString(), 'end' => $end->toDateString(), 'branch_id' => $branchId],
            'branches' => Branch::all(['id', 'name']),
            'kpis' => [
                'total' => $total,
                'finalizadas' => $finalizadas,
                'canceladas' => $canceladas,
                'cancel_rate' => $total ? round($canceladas / $total * 100, 1) : 0,
                'minutes' => $surgeries->sum($minutes),
            ],
            'bySurgeon' => $bySurgeon,
            'byRoom' => $byRoom,
            'byProcedure' => $byProcedure,
            'bySpecialty' => $bySpecialty,
            'cancellations' => $cancellations,
        ]);
    }

    /**
     * Bitácora/Libro de quirófano imprimible (verificación COFEPRIS): cirugías del rango
     * con paciente, procedimiento, equipo, sala y tiempos transoperatorios. PHI auditado.
     */
    public function printLog(Request $request)
    {
        $start = $request->date('start') ?? Carbon::now()->startOfMonth();
        $end = $request->date('end') ?? Carbon::now()->endOfMonth();
        $branchId = $request->integer('branch_id') ?: (Auth::user()?->role?->value === 1 ? null : Auth::user()?->branch_id);

        $q = Surgery::with(['patient', 'surgeon', 'anesthesiologist', 'instrumentista', 'circulante', 'operatingRoom', 'study'])
            ->whereBetween('scheduled_start', [$start->copy()->startOfDay(), $end->copy()->endOfDay()])
            ->orderBy('scheduled_start');
        if ($branchId) {
            $q->where('branch_id', $branchId);
        }
        $surgeries = $q->get();

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'SURGICAL_LOG_PRINT',
            'description' => 'Impresión de bitácora de quirófano ' . $start->toDateString() . ' a ' . $end->toDateString()
                . " ({$surgeries->count()} cirugías)",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return view('print.agenda.surgical-log', [
            'surgeries' => $surgeries,
            'start' => $start,
            'end' => $end,
        ]);
    }

    /**
     * Lo que falta por cobrar de la cirugía, calculado en el servidor.
     *
     * `Study::totalPrice()` es la suma de los conceptos y `totalPaid()` la de los cobros ligados.
     * Si la cirugía no tiene estudio todavía no hay nada que cobrar, y devolver 0 es lo correcto:
     * no se inventa una deuda para bloquear un pase de ingreso.
     */
    /**
     * Alcance por UNIDAD de las acciones sobre una cirugía (revisión de seguridad 2026-11-23).
     * La agenda y sus eventos ya se acotan con `User::scopedBranch()`; confirmar, marcar horas
     * y cambiar el estatus por número de cirugía no lo hacían, y desde otra unidad se podía
     * cancelar una cirugía ajena. Mismo criterio que `StudyPolicy` y `scopedBranch()`: sin
     * «ver todas las unidades», solo la propia (sin unidad asignada = sin alcance).
     */
    private function autorizarUnidad(Request $request, Surgery $surgery): void
    {
        $usuario = $request->user();

        abort_unless(
            $usuario->seesAllBranches() || (int) $surgery->branch_id === (int) ($usuario->branch_id ?? -1),
            403,
        );
    }

    /**
     * M1 (revisión 2026-11-23): QUIÉN opera una cirugía dentro de su unidad — confirmar el pase
     * de ingreso, marcar los tiempos del transoperatorio y finalizarla o cancelarla.
     *
     * Antes bastaba con entrar a AgendaQX, y la agenda la ven todos los médicos: un médico
     * cancelaba la cirugía de otro. Ahora:
     *  · quien GESTIONA la agenda (`menu.agenda_qx|editar` en su perfil: administración,
     *    admisión, enfermera quirúrgica y jefatura; en el camino por rol, quien ve la agenda y
     *    puede editar), sobre cualquier cirugía de su unidad;
     *  · el EQUIPO de esa cirugía (cirujano, ayudantes, anestesiólogo, instrumentista y
     *    circulante con cuenta ligada, o el médico responsable del procedimiento), sobre la
     *    suya, si además tiene el permiso transversal de editar.
     * Un médico que solo mira la agenda, enfermería de piso y almacén ya no la tocan.
     */
    public static function puedeOperar(\App\Models\User $usuario, Surgery $surgery): bool
    {
        // En el camino por ROL (cuenta todavía sin perfil) la línea base de `editar` le da la
        // agenda completa a cualquier médico. El perfil «Médico especialista» solo la VE; sin
        // perfil se aplica lo mismo: el médico opera las cirugías de las que es equipo.
        $medicoPorRol = ! \App\Support\ProfileGates::applies($usuario)
            && in_array($usuario->role, [
                \App\Enums\UserRole::MEDICO, \App\Enums\UserRole::DOCTOR, \App\Enums\UserRole::DOCTOR_EXTERNO,
                \App\Enums\UserRole::CIRUJANO, \App\Enums\UserRole::ANESTESIOLOGO,
                \App\Enums\UserRole::RADIOLOGO_MAESTRO, \App\Enums\UserRole::RADIOLOGO_RESIDENTE,
            ], true);

        if (! $medicoPorRol && \App\Support\ViewAccess::allowsCap($usuario, 'menu.agenda_qx', 'editar')) {
            return true;
        }

        return $usuario->can('editar') && self::esDelEquipo($usuario, $surgery);
    }

    /** ¿La cuenta está en el equipo de ESTA cirugía? */
    private static function esDelEquipo(\App\Models\User $usuario, Surgery $surgery): bool
    {
        foreach (['surgeon', 'assistantSurgeon', 'secondAssistantSurgeon', 'anesthesiologist', 'instrumentista', 'circulante'] as $rel) {
            $persona = $surgery->{$rel};
            if ($persona && $persona->user_id && (int) $persona->user_id === (int) $usuario->id) {
                return true;
            }
        }

        $responsable = $surgery->study?->radiologist_id;

        return $responsable !== null && (int) $responsable === (int) $usuario->id;
    }

    private function autorizarOperacion(Request $request, Surgery $surgery): void
    {
        $this->autorizarUnidad($request, $surgery);

        abort_unless(self::puedeOperar($request->user(), $surgery), 403,
            'Solo el equipo de esta cirugía o quien gestiona la agenda de quirófanos puede hacer esto.');
    }

    private function saldoDeLaCirugia(Surgery $surgery): float
    {
        $study = $surgery->study;

        if (! $study) {
            return 0.0;
        }

        $study->loadMissing(['costs', 'payments']);

        return max(0.0, round($study->totalPrice() - $study->totalPaid(), 2));
    }

    /**
     * Confirmación de paciente (pase de ingreso): ayuno + validación financiera.
     *
     * ── ESTO ERA UN BOTÓN CON NOMBRE DE CHECKLIST ────────────────────────────────
     * La pantalla enviaba `fasting_confirmed`, `financial_ok` y `patient_arrived` **fijos en
     * `true`**, y aquí se guardaban tal cual. Un clic marcaba las tres verificaciones sin
     * preguntar nada y sin mirar el estado de cobro: una cirugía con $38,000 pendientes quedaba
     * registrada como «financiero OK».
     *
     * Las dos cosas que eso rompía no son del mismo tipo:
     *  · El **ayuno** es un ítem de seguridad anestésica. Que se marque solo no lo hace cierto.
     *  · El **«financiero OK»** era una afirmación FALSA escrita en el expediente.
     *
     * Ahora: quien confirma marca de verdad, y si hay saldo el sistema no impide el paso —dejar
     * entrar a una paciente que paga al egreso es normal— pero **exige el motivo** y lo guarda.
     * Una excepción con dueño y razón es gobierno; una excepción silenciosa es un agujero.
     */
    public function confirm(Request $request, Surgery $surgery)
    {
        $this->autorizarOperacion($request, $surgery);
        $data = $request->validate([
            'fasting_confirmed' => 'nullable|boolean',
            'financial_ok' => 'nullable|boolean',
            'patient_arrived' => 'nullable|boolean',
            'financial_exception_reason' => 'nullable|string|max:200',
        ]);

        $saldo = $this->saldoDeLaCirugia($surgery);

        // El saldo lo calcula el SERVIDOR, no llega de la pantalla: si viniera del cliente,
        // bastaría con no mandarlo para saltarse la excepción.
        if (($data['financial_ok'] ?? false) && $saldo > 0 && blank($data['financial_exception_reason'] ?? null)) {
            return back()->withErrors([
                'financial_ok' => 'Esta cirugía tiene un saldo de $'.number_format($saldo, 2).
                    '. Se puede dejar pasar, pero hay que decir por qué (paga al egreso, convenio, cortesía…).',
            ]);
        }

        DB::transaction(function () use ($surgery, $data, $saldo) {
            $surgery->update([
                'confirmed_at' => now(),
                'confirmed_by' => Auth::id(),
                'fasting_confirmed' => $data['fasting_confirmed'] ?? $surgery->fasting_confirmed,
                'financial_ok' => $data['financial_ok'] ?? $surgery->financial_ok,
                'financial_exception_reason' => $saldo > 0
                    ? ($data['financial_exception_reason'] ?? $surgery->financial_exception_reason)
                    : $surgery->financial_exception_reason,
                'patient_arrived_at' => ($data['patient_arrived'] ?? false) ? now() : $surgery->patient_arrived_at,
                'status' => $surgery->status === 'por_confirmar' ? 'confirmada' : $surgery->status,
            ]);

            // Confirmado el paciente: el estudio ligado pasa de AGENDADO → EN_PROCESO,
            // con lo que entra a Procedimientos (/interpretations).
            $study = $surgery->study;
            if ($study && $study->status === StudyStatus::AGENDADO) {
                $study->update(['status' => StudyStatus::EN_PROCESO]);
            }
        });

        AuditLog::create([
            'user_id' => Auth::id(), 'action' => 'SURGERY_CONFIRM', 'patient_id' => $surgery->patient_id,
            'study_id' => $surgery->study_id,
            'description' => 'Cirugía #'.$surgery->id.' confirmada — ayuno: '
                .(($data['fasting_confirmed'] ?? false) ? 'sí' : 'no')
                .'; paciente llegó: '.(($data['patient_arrived'] ?? false) ? 'sí' : 'no')
                .'; financiero: '.(($data['financial_ok'] ?? false) ? 'OK' : 'no')
                .($saldo > 0 ? ' (saldo $'.number_format($saldo, 2).' — motivo: '
                    .($data['financial_exception_reason'] ?? 'sin motivo').')' : ''),
            'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', 'Cirugía confirmada: el paciente ya aparece en Procedimientos.');
    }

    /**
     * Control transoperatorio: registra un tiempo quirúrgico y avanza el estatus.
     *
     * Sin `at` estampa la hora actual (botón «ahora» en sala). Con `at` (HH:MM) asienta la hora
     * que enfermería anotó y captura después, como en el papel: el 19-oct el personal pidió
     * que las horas salieran en la hoja trans-operatoria y no siempre hay quien pulse el botón
     * en el momento. La hora capturada no puede ser futura y queda en bitácora como «capturada».
     */
    public function times(Request $request, Surgery $surgery)
    {
        $this->autorizarOperacion($request, $surgery);

        return $this->registrarTiempo($request, $surgery);
    }

    /**
     * El registro del tiempo, sin la autorización: la ponen `times()` (AgendaQX: equipo o
     * gestión de la agenda) y `timesForStudy()` (hoja de enfermería: pestaña de Enfermería y
     * candado del procedimiento).
     */
    private function registrarTiempo(Request $request, Surgery $surgery)
    {
        $data = $request->validate([
            'mark' => 'required|in:entered_room,anesthesia,incision,closure,anesthesia_end,exit',
            'at' => 'nullable|date_format:H:i',
        ]);

        // HARD-STOP NOM-004/OMS: la INCISIÓN no se habilita hasta validar la Fase 2 (Time Out /
        // pausa quirúrgica) del checklist de cirugía segura del estudio ligado.
        if ($data['mark'] === 'incision' && ! $this->timeOutReady($surgery)) {
            return redirect()->back()->withErrors([
                'error' => 'No se puede marcar la incisión: falta validar la pausa quirúrgica (Time Out) del checklist de cirugía segura.',
            ]);
        }

        // tiempo → columna y estatus resultante (null = no cambia el estatus)
        $map = [
            'entered_room' => ['entered_room_at', 'en_sala'],
            'anesthesia' => ['anesthesia_start', 'en_sala'],
            'incision' => ['incision_at', 'en_curso'],
            'closure' => ['closure_at', 'en_curso'],
            'anesthesia_end' => ['anesthesia_end', null],
            'exit' => ['exit_at', 'recuperacion'],
        ];
        [$column, $status] = $map[$data['mark']];

        // Los tiempos quirúrgicos son el registro legal del transoperatorio (NOM-004): deben
        // ir en orden. Antes se podía marcar "Cierre" sin incisión, o "Ingreso a sala" después
        // de la salida, y quedaban bitácoras imposibles de sostener en una auditoría.
        $requires = [
            'anesthesia' => ['entered_room_at', 'el ingreso a sala'],
            'incision' => ['anesthesia_start', 'el inicio de anestesia'],
            'closure' => ['incision_at', 'la incisión'],
            'anesthesia_end' => ['anesthesia_start', 'el inicio de anestesia'],
            'exit' => ['closure_at', 'el cierre'],
        ];
        $prevColumn = null;
        if (isset($requires[$data['mark']])) {
            [$prevColumn, $prevLabel] = $requires[$data['mark']];
            if (! $surgery->{$prevColumn}) {
                return redirect()->back()->withErrors([
                    'error' => "No se puede registrar este tiempo: falta marcar antes {$prevLabel}.",
                ]);
            }
        }

        $when = now();
        if (! empty($data['at'])) {
            // La hora capturada es del día de la cirugía (o del tiempo anterior, si la cirugía
            // cruzó la medianoche y la hora es menor que la de ese tiempo).
            $base = $prevColumn ? $surgery->{$prevColumn} : ($surgery->scheduled_start ?? now());
            $when = Carbon::parse($base->format('Y-m-d').' '.$data['at']);
            if ($prevColumn && $when->lt($surgery->{$prevColumn})) {
                $when->addDay();
            }
            if ($when->gt(now())) {
                return redirect()->back()->withErrors(['error' => 'La hora capturada no puede ser posterior a la hora actual.']);
            }
        }

        $surgery->update(array_filter([$column => $when, 'status' => $status], fn ($v) => $v !== null));

        AuditLog::create([
            'user_id' => Auth::id(), 'action' => 'SURGERY_TIME', 'patient_id' => $surgery->patient_id,
            'description' => 'Cirugía #'.$surgery->id.' · '.$data['mark'].' registrado'
                .(! empty($data['at']) ? ' (hora capturada: '.$when->format('d-m-Y H:i').')' : ''),
            'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', 'Tiempo registrado.');
    }

    /** Lo mismo desde la pestaña de Enfermería del procedimiento (sin pasar por AgendaQX). */
    public function timesForStudy(Request $request, int $id)
    {
        $surgery = Surgery::where('study_id', $id)->firstOrFail();
        // Candado de objeto (revisión 2026-11-23): entra por el procedimiento, así que lo
        // decide la misma policy que el resto de la estación.
        \Illuminate\Support\Facades\Gate::authorize('view', $surgery->study);
        $this->autorizarUnidad($request, $surgery);

        return $this->registrarTiempo($request, $surgery);
    }

    /** Cambiar estatus manualmente (finalizar / cancelar / reprogramar). */
    public function updateStatus(Request $request, Surgery $surgery)
    {
        $this->autorizarOperacion($request, $surgery);
        $data = $request->validate([
            'status' => 'required|in:'.implode(',', Surgery::STATUSES),
            'cancellation_reason' => 'nullable|string|max:255',
        ]);

        $surgery->update([
            'status' => $data['status'],
            'cancellation_reason' => in_array($data['status'], ['cancelada', 'reprogramada'], true) ? ($data['cancellation_reason'] ?? null) : $surgery->cancellation_reason,
        ]);

        AuditLog::create([
            'user_id' => Auth::id(), 'action' => 'SURGERY_STATUS', 'patient_id' => $surgery->patient_id,
            'description' => 'Cirugía #'.$surgery->id.' → '.$this->statusLabel($data['status']),
            'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', 'Estatus actualizado.');
    }

    /** ¿La pausa quirúrgica (Time Out / Fase 2) del checklist del estudio está validada? */
    private function timeOutReady(Surgery $surgery): bool
    {
        if (! $surgery->study_id) {
            return true; // sin estudio ligado no hay checklist que exigir (legado)
        }
        // En el calendario el checklist viene precargado (`events()`); en la marca de incisión
        // se consulta como siempre. `study_id` es único en `surgical_checklists`: mismo resultado.
        $checklist = $surgery->relationLoaded('study') && $surgery->study?->relationLoaded('surgicalChecklist')
            ? $surgery->study->surgicalChecklist
            : SurgicalChecklist::where('study_id', $surgery->study_id)->first();
        if (! $checklist) {
            return false;
        }
        // Se cuentan RESPUESTAS, no claves. Desde BT-029 un ítem del que se retiró la respuesta
        // conserva su fila (con la historia de quién lo había marcado), así que contar claves
        // daría por validada una pausa quirúrgica incompleta — y de esto cuelga el permiso para
        // marcar la incisión.
        $respondidos = collect($checklist->time_out ?? [])
            ->filter(fn ($i) => ($i['answer'] ?? null) !== null)
            ->count();

        return $respondidos === count(SurgicalChecklist::ITEMS['time_out']);
    }

    private function statusLabel(string $status): string
    {
        return [
            'por_confirmar' => 'Por confirmar',
            'confirmada' => 'Confirmada',
            'programada' => 'Programada',
            'en_sala' => 'En sala',
            'en_curso' => 'En curso',
            'recuperacion' => 'Recuperación',
            'finalizada' => 'Finalizada',
            'cancelada' => 'Cancelada',
            'reprogramada' => 'Reprogramada',
        ][$status] ?? ucfirst($status);
    }
}
