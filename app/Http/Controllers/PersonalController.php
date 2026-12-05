<?php

namespace App\Http\Controllers;

use App\Domain\Personal\RawPunch;
use App\Domain\Personal\Services\AttendanceCalcService;
use App\Domain\Personal\Services\AttendanceIngestService;
use App\Models\AttendanceDay;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\EmployeeSchedule;
use App\Models\Incidence;
use App\Models\IncidenceType;
use App\Models\ScheduleTemplate;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * MÓDULO DE PERSONAL: expediente laboral, asistencia del día, horas de la semana y
 * el registro de jornada que se le entrega a la autoridad (art. 132 LFT).
 *
 * Scoping por unidad con la fuente única de la casa (`User::scopedBranch()`); nunca
 * comparando el rol a mano. Un administrativo casado a una unidad no ve —ni puede
 * tocar— al personal de otra.
 *
 * ⚠️ Todo lo que sale de aquí puede llevar NSS/CURP/RFC: datos personales con el
 * mismo trato que la PHI. No van a logs (la bitácora guarda id y nombre, nada más),
 * y el PIN de kiosco ni siquiera viaja al navegador (`Employee::$hidden`).
 */
class PersonalController extends Controller
{
    public function __construct(
        private readonly AttendanceCalcService $calc,
        private readonly AttendanceIngestService $ingest,
    ) {}

    /** Expediente laboral: alta, baja y consulta. */
    public function index(Request $request): Response
    {
        $this->autorizado();
        $user = Auth::user();
        $branchId = $user->scopedBranch($request->input('branch_id'));

        $empleados = Employee::with('branch:id,name', 'user:id,name')
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
            ->orderByDesc('activo')->orderBy('nombre')
            ->get();

        return Inertia::render('Personal/Empleados', [
            'empleados' => $empleados,
            'branches' => $this->branchesVisibles($user),
            'usuarios' => User::where('active', true)->orderBy('name')->get(['id', 'name', 'branch_id']),
            'plantillas' => ScheduleTemplate::with('days')->where('activo', true)->orderBy('nombre')->get(),
            'branchLocked' => ! $user->seesAllBranches(),
        ]);
    }

    public function store(Request $request)
    {
        $this->autorizado();
        $data = $this->validarEmpleado($request);
        $this->autorizarUnidad((int) $data['branch_id']);

        unset($data['pin_quitar']);
        $empleado = Employee::create($data + ['activo' => true]);

        $this->bitacora('EMPLOYEE_CREATED', "Alta de empleado #{$empleado->id} ({$empleado->nombre})", $request);

        return back()->with('success', 'Empleado dado de alta.');
    }

    public function update(Request $request, Employee $employee)
    {
        $this->autorizado();
        $this->autorizarUnidad((int) $employee->branch_id);

        $data = $this->validarEmpleado($request, $employee->id);
        $this->autorizarUnidad((int) $data['branch_id']);

        // El PIN no viaja al navegador, así que un campo vacío en la edición significa
        // «no lo toques», no «bórralo»: con la lectura oculta, guardar sin más habría
        // dejado sin credencial de checado a media plantilla en el primer cambio de
        // puesto. Quitarlo exige la casilla explícita.
        $pin = $data['pin'] ?? null;
        $quitarPin = (bool) ($data['pin_quitar'] ?? false);
        unset($data['pin'], $data['pin_quitar']);

        if ($quitarPin) {
            $data['pin'] = null;
        } elseif (filled($pin)) {
            $data['pin'] = $pin;
        }

        // Solo campos NO sensibles en la bitácora: NSS/CURP/RFC no se escriben en logs.
        $antes = $employee->only(['nombre', 'puesto', 'branch_id', 'activo', 'fecha_baja']);
        $employee->update($data);

        $this->bitacora(
            'EMPLOYEE_UPDATED',
            "Empleado #{$employee->id}: ".json_encode($antes, JSON_UNESCAPED_UNICODE)
                .' → '.json_encode($employee->only(array_keys($antes)), JSON_UNESCAPED_UNICODE),
            $request,
        );

        return back()->with('success', 'Expediente actualizado.');
    }

