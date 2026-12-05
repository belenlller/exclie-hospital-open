<?php

namespace Tests\Feature;

use App\Domain\Personal\Services\KioskThrottle;
use App\Enums\UserRole;
use App\Models\AttendanceEvent;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\EmployeeSchedule;
use App\Models\IncidenceType;
use App\Models\ScheduleTemplate;
use App\Models\ScheduleTemplateDay;
use App\Models\Setting;
use App\Models\User;
use Database\Seeders\PersonalCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Candados del módulo de Personal.
 *
 * Detrás de estas pantallas hay información laboral de compañeros de trabajo —NSS,
 * CURP, incapacidades—, así que lo que se prueba aquí no es que funcione, sino que NO
 * se abra: que el módulo apagado devuelva 404 (incluido el kiosco, que es ruta
 * pública), que quien no es administración no entre, y que nadie escriba fuera de su
 * unidad.
 *
 * ⚠️ Bloque propio de este repo: una instalación de este sistema tiene personal real.
 * Las pruebas de «bandera apagada por seeder» y de los tres límites del kiosco no
 * existen en un clon hermano de demostración — nacen de un hallazgo de auditoría
 * en ese clon, donde el seeder prendía la bandera en cada arranque del contenedor y
 * `/checador` quedó respondiendo 200 público en producción.
 */
class PersonalModuleTest extends TestCase
{
    use RefreshDatabase;

    private Branch $unidad;

    private Branch $satelite;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->olvidarSettings();
        Setting::set('personal_enabled', true);

        $this->unidad = Branch::create(['name' => 'Unidad Principal']);
        $this->satelite = Branch::create(['name' => 'Unidad Satélite']);

