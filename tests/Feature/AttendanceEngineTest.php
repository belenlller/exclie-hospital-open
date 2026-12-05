<?php

namespace Tests\Feature;

use App\Domain\Personal\RawPunch;
use App\Domain\Personal\Services\AttendanceCalcService;
use App\Domain\Personal\Services\AttendanceIngestService;
use App\Models\AttendanceDevice;
use App\Models\AttendanceEvent;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\EmployeeDeviceCredential;
use App\Models\EmployeeSchedule;
use App\Models\Incidence;
use App\Models\IncidenceType;
use App\Models\ScheduleTemplate;
use App\Models\ScheduleTemplateDay;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Motor de asistencia: de checadas crudas a horas, y de horas a cumplimiento.
 *
 * Lo que se prueba aquí es lo que se le enseña a una inspección, así que importa
 * tanto el número como su trazabilidad: que reenviar no infle horas, que un día sin
 * salida NO se complete solo, y que el exceso de extras se marque como infracción y
 * no se sume en silencio como un costo más de nómina.
 */
class AttendanceEngineTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private Employee $empleado;

    private AttendanceDevice $kiosco;

    /** Lunes, para que la semana empiece limpia. */
    private Carbon $lunes;

    protected function setUp(): void
    {
        parent::setUp();

        // `Setting` memoiza la tabla por PROCESO (static): con RefreshDatabase la BD se
        // revierte pero el cache no. Se limpia para que la tolerancia parta del config.
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setAccessible(true);
        $prop->setValue(null, null);

        $this->lunes = Carbon::parse('2026-08-24')->startOfDay(); // lunes
        $this->branch = Branch::create(['name' => 'Unidad Principal']);

        $this->empleado = Employee::create([
            'branch_id' => $this->branch->id,
            'nombre' => 'Enf. Demo Pérez',
            'puesto' => 'Enfermería',
            'pin' => '7788',
            'fecha_ingreso' => '2026-01-15',
            'activo' => true,
        ]);

        $this->kiosco = AttendanceDevice::create([
            'branch_id' => $this->branch->id,
            'nombre' => 'Kiosco mostrador',
            'tipo' => 'kiosk',
            'activo' => true,
        ]);
    }

    /** Horario de lunes a viernes, 9 a 18 con 60 min de comida → 8 h esperadas. */
    private function conHorario(string $entrada = '09:00', string $salida = '18:00', int $descanso = 60): void
    {
        $tpl = ScheduleTemplate::create(['nombre' => 'Administrativo 9-18', 'activo' => true]);

        foreach ([1, 2, 3, 4, 5] as $weekday) {
            ScheduleTemplateDay::create([
                'template_id' => $tpl->id, 'weekday' => $weekday,
                'entrada' => $entrada, 'salida' => $salida, 'descanso_min' => $descanso,
            ]);
        }

        EmployeeSchedule::create([
            'employee_id' => $this->empleado->id,
            'template_id' => $tpl->id,
            'vigente_desde' => '2026-01-15',
        ]);
    }

    private function ingest(): AttendanceIngestService
    {
        return app(AttendanceIngestService::class);
    }

    private function calc(): AttendanceCalcService
    {
        return app(AttendanceCalcService::class);
    }

    private function checar(string $hora, string $direction, ?Carbon $dia = null): ?AttendanceEvent
    {
        $momento = ($dia ?? $this->lunes)->copy()->setTimeFromTimeString($hora);

        return $this->ingest()->ingest(new RawPunch(
            occurredAt: $momento,
            branchId: $this->branch->id,
            source: 'kiosk',
            employeeId: $this->empleado->id,
            deviceId: $this->kiosco->id,
            direction: $direction,
        ));
    }

    private function dia(?Carbon $dia = null)
    {
        // whereDate por la misma razón que en el servicio: la columna guarda la
        // fecha con hora y comparar en crudo no encuentra nada.
        return $this->empleado->days()
            ->whereDate('fecha', ($dia ?? $this->lunes)->toDateString())->first();
    }

    // ── Ingesta ────────────────────────────────────────────────────────────────

    public function test_la_misma_checada_no_se_registra_dos_veces(): void
    {
        $this->assertNotNull($this->checar('09:00', 'in'));
        // Mismo aparato, misma persona, mismo segundo: es un REENVÍO, no una jornada más.
        $this->assertNull($this->checar('09:00', 'in'));

        $this->assertSame(1, AttendanceEvent::count());
    }

    public function test_el_kiosco_alterna_entrada_y_salida(): void
    {
        $svc = $this->ingest();

        $this->assertSame('in', $svc->siguienteDireccion($this->empleado, $this->lunes));
        $this->checar('09:00', 'in');
        $this->assertSame('out', $svc->siguienteDireccion($this->empleado, $this->lunes));
        $this->checar('18:00', 'out');
        $this->assertSame('in', $svc->siguienteDireccion($this->empleado, $this->lunes));
    }

    public function test_el_pin_identifica_al_empleado_solo_en_su_unidad(): void
    {
        $otra = Branch::create(['name' => 'Unidad Satélite']);

        $this->assertNotNull($this->ingest()->empleadoPorPin('7788', $this->branch->id));
        $this->assertNull($this->ingest()->empleadoPorPin('7788', $otra->id));
        $this->assertNull($this->ingest()->empleadoPorPin('0000', $this->branch->id));
    }

    public function test_un_empleado_dado_de_baja_ya_no_puede_checar(): void
    {
        $this->empleado->update(['fecha_baja' => '2026-08-01', 'activo' => false]);

        $this->assertNull($this->ingest()->empleadoPorPin('7788', $this->branch->id));
    }

    public function test_dos_toques_seguidos_en_el_lector_se_detectan_como_rebote(): void
    {
        $this->checar('09:00', 'in');

        $this->assertTrue($this->ingest()->esRebote(
            $this->empleado, $this->lunes->copy()->setTimeFromTimeString('09:00:30')
        ));
        $this->assertFalse($this->ingest()->esRebote(
            $this->empleado, $this->lunes->copy()->setTimeFromTimeString('09:30')
        ));
    }

    // ── Cálculo del día ────────────────────────────────────────────────────────

    public function test_calcula_la_jornada_descontando_el_descanso(): void
    {
        $this->conHorario();
        $this->checar('09:00', 'in');
        $this->checar('18:00', 'out');

        $dia = $this->dia();
        // 9 h entre checadas − 60 min de comida = 8 h.
        $this->assertSame(480, $dia->minutos_trabajados);
        $this->assertSame(0, $dia->minutos_extra);
        $this->assertSame('ok', $dia->status);
    }

    public function test_el_retardo_respeta_la_tolerancia(): void
    {
        $this->conHorario();
        $this->checar('09:08', 'in');   // dentro de los 10 min de tolerancia
        $this->checar('18:00', 'out');

        $this->assertSame(0, $this->dia()->retardo_min);
        $this->assertSame('ok', $this->dia()->status);
    }

    public function test_pasada_la_tolerancia_el_dia_queda_como_retardo(): void
    {
        $this->conHorario();
        $this->checar('09:25', 'in');
        $this->checar('18:00', 'out');

        $this->assertSame(25, $this->dia()->retardo_min);
        $this->assertSame('retardo', $this->dia()->status);
    }

    public function test_la_tolerancia_es_politica_de_la_casa_y_se_cambia_sin_tocar_codigo(): void
    {
        // La tolerancia NO es ley: administración la fija. Se prueba que el ajuste de
        // Configuración gana sobre el default del config, porque ese número lo va a
        // mover el hospital y no el implementador.
        Setting::set('personal_tolerancia_retardo_min', 30);

        $this->conHorario();
        $this->checar('09:25', 'in');
        $this->checar('18:00', 'out');

        $this->assertSame(30, $this->calc()->toleranciaMin());
        $this->assertSame(0, $this->dia()->retardo_min);
        $this->assertSame('ok', $this->dia()->status);
    }

    public function test_un_dia_sin_salida_queda_incompleto_y_no_se_inventa_la_hora(): void
    {
        $this->conHorario();
        $this->checar('09:00', 'in');

        $dia = $this->dia();
        $this->assertSame('incompleto', $dia->status);
        $this->assertNull($dia->salida, 'Inventar la salida sería fabricar prueba de jornada.');
        $this->assertSame(0, $dia->minutos_trabajados);
    }

    public function test_sin_checadas_en_dia_laboral_es_falta(): void
    {
        $this->conHorario();
        $this->calc()->recalcularDia($this->empleado, $this->lunes);

        $this->assertSame('falta', $this->dia()->status);
    }

    public function test_el_dia_sin_horario_es_descanso_no_falta(): void
    {
        $this->conHorario();                       // lunes a viernes
        $domingo = $this->lunes->copy()->subDay(); // 23-ago-2026
        $this->calc()->recalcularDia($this->empleado, $domingo);

        $this->assertSame('descanso', $this->dia($domingo)->status);
    }

    public function test_la_incidencia_manda_sobre_la_falta(): void
    {
        $this->conHorario();
        $tipo = IncidenceType::create(['nombre' => 'Vacaciones', 'pagada' => true]);
        Incidence::create([
            'employee_id' => $this->empleado->id, 'type_id' => $tipo->id,
            'desde' => $this->lunes->toDateString(), 'hasta' => $this->lunes->copy()->addDays(4)->toDateString(),
        ]);

        // Borde: el PRIMER día del rango. Con `where` crudo contra un cast `date` salía falta.
        $this->calc()->recalcularDia($this->empleado, $this->lunes);
        $this->assertSame('incidencia', $this->dia()->status, 'Unas vacaciones no son una falta.');

        // Y el ÚLTIMO día del rango, el otro borde.
        $ultimo = $this->lunes->copy()->addDays(4);
        $this->calc()->recalcularDia($this->empleado, $ultimo);
        $this->assertSame('incidencia', $this->dia($ultimo)->status);
    }

    public function test_el_turno_que_cruza_medianoche_no_se_corta(): void
    {
        $tpl = ScheduleTemplate::create(['nombre' => 'Turno nocturno', 'activo' => true]);
        ScheduleTemplateDay::create([
            'template_id' => $tpl->id, 'weekday' => 1,
            'entrada' => '20:00', 'salida' => '06:00', 'descanso_min' => 0,
        ]);
        EmployeeSchedule::create([
            'employee_id' => $this->empleado->id, 'template_id' => $tpl->id,
            'vigente_desde' => '2026-01-15',
        ]);

        $this->checar('20:00', 'in');
        $this->checar('06:00', 'out', $this->lunes->copy()->addDay());

        $this->calc()->recalcularDia($this->empleado, $this->lunes);

        $this->assertSame(600, $this->dia()->minutos_trabajados, '10 horas de turno.');
    }

    public function test_el_recalculo_es_idempotente(): void
    {
        $this->conHorario();
        $this->checar('09:00', 'in');
        $this->checar('18:00', 'out');

        $primero = $this->dia()->minutos_trabajados;
        $this->calc()->recalcularDia($this->empleado, $this->lunes);
        $this->calc()->recalcularDia($this->empleado, $this->lunes);

        $this->assertSame($primero, $this->dia()->minutos_trabajados);
        $this->assertSame(1, $this->empleado->days()->count(), 'Un renglón por día, no uno por cálculo.');
    }

    public function test_el_horario_aplica_desde_su_primer_dia_de_vigencia(): void
    {
        // Borde: la vigencia arranca EXACTAMENTE el día que se calcula. Comparar la
        // fecha en crudo contra un cast `date` lo dejaba fuera y el día salía como
        // descanso en lugar de jornada.
        $tpl = ScheduleTemplate::create(['nombre' => 'Nuevo horario', 'activo' => true]);
        ScheduleTemplateDay::create([
            'template_id' => $tpl->id, 'weekday' => 1,
            'entrada' => '09:00', 'salida' => '18:00', 'descanso_min' => 60,
        ]);
        EmployeeSchedule::create([
            'employee_id' => $this->empleado->id, 'template_id' => $tpl->id,
            'vigente_desde' => $this->lunes->toDateString(),
        ]);

        $this->checar('09:00', 'in');
        $this->checar('18:00', 'out');

        $this->assertSame(480, $this->dia()->minutos_trabajados);
        $this->assertSame('ok', $this->dia()->status);
    }

    public function test_una_checada_retroactiva_recalcula_su_propio_dia_no_el_de_hoy(): void
    {
        $this->conHorario();
        $viejo = $this->lunes->copy()->subWeeks(2); // también lunes

        $this->checar('09:00', 'in', $viejo);
        $this->checar('18:00', 'out', $viejo);

        $this->assertSame(480, $this->dia($viejo)->minutos_trabajados);
        $this->assertNull($this->dia(), 'El día de referencia no se tocó: se recalculó el DEL EVENTO.');
    }

    // ── Semana y cumplimiento legal ────────────────────────────────────────────

    public function test_el_tope_semanal_se_lee_por_anio_y_no_esta_quemado(): void
    {
        $calc = $this->calc();

        $this->assertSame(48, $calc->topeSemanalDe(2026));
        $this->assertSame(42, $calc->topeSemanalDe(2029));
        $this->assertSame(40, $calc->topeSemanalDe(2030));
        // Fuera del calendario hereda HACIA ATRÁS: la jornada no vuelve a subir.
        $this->assertSame(40, $calc->topeSemanalDe(2031));
        $this->assertSame(48, $calc->topeSemanalDe(2020));
    }

    public function test_las_extras_dentro_del_tope_van_al_doble(): void
    {
        $this->conHorario();
        // 2 h extra cada día, lunes a viernes = 10 h, bajo el tope de 12.
        foreach (range(0, 4) as $i) {
            $d = $this->lunes->copy()->addDays($i);
            $this->checar('09:00', 'in', $d);
            $this->checar('20:00', 'out', $d);
        }

        $r = $this->calc()->resumenSemana($this->empleado, $this->lunes);

        $this->assertSame(600, $r['minutos_extra']);      // 10 h
        $this->assertSame(600, $r['extra_dobles_min']);
        $this->assertSame(0, $r['extra_triples_min']);
        $this->assertFalse($r['excede_tope_semanal']);
    }

    public function test_lo_que_excede_el_tope_va_al_triple_y_se_marca_como_infraccion(): void
    {
        $this->conHorario();
        // 4 h extra cada día, lunes a viernes = 20 h: 12 al doble y 8 al triple.
        foreach (range(0, 4) as $i) {
            $d = $this->lunes->copy()->addDays($i);
            $this->checar('09:00', 'in', $d);
            $this->checar('22:00', 'out', $d);
        }

        $r = $this->calc()->resumenSemana($this->empleado, $this->lunes);

        $this->assertSame(1200, $r['minutos_extra']);
        $this->assertSame(720, $r['extra_dobles_min'], 'El tope son 12 h.');
        $this->assertSame(480, $r['extra_triples_min']);
        $this->assertTrue($r['excede_tope_semanal']);
        $this->assertTrue($r['excede_dias'], '5 días con extra; la ley permite 4.');
        $this->assertFalse($r['cumple']);
        $this->assertNotEmpty($r['alertas']);
    }

    public function test_prohibe_horas_extra_a_menores_de_edad(): void
    {
        $this->conHorario();
        $this->empleado->update(['fecha_nacimiento' => $this->lunes->copy()->subYears(17)->toDateString()]);

        $this->checar('09:00', 'in');
        $this->checar('20:00', 'out');

        $r = $this->calc()->resumenSemana($this->empleado, $this->lunes);

        $this->assertTrue($r['menor_con_extra']);
        $this->assertFalse($r['cumple']);
    }

    // ── Adopción de eventos huérfanos ──────────────────────────────────────────

    public function test_el_evento_de_un_aparato_sin_mapear_no_se_pierde_y_luego_se_adopta(): void
    {
        $lector = AttendanceDevice::create([
            'branch_id' => $this->branch->id, 'nombre' => 'ZKTeco quirófano',
            'tipo' => 'adms', 'serial' => 'SN-001', 'activo' => true,
        ]);

        // Llega una checada con un id que nadie ha mapeado todavía.
        $this->ingest()->ingest(new RawPunch(
            occurredAt: $this->lunes->copy()->setTimeFromTimeString('09:00'),
            branchId: $this->branch->id,
            source: 'adms',
            deviceId: $lector->id,
            externalId: '42',
            direction: 'in',
        ));

        $this->assertSame(1, AttendanceEvent::huerfanos()->count(), 'No se tira: es prueba de jornada.');

        $credencial = EmployeeDeviceCredential::create([
            'employee_id' => $this->empleado->id, 'device_id' => $lector->id, 'external_id' => '42',
        ]);
        $adoptados = $this->ingest()->adoptarHuerfanos($credencial);

        $this->assertSame(1, $adoptados);
        $this->assertSame(0, AttendanceEvent::huerfanos()->count());
        $this->assertNotNull($this->dia(), 'Al adoptarlo, su día se recalcula.');
    }

    public function test_la_credencial_resuelve_al_empleado_en_checadas_posteriores(): void
    {
        $lector = AttendanceDevice::create([
            'branch_id' => $this->branch->id, 'nombre' => 'ZKTeco', 'tipo' => 'adms',
            'serial' => 'SN-002', 'activo' => true,
        ]);
        EmployeeDeviceCredential::create([
            'employee_id' => $this->empleado->id, 'device_id' => $lector->id, 'external_id' => '7',
        ]);

        $evento = $this->ingest()->ingest(new RawPunch(
            occurredAt: $this->lunes->copy()->setTimeFromTimeString('09:00'),
            branchId: $this->branch->id, source: 'adms',
            deviceId: $lector->id, externalId: '7', direction: 'in',
        ));

        $this->assertSame($this->empleado->id, $evento->employee_id);
        $this->assertNotNull($lector->fresh()->last_seen_at, 'El aparato reporta que sigue vivo.');
    }

    public function test_la_biometria_nunca_se_guarda_solo_el_id_del_aparato(): void
    {
        // Candado estructural, no de comportamiento: si algún día alguien agrega una
        // columna para la plantilla de huella, esta prueba lo detiene. Guardarla vuelve
        // el dato SENSIBLE bajo la LFPDPPP y arrastra aviso de privacidad propio.
        $columnas = \Illuminate\Support\Facades\Schema::getColumnListing('employee_device_credentials');

        $this->assertSame(
            ['id', 'employee_id', 'device_id', 'external_id', 'created_at', 'updated_at'],
            $columnas,
        );
    }
}