    /**
     * Baja. NO se borra el empleado: su historial de asistencia es prueba de jornada y
     * tiene que sobrevivir a la salida de la persona.
     */
    public function baja(Request $request, Employee $employee)
    {
        $this->autorizado();
        $this->autorizarUnidad((int) $employee->branch_id);

        $data = $request->validate([
            'fecha_baja' => ['required', 'date'],
            'motivo_baja' => ['required', 'string', 'max:160'],
        ]);

        // El PIN se libera al dar de baja: es la credencial con la que se registra
        // jornada, y quien ya no trabaja aquí no debe poder checar. El historial de
        // checadas se conserva intacto — lo que se retira es la llave, no la prueba.
        $employee->update($data + ['activo' => false, 'pin' => null]);

        $this->bitacora('EMPLOYEE_TERMINATED',
            "Baja de #{$employee->id} ({$employee->nombre}) el {$data['fecha_baja']}: {$data['motivo_baja']}", $request);

        return back()->with('success', 'Baja registrada. El expediente se conserva: es prueba de jornada.');
    }

    /**
     * Asigna un horario CON VIGENCIA. El anterior no se pisa: se cierra el día antes
     * y se abre uno nuevo. Sin ese historial, recalcular un mes pasado usaría el
     * horario de hoy y el registro entregado a la autoridad mentiría.
     */
    public function asignarHorario(Request $request, Employee $employee)
    {
        $this->autorizado();
        $this->autorizarUnidad((int) $employee->branch_id);

        $data = $request->validate([
            'template_id' => ['required', 'exists:schedule_templates,id'],
            'vigente_desde' => ['required', 'date'],
        ]);

        $desde = Carbon::parse($data['vigente_desde'])->startOfDay();

        // Cierra la vigencia abierta el día ANTERIOR al nuevo horario (whereDate: la
        // columna tiene cast `date` y comparar en crudo se salta el primer día).
        $vigente = $employee->schedules()
            ->whereNull('vigente_hasta')
            ->whereDate('vigente_desde', '<=', $desde->toDateString())
            ->orderByDesc('vigente_desde')->first();

        if ($vigente) {
            $vigente->update(['vigente_hasta' => $desde->copy()->subDay()->toDateString()]);
        }

        EmployeeSchedule::create([
            'employee_id' => $employee->id,
            'template_id' => (int) $data['template_id'],
            'vigente_desde' => $desde->toDateString(),
        ]);

        $this->bitacora('EMPLOYEE_SCHEDULE_ASSIGNED',
            "Horario #{$data['template_id']} a empleado #{$employee->id} desde {$desde->toDateString()}", $request);

        return back()->with('success', 'Horario asignado con vigencia.');
    }

    /** Asistencia de un día: quién checó, quién falta, retardos. */
    public function asistencia(Request $request): Response
    {
        $this->autorizado();
        $user = Auth::user();
        $branchId = $user->scopedBranch($request->input('branch_id'));
        $fecha = Carbon::parse($request->input('fecha', now()->toDateString()))->startOfDay();

        $empleados = Employee::vigentes()
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
            ->orderBy('nombre')->get();

        // Se recalcula al abrir: barato, y evita enseñar un día viejo si entraron
        // checadas retroactivas desde el kiosco o el aparato.
        foreach ($empleados as $empleado) {
            $this->calc->recalcularDia($empleado, $fecha);
        }

        $dias = AttendanceDay::with('incidence.type')
            ->whereIn('employee_id', $empleados->pluck('id'))
            ->whereDate('fecha', $fecha->toDateString())
            ->get()->keyBy('employee_id');

        return Inertia::render('Personal/Asistencia', [
            'fecha' => $fecha->toDateString(),
            'filas' => $empleados->map(function ($e) use ($dias) {
                $dia = $dias[$e->id] ?? null;

                return [
                    'empleado' => $e->only(['id', 'nombre', 'puesto']),
                    'dia' => $dia,
                    // Las HORAS se formatean AQUÍ, en la zona de la aplicación, y no en
                    // el navegador: Eloquent serializa a UTC, así que una checada de las
                    // 09:00 viaja como "15:00Z". Formatearla con la zona del navegador la
                    // haría depender de cómo tenga configurada su computadora quien mire
                    // — inaceptable en un registro de jornada.
                    'entrada_hora' => $dia?->entrada?->format('H:i'),
                    'salida_hora' => $dia?->salida?->format('H:i'),
                ];
            })->values(),
            'branches' => $this->branchesVisibles($user),
            'branchLocked' => ! $user->seesAllBranches(),
            'tolerancia_min' => $this->calc->toleranciaMin(),
        ]);
    }