        $this->admin = User::create([
            'name' => 'Admin', 'email' => 'admin@test.local', 'password' => bcrypt('secret'),
            'role' => UserRole::ADMIN->value, 'branch_id' => $this->unidad->id, 'active' => true,
        ]);
    }

    /**
     * `Setting` memoiza la tabla por PROCESO (static): con RefreshDatabase la BD se
     * revierte pero el cache no.
     */
    private function olvidarSettings(): void
    {
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setAccessible(true);
        $prop->setValue(null, null);
    }

    private function usuario(UserRole $rol, ?Branch $branch = null): User
    {
        return User::create([
            'name' => 'U'.$rol->value,
            'email' => 'u'.$rol->value.'@test.local',
            'password' => bcrypt('secret'),
            'role' => $rol->value,
            'branch_id' => ($branch ?? $this->unidad)->id,
            'active' => true,
        ]);
    }

    private function empleado(Branch $branch, string $nombre = 'Enf. Prueba', string $pin = '1234'): Employee
    {
        return Employee::create([
            'branch_id' => $branch->id, 'nombre' => $nombre, 'puesto' => 'Enfermería',
            'pin' => $pin, 'fecha_ingreso' => '2026-01-10', 'activo' => true,
        ]);
    }

    // ── Bandera y permisos ─────────────────────────────────────────────────────

    public function test_con_el_modulo_apagado_las_rutas_devuelven_404(): void
    {
        Setting::set('personal_enabled', false);

        $this->actingAs($this->admin)->get('/personal')->assertNotFound();
        $this->actingAs($this->admin)->get('/personal/asistencia')->assertNotFound();
        $this->actingAs($this->admin)->get('/personal/registro-jornada')->assertNotFound();
        // El kiosco es ruta PÚBLICA: apagar el módulo tiene que cerrarla también,
        // en BACKEND, no solo ocultando el menú.
        $this->get('/checador')->assertNotFound();
        $this->postJson('/checador/punch', ['pin' => '1234', 'branch_id' => $this->unidad->id])
            ->assertNotFound();
    }

    /**
     * 🔴 REGLA PROPIA DE ESTE REPO (auditor, 2026-08-28). En instalación limpia el
     * módulo nace APAGADO: sembrar sus catálogos no abre el kiosco público.
     */
    public function test_el_seeder_del_modulo_no_enciende_la_bandera_y_el_kiosco_sigue_en_404(): void
    {
        // Punto de partida: instalación limpia, sin la bandera en la tabla.
        Setting::query()->where('key', 'personal_enabled')->delete();
        $this->olvidarSettings();

        $this->seed(PersonalCatalogSeeder::class);
        $this->olvidarSettings();

        $this->assertNull(Setting::get('personal_enabled'), 'El seeder NO debe escribir la bandera.');
        $this->assertGreaterThan(0, IncidenceType::count(), 'El catálogo sí se siembra: es lo único que le toca.');
        $this->assertGreaterThan(0, ScheduleTemplate::count());
        $this->get('/checador')->assertNotFound();
    }

    /**
     * Vigila la CAUSA del hallazgo, no el síntoma: en un clon hermano el kiosco quedó
     * público porque un seeder prendía la bandera, y los seeders corren en CADA
     * arranque del contenedor (`docker/entrypoint.sh`). Ningún seeder de este repo
     * puede encender banderas de módulos.
     */
    public function test_ningun_seeder_enciende_banderas_de_modulos(): void
    {
        $banderas = ['personal_enabled', 'quirofano_enabled', 'expediente_qx_enabled',
            'inventario_avanzado_enabled', 'worklist_enabled', 'residente_ia_enabled'];

        foreach (glob(database_path('seeders/*.php')) as $archivo) {
            $codigo = file_get_contents($archivo);
            foreach ($banderas as $bandera) {
                $this->assertDoesNotMatchRegularExpression(
                    '/Setting::set\(\s*[\'"]'.preg_quote($bandera, '/').'[\'"]/',
                    $codigo,
                    basename($archivo)." enciende `{$bandera}`. Los seeders corren en cada arranque "
                        .'del contenedor: la bandera se volvería a prender sola después de apagarla a mano.',
                );
            }
        }
    }

    /**
     * El módulo QUEDA ENCENDIDO en una instalación limpia (decisión de producto, 2026-08-29:
     * *«La clínica tampoco tiene la función de personal. Esa sí va»*).
     *
     * Lo enciende una MIGRACIÓN, no un seeder, y la diferencia es toda: la migración
     * corre UNA vez y queda asentada; un seeder corre en cada arranque del contenedor y
     * volvería a prender la bandera después de que administración la apagara. La regla
     * «ningún seeder enciende banderas» del caso de arriba sigue intacta y se verifica.
     *
     * Esta prueba NO toca la bandera: la lee tal como la dejaron las migraciones que
     * RefreshDatabase acaba de correr. Si alguien borra la migración, aquí truena.
     */
    public function test_una_instalacion_limpia_nace_con_personal_encendido_y_el_checador_responde(): void
    {
        $this->olvidarSettings();

        $this->assertTrue((bool) Setting::get('personal_enabled', false),
            'La migración 2026_08_29_170100_enable_personal_module debe dejar el módulo encendido.');

        // El kiosco existe (no 404) y se sirve sin sesión: es la tablet del mostrador.
        $this->get('/checador')->assertOk();
        // Y la pantalla de administración del módulo también está disponible.
        $this->actingAs($this->admin)->get('/personal')->assertOk();
    }

    /**
     * La condición que el auditor puso para encender la bandera: el kiosco es una ruta
     * PÚBLICA contra un PIN de 4 dígitos, así que no basta el límite por IP. Se verifica
     * que el bloqueo CRECIENTE POR PIN esté presente, porque es lo que hace que 10 000
     * combinaciones no se recorran con paciencia y varias IPs.
     */
    public function test_el_kiosco_publico_tiene_bloqueo_creciente_por_pin_ademas_del_limite_por_ip(): void
    {
        $codigo = file_get_contents(app_path('Domain/Personal/Services/KioskThrottle.php'));

        $this->assertStringContainsString('segundosBloqueoPin', $codigo);
        $this->assertStringContainsString('registrarFallo', $codigo);
        $this->assertTrue(method_exists(KioskThrottle::class, 'segundosBloqueoPin'),
            'Sin bloqueo creciente por PIN, encender la bandera publica un PIN de 4 dígitos.');
        $this->assertTrue(method_exists(KioskThrottle::class, 'registrarFallo'));
    }

    public function test_recepcion_no_entra_al_expediente_laboral(): void
    {
        $this->actingAs($this->usuario(UserRole::RECEPCION))->get('/personal')->assertForbidden();
    }

    public function test_el_cuerpo_medico_tampoco_entra(): void
    {
        $this->actingAs($this->usuario(UserRole::MEDICO))->get('/personal')->assertForbidden();
        $this->actingAs($this->usuario(UserRole::ENFERMERIA, $this->satelite))->get('/personal')->assertForbidden();
    }

    public function test_administracion_si_entra(): void
    {
        $this->actingAs($this->admin)->get('/personal')->assertOk();
    }

    // ── Alcance por unidad ─────────────────────────────────────────────────────

    public function test_quien_esta_casado_a_una_unidad_no_ve_el_personal_de_la_otra(): void
    {
        $this->empleado($this->unidad, 'Empleada Demo', '1111');
        $this->empleado($this->satelite, 'Del satélite', '2222');

        $administrativo = $this->usuario(UserRole::ADMINISTRATIVO, $this->unidad);

        $this->actingAs($administrativo)->get('/personal')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('branchLocked', true)
                ->has('empleados', 1)
                ->where('empleados.0.nombre', 'Empleada Demo'));
    }

    public function test_no_se_puede_dar_de_alta_personal_en_otra_unidad(): void
    {
        $administrativo = $this->usuario(UserRole::ADMINISTRATIVO, $this->unidad);

        $this->actingAs($administrativo)->post('/personal/empleados', [
            'branch_id' => $this->satelite->id,
            'nombre' => 'Colado', 'puesto' => 'X', 'fecha_ingreso' => '2026-01-01',
        ])->assertForbidden();

        $this->assertSame(0, Employee::count());
    }

    public function test_no_se_puede_editar_personal_de_otra_unidad(): void
    {
        $ajeno = $this->empleado($this->satelite, 'Del satélite', '3333');
        $administrativo = $this->usuario(UserRole::ADMINISTRATIVO, $this->unidad);

        $this->actingAs($administrativo)->put("/personal/empleados/{$ajeno->id}", [
            'branch_id' => $this->satelite->id,
            'nombre' => 'Cambiado', 'puesto' => 'X', 'fecha_ingreso' => '2026-01-01',
        ])->assertForbidden();

        $this->assertSame('Del satélite', $ajeno->fresh()->nombre);
    }

    // ── Reglas del expediente ──────────────────────────────────────────────────

    public function test_el_pin_del_checador_no_se_puede_repetir(): void
    {
        $this->empleado($this->unidad, 'Primero', '4444');

        $this->actingAs($this->admin)->post('/personal/empleados', [
            'branch_id' => $this->unidad->id, 'nombre' => 'Segundo',
            'puesto' => 'Recepción', 'pin' => '4444', 'fecha_ingreso' => '2026-02-01',
        ])->assertSessionHasErrors('pin');
    }

    /**
     * El PIN es la credencial con la que se registra la jornada de una persona: no
     * tiene por qué viajar al navegador de quien abre la lista de personal.
     */
    public function test_el_pin_no_viaja_al_navegador(): void
    {
        $this->empleado($this->unidad, 'Con PIN', '5151');

        $r = $this->actingAs($this->admin)->get('/personal');

        $r->assertOk();
        $r->assertDontSee('5151');
        $r->assertInertia(fn ($page) => $page->where('empleados.0.tiene_pin', true));
    }

    /**
     * Consecuencia directa de ocultarlo: como el formulario no puede precargarlo,
     * guardar con el campo vacío NO puede significar «bórralo».
     */
    public function test_editar_sin_tocar_el_pin_no_lo_borra(): void
    {
        $empleado = $this->empleado($this->unidad, 'Con PIN', '6161');

        $this->actingAs($this->admin)->put("/personal/empleados/{$empleado->id}", [
            'branch_id' => $this->unidad->id, 'nombre' => 'Con PIN',
            'puesto' => 'Jefa de enfermería', 'fecha_ingreso' => '2026-01-10',
            'pin' => null,
        ])->assertSessionHasNoErrors();

        $this->assertSame('6161', $empleado->fresh()->getAttribute('pin'));
        $this->assertSame('Jefa de enfermería', $empleado->fresh()->puesto);
    }

    public function test_quitar_el_pin_exige_pedirlo_explicitamente(): void
    {
        $empleado = $this->empleado($this->unidad, 'Con PIN', '6262');

        $this->actingAs($this->admin)->put("/personal/empleados/{$empleado->id}", [
            'branch_id' => $this->unidad->id, 'nombre' => 'Con PIN',
            'puesto' => 'Enfermería', 'fecha_ingreso' => '2026-01-10',
            'pin' => null, 'pin_quitar' => true,
        ])->assertSessionHasNoErrors();

        $this->assertNull($empleado->fresh()->getAttribute('pin'));
    }

    public function test_la_baja_conserva_el_expediente_pero_retira_el_pin(): void
    {
        $empleado = $this->empleado($this->unidad, 'Enf. Prueba', '7171');

        $this->actingAs($this->admin)->post("/personal/empleados/{$empleado->id}/baja", [
            'fecha_baja' => '2026-08-31', 'motivo_baja' => 'Renuncia voluntaria',
        ])->assertSessionHasNoErrors();

        $empleado->refresh();
        $this->assertFalse($empleado->activo);
        $this->assertNotNull($empleado->fecha_baja);
        $this->assertSame(1, Employee::count(), 'No se borra: su historial es prueba de jornada.');
        $this->assertNull($empleado->getAttribute('pin'), 'Quien ya no trabaja aquí no debe poder checar.');
    }

    public function test_cambiar_de_horario_abre_un_registro_nuevo_y_cierra_el_anterior(): void
    {
        $empleado = $this->empleado($this->unidad, 'Con horario', '9911');
        $viejo = ScheduleTemplate::create(['nombre' => 'Matutino', 'activo' => true]);
        $nuevo = ScheduleTemplate::create(['nombre' => 'Nocturno', 'activo' => true]);
        ScheduleTemplateDay::create(['template_id' => $viejo->id, 'weekday' => 1, 'entrada' => '08:00', 'salida' => '16:00']);
        ScheduleTemplateDay::create(['template_id' => $nuevo->id, 'weekday' => 1, 'entrada' => '20:00', 'salida' => '08:00']);

        EmployeeSchedule::create([
            'employee_id' => $empleado->id, 'template_id' => $viejo->id, 'vigente_desde' => '2026-01-10',
        ]);

        $this->actingAs($this->admin)->post("/personal/empleados/{$empleado->id}/horario", [
            'template_id' => $nuevo->id, 'vigente_desde' => '2026-08-24',
        ])->assertSessionHasNoErrors();

        $this->assertSame(2, $empleado->schedules()->count(), 'El horario viejo NO se pisa: se cierra.');
        // Antes del cambio manda el viejo; desde el día del cambio, el nuevo.
        $this->assertSame($viejo->id, $empleado->scheduleOn(new \DateTime('2026-08-23'))->template_id);
        $this->assertSame($nuevo->id, $empleado->scheduleOn(new \DateTime('2026-08-24'))->template_id);
    }

    // ── Corrección de checadas ─────────────────────────────────────────────────

    public function test_corregir_una_checada_agrega_un_evento_manual_y_deja_bitacora(): void
    {
        $empleado = $this->empleado($this->unidad);

        $this->actingAs($this->admin)->post("/personal/empleados/{$empleado->id}/checada", [
            'occurred_at' => '2026-08-24 09:00',
            'direction' => 'in',
            'motivo' => 'Olvidó checar la entrada',
        ])->assertSessionHasNoErrors();

        $evento = AttendanceEvent::firstOrFail();
        $this->assertSame('manual', $evento->source);
        $this->assertSame('Olvidó checar la entrada', $evento->motivo);
        $this->assertSame($this->admin->id, $evento->created_by);

        $this->assertTrue(
            AuditLog::where('action', 'ATTENDANCE_ADJUSTED')->exists(),
            'La corrección tiene que quedar en bitácora: es lo que la hace defendible.',
        );
    }

    public function test_la_correccion_exige_motivo(): void
    {
        $empleado = $this->empleado($this->unidad);

        $this->actingAs($this->admin)->post("/personal/empleados/{$empleado->id}/checada", [
            'occurred_at' => '2026-08-24 09:00', 'direction' => 'in',
        ])->assertSessionHasErrors('motivo');

        $this->assertSame(0, AttendanceEvent::count());
    }

    public function test_la_correccion_no_altera_el_evento_original(): void
    {
        $empleado = $this->empleado($this->unidad);

        $this->actingAs($this->admin)->post("/personal/empleados/{$empleado->id}/checada", [
            'occurred_at' => '2026-08-24 09:00', 'direction' => 'in', 'motivo' => 'Entrada olvidada',
        ]);
        $original = AttendanceEvent::firstOrFail();

        $this->actingAs($this->admin)->post("/personal/empleados/{$empleado->id}/checada", [
            'occurred_at' => '2026-08-24 18:00', 'direction' => 'out', 'motivo' => 'Salida olvidada',
        ]);

        $this->assertSame(2, AttendanceEvent::count(), 'Se AGREGA un evento; no se edita el anterior.');
        $this->assertEquals($original->occurred_at, $original->fresh()->occurred_at);
        $this->assertSame('in', $original->fresh()->direction);
    }

    // ── Kiosco ─────────────────────────────────────────────────────────────────

    public function test_el_kiosco_registra_la_checada_sin_sesion_iniciada(): void
    {
        $this->empleado($this->unidad, 'Enf. Kiosco', '5555');

        // Sin actingAs: la tablet del mostrador NO tiene sesión de usuario. La pantalla
        // abre y la checada entra igual — se autentica POR EVENTO con el PIN.
        $this->get('/checador')->assertOk();

        $this->postJson('/checador/punch', ['pin' => '5555', 'branch_id' => $this->unidad->id])
            ->assertOk()
            ->assertJson(['ok' => true, 'direccion' => 'in']);

        $this->assertSame(1, AttendanceEvent::count());
    }

    public function test_el_kiosco_rechaza_un_pin_de_otra_unidad(): void
    {
        $this->empleado($this->satelite, 'Del satélite', '6666');

        $this->postJson('/checador/punch', ['pin' => '6666', 'branch_id' => $this->unidad->id])
            ->assertStatus(422)
            // Mismo mensaje que un PIN inexistente: la respuesta no revela que el PIN
            // existe en otra unidad, o el kiosco sería un oráculo de PINes ajenos.
            ->assertJson(['ok' => false, 'mensaje' => 'PIN no reconocido en esta unidad.']);

        $this->assertSame(0, AttendanceEvent::count());
    }

    public function test_el_kiosco_alterna_entrada_y_salida_en_checadas_sucesivas(): void
    {
        $this->empleado($this->unidad, 'Enf. Kiosco', '7777');

        $this->postJson('/checador/punch', ['pin' => '7777', 'branch_id' => $this->unidad->id])
            ->assertJson(['direccion' => 'in']);

        // La segunda checada inmediata se trata como rebote del lector, no como salida:
        // se responde sin crear evento.
        $this->postJson('/checador/punch', ['pin' => '7777', 'branch_id' => $this->unidad->id])
            ->assertJson(['repetida' => true]);

        $this->assertSame(1, AttendanceEvent::count());
    }

    // ── Los tres candados del kiosco (endurecido para cliente vivo) ────────────

    /**
     * 🔴 El candado que el auditor exigió aquí: cambiar de IP ya NO reinicia el
     * contador. Un PIN concreto que falla y falla se apaga aunque cada intento venga
     * de una máquina distinta.
     */
    public function test_un_pin_que_falla_repetido_se_bloquea_aunque_cambie_la_ip(): void
    {
        $umbral = min(array_keys(config('jornada.kiosco.pin_bloqueo_por_fallos')));

        for ($i = 1; $i <= $umbral; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => "10.0.0.$i"])
                ->postJson('/checador/punch', ['pin' => '9999', 'branch_id' => $this->unidad->id])
                ->assertStatus(422);
        }

        // IP nueva y limpia, PIN castigado: 429, y sin revelar cuál candado se tocó.
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.250'])
            ->postJson('/checador/punch', ['pin' => '9999', 'branch_id' => $this->unidad->id])
            ->assertStatus(429);
    }

    /** El castigo escala: más fallos, más minutos apagado. */
    public function test_el_bloqueo_del_pin_es_creciente_y_el_acierto_lo_borra(): void
    {
        $throttle = app(KioskThrottle::class);
        $tramos = config('jornada.kiosco.pin_bloqueo_por_fallos');
        $umbrales = array_keys($tramos);
        sort($umbrales);

        foreach (range(1, $umbrales[0]) as $i) {
            $throttle->registrarFallo('4321', $this->unidad->id);
        }
        $primero = $throttle->segundosBloqueoPin('4321', $this->unidad->id);
        $this->assertGreaterThan(0, $primero);

        foreach (range($umbrales[0] + 1, $umbrales[1]) as $i) {
            $throttle->registrarFallo('4321', $this->unidad->id);
        }
        $this->assertGreaterThan($primero, $throttle->segundosBloqueoPin('4321', $this->unidad->id),
            'El segundo tramo tiene que castigar MÁS que el primero.');

        // Y quien de verdad se equivocó y luego acertó no arrastra castigo.
        $throttle->registrarAcierto('4321', $this->unidad->id);
        $this->assertSame(0, $throttle->segundosBloqueoPin('4321', $this->unidad->id));
    }

    /**
     * La capa que estorba a la ENUMERACIÓN: probar 0000, 0001, 0002… desde muchas IPs
     * hace fallar cada PIN una sola vez, así que ni el límite por IP ni el bloqueo por
     * PIN se enteran. El presupuesto de fallos de la unidad sí.
     */
    public function test_el_kiosco_se_enfria_cuando_la_unidad_acumula_fallos_de_muchos_pines(): void
    {
        $presupuesto = (int) config('jornada.kiosco.unidad_fallos');

        for ($i = 0; $i < $presupuesto; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '10.1.'.intdiv($i, 250).'.'.($i % 250 + 1)])
                ->postJson('/checador/punch', [
                    'pin' => str_pad((string) $i, 4, '0', STR_PAD_LEFT),
                    'branch_id' => $this->unidad->id,
                ])->assertStatus(422);
        }

        // PIN nuevo, IP nueva: el kiosco de esa unidad ya está enfriándose.
        $this->withServerVariables(['REMOTE_ADDR' => '10.9.9.9'])
            ->postJson('/checador/punch', ['pin' => '4242', 'branch_id' => $this->unidad->id])
            ->assertStatus(429);

        // Y el enfriamiento es POR UNIDAD: el kiosco de la otra sede sigue trabajando.
        $this->empleado($this->satelite, 'Del satélite', '8181');
        $this->withServerVariables(['REMOTE_ADDR' => '10.9.9.9'])
            ->postJson('/checador/punch', ['pin' => '8181', 'branch_id' => $this->satelite->id])
            ->assertOk();
    }

    public function test_el_kiosco_limita_los_intentos_desde_una_misma_ip(): void
    {
        $tope = (int) config('jornada.kiosco.ip_intentos');

        // PINes distintos para no toparse antes con el bloqueo por PIN, todos desde
        // la MISMA IP: lo que se está midiendo es la capa 1.
        for ($i = 0; $i < $tope; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '172.16.0.7'])
                ->postJson('/checador/punch', [
                    'pin' => str_pad((string) $i, 4, '0', STR_PAD_LEFT),
                    'branch_id' => $this->unidad->id,
                ])->assertStatus(422);
        }

        $this->withServerVariables(['REMOTE_ADDR' => '172.16.0.7'])
            ->postJson('/checador/punch', ['pin' => '3131', 'branch_id' => $this->unidad->id])
            ->assertStatus(429);
    }

    // ── Registro de jornada (art. 132) ─────────────────────────────────────────

    public function test_el_registro_de_jornada_sale_membretado_y_con_los_dias_del_periodo(): void
    {
        $empleado = $this->empleado($this->unidad, 'Enf. Registro', '8888');

        $this->actingAs($this->admin)
            ->post("/personal/empleados/{$empleado->id}/checada", [
                'occurred_at' => '2026-08-24 09:00', 'direction' => 'in', 'motivo' => 'alta de prueba',
            ]);
        $this->actingAs($this->admin)
            ->post("/personal/empleados/{$empleado->id}/checada", [
                'occurred_at' => '2026-08-24 18:00', 'direction' => 'out', 'motivo' => 'alta de prueba',
            ]);

        $r = $this->actingAs($this->admin)
            ->get('/personal/registro-jornada?desde=2026-08-24&hasta=2026-08-26');

        $r->assertOk();
        $r->assertSee('Registro de jornada laboral');
        $r->assertSee('art. 132');
        $r->assertSee('Enf. Registro');
        // Horas formateadas EN SERVIDOR: 09:00 es 09:00, no el "15:00Z" de la serialización UTC.
        $r->assertSee('09:00');
        $r->assertSee('18:00');
        // Y queda constancia de la impresión: es un documento que SALE del sistema.
        $this->assertTrue(AuditLog::where('action', 'ATTENDANCE_REGISTER_PRINTED')->exists());
    }

    public function test_el_registro_recalcula_el_rango_desde_los_eventos_antes_de_armarlo(): void
    {
        $empleado = $this->empleado($this->unidad, 'Enf. Recalculo', '8899');

        // Evento insertado por la puerta de ingesta pero con el día borrado a mano:
        // simula una tabla derivada desactualizada (o vaciada para reconstruir).
        $this->actingAs($this->admin)->post("/personal/empleados/{$empleado->id}/checada", [
            'occurred_at' => '2026-08-24 09:00', 'direction' => 'in', 'motivo' => 'alta',
        ]);
        $this->actingAs($this->admin)->post("/personal/empleados/{$empleado->id}/checada", [
            'occurred_at' => '2026-08-24 17:00', 'direction' => 'out', 'motivo' => 'alta',
        ]);
        $empleado->days()->delete();

        $this->actingAs($this->admin)
            ->get('/personal/registro-jornada?desde=2026-08-24&hasta=2026-08-25')
            ->assertOk()
            ->assertSee('17:00');

        $this->assertSame(2, $empleado->days()->count(), 'El rango se rehízo desde los eventos.');
    }

    public function test_el_registro_rechaza_periodos_de_mas_de_tres_meses(): void
    {
        $this->actingAs($this->admin)
            ->get('/personal/registro-jornada?desde=2026-01-01&hasta=2026-08-26')
            ->assertStatus(422);
    }
}