    /** Semana: horas por empleado contra el tope legal, con el veredicto de cumplimiento. */
    public function semana(Request $request): Response
    {
        $this->autorizado();
        $user = Auth::user();
        $branchId = $user->scopedBranch($request->input('branch_id'));
        $dia = Carbon::parse($request->input('fecha', now()->toDateString()));

        $empleados = Employee::vigentes()
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
            ->orderBy('nombre')->get();

        $filas = $empleados->map(fn ($e) => [
            'empleado' => $e->only(['id', 'nombre', 'puesto']),
            'resumen' => $this->calc->resumenSemana($e, $dia),
        ])->values();

        return Inertia::render('Personal/Semana', [
            'fecha' => $dia->toDateString(),
            'filas' => $filas,
            'branches' => $this->branchesVisibles($user),
            'branchLocked' => ! $user->seesAllBranches(),
        ]);
    }

    /**
     * Corrección manual de una checada.
     *
     * NO edita el evento original: inserta uno `manual` con motivo obligatorio. Un
     * renglón que se puede reescribir sin rastro no prueba nada ante una inspección.
     */
    public function corregir(Request $request, Employee $employee)
    {
        $this->autorizado();
        $this->autorizarUnidad((int) $employee->branch_id);

        $data = $request->validate([
            'occurred_at' => ['required', 'date'],
            'direction' => ['required', Rule::in(['in', 'out'])],
            'motivo' => ['required', 'string', 'max:160'],
        ]);

        $momento = Carbon::parse($data['occurred_at']);

        $this->ingest->ingest(new RawPunch(
            occurredAt: $momento,
            branchId: (int) $employee->branch_id,
            source: 'manual',
            employeeId: $employee->id,
            direction: $data['direction'],
            motivo: $data['motivo'],
            createdBy: Auth::id(),
        ));

        $this->bitacora('ATTENDANCE_ADJUSTED',
            "Checada manual de #{$employee->id} ({$employee->nombre}) el "
            .$momento->format('Y-m-d H:i').' ('.$data['direction'].'): '.$data['motivo'], $request);

        return back()->with('success', 'Checada registrada y día recalculado.');
    }

    /** Incidencias: vacaciones, incapacidades, permisos. */
    public function incidencias(Request $request): Response
    {
        $this->autorizado();
        $user = Auth::user();
        $branchId = $user->scopedBranch($request->input('branch_id'));

        $empleados = Employee::vigentes()
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
            ->orderBy('nombre')->get(['id', 'nombre', 'puesto', 'branch_id']);

        return Inertia::render('Personal/Incidencias', [
            'empleados' => $empleados,
            'tipos' => IncidenceType::where('activo', true)->orderBy('nombre')->get(),
            'incidencias' => Incidence::with('type:id,nombre,pagada', 'employee:id,nombre')
                ->whereIn('employee_id', $empleados->pluck('id'))
                ->orderByDesc('desde')->limit(200)->get(),
            'branches' => $this->branchesVisibles($user),
            'branchLocked' => ! $user->seesAllBranches(),
        ]);
    }

    public function guardarIncidencia(Request $request)
    {
        $this->autorizado();
        $data = $request->validate([
            'employee_id' => ['required', 'exists:employees,id'],
            'type_id' => ['required', 'exists:incidence_types,id'],
            'desde' => ['required', 'date'],
            'hasta' => ['required', 'date', 'after_or_equal:desde'],
            'folio' => ['nullable', 'string', 'max:40'],
            'notas' => ['nullable', 'string', 'max:200'],
        ]);

        $empleado = Employee::findOrFail($data['employee_id']);
        $this->autorizarUnidad((int) $empleado->branch_id);

        $incidencia = Incidence::create($data + ['created_by' => Auth::id()]);

        // Los días del rango cambian de estatus: se rehacen ya, no en un job nocturno.
        $this->calc->recalcularRango($empleado, Carbon::parse($data['desde']), Carbon::parse($data['hasta']));

        $this->bitacora('INCIDENCE_CREATED',
            "Incidencia #{$incidencia->id} de {$empleado->nombre}: {$data['desde']} a {$data['hasta']}", $request);

        return back()->with('success', 'Incidencia registrada.');
    }

    /**
     * BORRA UNA INCIDENCIA Y DEVUELVE LOS DÍAS A LA REALIDAD.
     *
     * ── POR QUÉ HACÍA FALTA ──────────────────────────────────────────────────────────
     * Hallado en el beta test (04-sep-2026): la pantalla de Incidencias sólo tenía
     * «Registrar». Una incidencia mal capturada —el empleado equivocado, el rango
     * equivocado, un folio de incapacidad que al final no existió— NO SE PODÍA CORREGIR
     * desde el sistema. Y no es un detalle cosmético: la incidencia MANDA sobre la falta,
     * así que una equivocada reescribe la asistencia de esos días y deja de haber forma de
     * volver atrás. Un registro de jornada que no se puede corregir tampoco se puede
     * defender ante una inspección (art. 132 LFT).
     *
     * ── LO QUE HACE ──────────────────────────────────────────────────────────────────
     *  1. Comprueba que la unidad del empleado está en el alcance de quien borra.
     *  2. Deja la incidencia COMPLETA escrita en la bitácora ANTES de borrarla. Una
     *     ausencia justificada es materia laboral: puede desaparecer de la pantalla, pero
     *     no del rastro. Quién la quitó, cuándo, y exactamente qué decía.
     *  3. Recalcula el rango. Sin esto los días se quedarían pintados como vacaciones para
     *     siempre, que es el error que este borrado viene a reparar.
     *
     * El recálculo va DESPUÉS del borrado y con el rango guardado de antemano: si se
     * recalculara primero, la incidencia todavía existiría y los días volverían a marcarse
     * como ausencia justificada.
     */
    public function cancelarIncidencia(Request $request, Incidence $incidencia)
    {
        $this->autorizado();

        $empleado = Employee::findOrFail($incidencia->employee_id);
        $this->autorizarUnidad((int) $empleado->branch_id);

        $desde = Carbon::parse($incidencia->desde);
        $hasta = Carbon::parse($incidencia->hasta);

        $this->bitacora('INCIDENCE_DELETED', sprintf(
            'Incidencia #%d borrada — empleado: %s; tipo: %s; del %s al %s; folio: %s; notas: %s',
            $incidencia->id,
            $empleado->nombre,
            $incidencia->type?->nombre ?? '(sin tipo)',
            $desde->toDateString(),
            $hasta->toDateString(),
            $incidencia->folio ?: '(sin folio)',
            $incidencia->notas ?: '(sin notas)',
        ), $request);

        $incidencia->delete();

        $this->calc->recalcularRango($empleado, $desde, $hasta);

        return back()->with('success', 'Incidencia borrada. Los días del rango se recalcularon.');
    }

    /** Catálogo de horarios, para asignarlos desde la pantalla de empleados. */
    public function horarios(): Response
    {
        $this->autorizado();

        return Inertia::render('Personal/Horarios', [
            'plantillas' => ScheduleTemplate::with('days')->orderBy('nombre')->get(),
            'dias' => ['Domingo', 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado'],
        ]);
    }

    /**
     * REGISTRO DE JORNADA para la autoridad (art. 132 LFT): membretado, por periodo,
     * un bloque por empleado con sus días y totales.
     *
     * Antes de armar la hoja se RECALCULA el rango completo desde los eventos: el
     * documento que se entrega a un inspector no puede depender de que alguien haya
     * abierto la pantalla de asistencia ese día.
     *
     * Se imprime por el diálogo del navegador (misma papelería que el resto), sin dompdf.
     */
    public function registroJornada(Request $request)
    {
        $this->autorizado();
        $user = Auth::user();
        $branchId = $user->scopedBranch($request->input('branch_id'));

        $desde = Carbon::parse($request->input('desde', now()->startOfMonth()->toDateString()))->startOfDay();
        $hasta = Carbon::parse($request->input('hasta', now()->toDateString()))->startOfDay();
        $maxDias = (int) config('jornada.registro_max_dias', 92);

        // Tope duro: un rango abierto recalcularía el histórico completo de toda la
        // plantilla dentro de una petición HTTP.
        abort_if($hasta->lt($desde) || $desde->diffInDays($hasta) > $maxDias, 422,
            'Periodo inválido (máximo 3 meses por petición).');

        $empleados = Employee::with('branch:id,name')
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
            ->orderBy('nombre')->get();

        $bloques = $empleados->map(function ($e) use ($desde, $hasta) {
            $this->calc->recalcularRango($e, $desde, $hasta);

            // whereDate en AMBOS extremos: `fecha` tiene cast `date`.
            $dias = AttendanceDay::where('employee_id', $e->id)
                ->whereDate('fecha', '>=', $desde->toDateString())
                ->whereDate('fecha', '<=', $hasta->toDateString())
                ->orderBy('fecha')->get();

            return [
                'empleado' => $e,
                'dias' => $dias,
                'total_min' => (int) $dias->sum('minutos_trabajados'),
                'extra_min' => (int) $dias->sum('minutos_extra'),
                'faltas' => $dias->where('status', 'falta')->count(),
            ];
        })->values();

        // Cada impresión deja rastro: es un documento que SALE del sistema.
        $this->bitacora('ATTENDANCE_REGISTER_PRINTED',
            'Registro de jornada '.$desde->toDateString().' a '.$hasta->toDateString(), $request);

        return view('print.attendance-register', [
            'branch' => $branchId ? Branch::find($branchId) : null,
            'bloques' => $bloques,
            'desde' => $desde->toDateString(),
            'hasta' => $hasta->toDateString(),
            'etiquetas' => [
                'ok' => 'Completa', 'retardo' => 'Retardo', 'falta' => 'Falta',
                'incompleto' => 'Sin salida', 'incidencia' => 'Incidencia', 'descanso' => 'Descanso',
                // El impreso del art. 132 se entrega a la autoridad laboral: no puede afirmar
                // una falta de un turno que todavía no termina.
                'pendiente' => 'En curso', 'presente' => 'En turno',
            ],
        ]);
    }

    private function validarEmpleado(Request $request, ?int $ignorarId = null): array
    {
        return $request->validate([
            'branch_id' => ['required', 'exists:branches,id'],
            'user_id' => ['nullable', 'exists:users,id', Rule::unique('employees', 'user_id')->ignore($ignorarId)],
            'nombre' => ['required', 'string', 'max:120'],
            'puesto' => ['required', 'string', 'max:80'],
            // 4 dígitos, como el PIN de cobro pero PROPIO. Único porque es lo que
            // identifica a la persona en el kiosco: dos empleados con el mismo PIN
            // serían un registro de jornada que no distingue quién checó.
            'pin' => ['nullable', 'digits:4', Rule::unique('employees', 'pin')->ignore($ignorarId)],
            // Vacío = «no cambies el PIN»; esta casilla es la única forma de quitarlo.
            'pin_quitar' => ['sometimes', 'boolean'],
            'nss' => ['nullable', 'string', 'max:11'],
            'curp' => ['nullable', 'string', 'max:18'],
            'rfc' => ['nullable', 'string', 'max:13'],
            'fecha_ingreso' => ['required', 'date'],
            'fecha_nacimiento' => ['nullable', 'date'],
            'notas' => ['nullable', 'string'],
        ]);
    }

    /**
     * El gate ya va en la ruta; se repite en el controlador por la misma razón que el
     * feature flag: una ruta que se mueva de grupo no debe perder su candado.
     */
    private function autorizado(): void
    {
        abort_unless(Auth::user()?->can('gestionar-personal'), 403);
    }

    /**
     * Guardia de unidad: nadie escribe fuera de su alcance. Se apoya en la fuente
     * única del scoping de la casa (`User::scopedBranch()`): null = ve todas.
     */
    private function autorizarUnidad(int $branchId): void
    {
        $alcance = Auth::user()->scopedBranch(null);

        abort_unless($alcance === null || $alcance === $branchId, 403, 'Esa unidad está fuera de su alcance.');
    }

    private function branchesVisibles(User $user)
    {
        return $user->seesAllBranches()
            ? Branch::where('active', true)->orderBy('name')->get(['id', 'name'])
            : Branch::whereKey($user->branch_id)->get(['id', 'name']);
    }

    private function bitacora(string $accion, string $descripcion, Request $request): void
    {
        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => $accion,
            'description' => $descripcion,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
    }
}
