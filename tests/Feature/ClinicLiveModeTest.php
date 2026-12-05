<?php

namespace Tests\Feature;

use App\Models\AttendanceDevice;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\Setting;
use App\Models\User;
use App\Support\ClinicMode;
use Database\Seeders\ProductionBaseSeeder;
use Database\Seeders\HospitalPersonalDemoSeeder;
use Database\Seeders\DemoUsersSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * LA COMPUERTA «ESTA BASE YA TIENE DATOS REALES».
 *
 * Un sistema de demostración y uno en uso real son el mismo código con distinta postura.
 * Mientras es demostración conviene que entrar sea fácil: accesos rápidos en el login,
 * PINes sembrados, un kiosco que se crea solo. El día que entra la primera paciente de
 * verdad, esas tres facilidades son una puerta abierta.
 *
 * Lo que se prueba aquí NO es que los botones se oculten. Ocultar no protege: antes de
 * M-019 existía una bandera que escondía los accesos rápidos y las cuentas seguían
 * entrando con la contraseña sembrada, escribiéndola a mano. Se prueba lo que CIERRA.
 */
class ClinicLiveModeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setAccessible(true);
        $prop->setValue(null, null);
    }

    private function cuentaDemo(): User
    {
        return User::forceCreate([
            'name' => 'Demo', 'email' => 'demo@his.test', 'password' => Hash::make('password'),
            'role' => \App\Enums\UserRole::ADMIN, 'active' => true, 'is_demo' => true,
        ]);
    }

    private function cuentaReal(): User
    {
        return User::forceCreate([
            'name' => 'Persona real', 'email' => 'real@his.test', 'password' => Hash::make('secreto-de-verdad'),
            'role' => \App\Enums\UserRole::ADMIN, 'active' => true, 'is_demo' => false,
        ]);
    }

    // ── Lo que de verdad cierra ────────────────────────────────────────────────────

    public function test_en_uso_real_la_cuenta_de_demostracion_ya_no_entra_aunque_sepan_la_contrasena(): void
    {
        $this->cuentaDemo();
        Setting::set(ClinicMode::AJUSTE, true);

        $this->post('/login', ['email' => 'demo@his.test', 'password' => 'password'])
            ->assertSessionHasErrors('email');

        // Si esto falla, la cuenta de demostración abrió la puerta en una base con datos reales.
        $this->assertGuest();
        $this->assertDatabaseHas('audit_log', ['action' => 'LOGIN_BLOCKED_DEMO_ACCOUNT']);
    }

    public function test_en_uso_real_las_cuentas_de_la_clinica_siguen_entrando(): void
    {
        // La compuerta no puede dejar fuera a quien trabaja ahí.
        $this->cuentaReal();
        Setting::set(ClinicMode::AJUSTE, true);

        $this->post('/login', ['email' => 'real@his.test', 'password' => 'secreto-de-verdad'])
            ->assertSessionHasNoErrors();

        $this->assertAuthenticated();
    }

    public function test_en_demostracion_las_cuentas_de_prueba_siguen_sirviendo(): void
    {
        $this->cuentaDemo();
        Setting::set(ClinicMode::AJUSTE, false);

        $this->post('/login', ['email' => 'demo@his.test', 'password' => 'password'])
            ->assertSessionHasNoErrors();

        $this->assertAuthenticated();
    }

    public function test_las_cuentas_de_demostracion_no_se_borran_solo_dejan_de_abrir(): void
    {
        // La bitácora de quién hizo qué las referencia: borrarlas rompería el histórico.
        $demo = $this->cuentaDemo();
        Setting::set(ClinicMode::AJUSTE, true);

        $this->post('/login', ['email' => 'demo@his.test', 'password' => 'password']);

        $this->assertNotNull($demo->fresh(), 'La cuenta se borró: el histórico queda huérfano');
    }

    public function test_en_uso_real_la_sesion_ya_abierta_de_una_cuenta_demo_se_cierra(): void
    {
        // bloquear el login no basta. Una pestaña abierta o la cookie «recordarme»
        // de la cuenta demo (contraseña publicada en el bundle) seguiría dentro con PHI real.
        $demo = $this->cuentaDemo();
        Setting::set(ClinicMode::AJUSTE, true);

        $this->actingAs($demo)->get('/dashboard')
            ->assertRedirect('/login')
            ->assertSessionHasErrors('email');

        $this->assertGuest();
        $this->assertDatabaseHas('audit_log', [
            'action' => 'SESSION_CLOSED_DEMO_ACCOUNT', 'user_id' => $demo->id,
        ]);
    }

    public function test_en_uso_real_la_sesion_demo_por_peticion_json_recibe_401(): void
    {
        $demo = $this->cuentaDemo();
        Setting::set(ClinicMode::AJUSTE, true);

        $this->actingAs($demo)->getJson('/pinned-patients')->assertUnauthorized();

        $this->assertGuest();
    }

    public function test_en_uso_real_la_sesion_de_una_cuenta_de_la_clinica_sigue_abierta(): void
    {
        $real = $this->cuentaReal();
        Setting::set(ClinicMode::AJUSTE, true);

        $this->actingAs($real)->get('/dashboard')->assertOk();

        $this->assertAuthenticatedAs($real);
    }

    public function test_en_demostracion_la_sesion_de_una_cuenta_demo_sigue_abierta(): void
    {
        $demo = $this->cuentaDemo();
        Setting::set(ClinicMode::AJUSTE, false);

        $this->actingAs($demo)->get('/dashboard')->assertOk();

        $this->assertAuthenticatedAs($demo);
    }

    // ── El seeder ──────────────────────────────────────────────────────────────────

    public function test_en_uso_real_el_seeder_de_demostracion_no_siembra_nada(): void
    {
        // Segunda cerradura además de la variable de entorno: sembrar personas y PINes
        // ficticios sobre una base con pacientes de verdad no se arregla después.
        $this->seed(ProductionBaseSeeder::class);
        Setting::set(ClinicMode::AJUSTE, true);

        $empleadosAntes = Employee::count();
        // En este hospital el seeder de demostración del personal es HospitalPersonalDemoSeeder.
        $this->seed(HospitalPersonalDemoSeeder::class);

        $this->assertSame($empleadosAntes, Employee::count(), 'El seeder de demostración sembró sobre una base real');
    }

    public function test_los_usuarios_que_siembra_quedan_marcados_como_demostracion(): void
    {
        // Si no quedaran marcados, la compuerta no sabría a quién cerrar.
        $this->seed(ProductionBaseSeeder::class);
        $this->seed(DemoUsersSeeder::class);

        $sinMarcar = User::where('email', 'like', '%@his.test')
            ->where('is_demo', false)->pluck('email')->all();

        $this->assertSame([], $sinMarcar, 'Cuentas sembradas sin marcar: '.implode(', ', $sinMarcar));
    }

    // ── El kiosco ──────────────────────────────────────────────────────────────────

    public function test_en_uso_real_el_kiosco_exige_un_aparato_dado_de_alta(): void
    {
        // Un kiosco que se autocrea es un punto de captura de jornada que nadie registró,
        // y la jornada es prueba legal (art. 132 LFT).
        Setting::set('personal_enabled', true);
        Setting::set(ClinicMode::AJUSTE, true);
        $unidad = Branch::create(['name' => 'Unidad sin kiosco', 'address' => 'x']);
        // Con PIN VÁLIDO: el aparato se resuelve después de identificar a la persona, así
        // que con un PIN inventado la petición muere antes y no probaría nada.
        Employee::create([
            'nombre' => 'Persona con PIN', 'branch_id' => $unidad->id, 'puesto' => 'Prueba',
            'pin' => '4321', 'fecha_ingreso' => now()->subYear()->toDateString(), 'activo' => true,
        ]);

        $this->post('/checador/punch', ['pin' => '4321', 'branch_id' => $unidad->id])
            ->assertStatus(409);

        $this->assertSame(0, AttendanceDevice::where('branch_id', $unidad->id)->count());
    }

    public function test_en_demostracion_el_kiosco_se_crea_solo_para_que_la_pantalla_sirva(): void
    {
        Setting::set('personal_enabled', true);
        Setting::set(ClinicMode::AJUSTE, false);
        $unidad = Branch::create(['name' => 'Unidad demo', 'address' => 'x']);
        Employee::create([
            'nombre' => 'Persona demo', 'branch_id' => $unidad->id, 'puesto' => 'Prueba',
            'pin' => '4321', 'fecha_ingreso' => now()->subYear()->toDateString(), 'activo' => true,
        ]);

        $this->post('/checador/punch', ['pin' => '4321', 'branch_id' => $unidad->id])
            ->assertSuccessful();

        // Y el aparato quedó dado de alta solo, que es lo cómodo en demostración.
        $this->assertSame(1, AttendanceDevice::where('branch_id', $unidad->id)->count());
    }

    // ── La pantalla ────────────────────────────────────────────────────────────────

    public function test_el_login_deja_de_ofrecer_los_accesos_rapidos(): void
    {
        Setting::set(ClinicMode::AJUSTE, true);

        $props = $this->get('/login')->assertOk()->viewData('page')['props'];

        $this->assertFalse($props['quickAccess']);
    }

    public function test_la_compuerta_se_enciende_desde_configuracion_pero_no_se_apaga(): void
    {
        // Encenderla es una decisión de la clínica y tiene que poder tomarse sin un
        // despliegue. Apagarla volvería a abrir las cuentas de demostración sobre una base
        // con pacientes: eso no se hace desde una pantalla.
        $admin = User::forceCreate([
            'name' => 'Admin', 'email' => 'admin@compuerta.test', 'password' => Hash::make('x'),
            'role' => \App\Enums\UserRole::ADMIN, 'active' => true,
        ]);

        // El formulario manda todas sus banderas juntas; aquí se replica tal cual.
        $banderas = [
            'worklist_enabled' => true, 'quirofano_enabled' => true,
            'expediente_qx_enabled' => true, 'inventario_avanzado_enabled' => true,
            'residente_ia_enabled' => false,
        ];

        $this->actingAs($admin)
            ->put('/configuracion/sistema', $banderas + ['clinic_live' => true])
            ->assertSessionHasNoErrors();
        $this->assertTrue(ClinicMode::esReal(), 'No se pudo encender desde Configuración');

        $this->actingAs($admin)->put('/configuracion/sistema', $banderas + ['clinic_live' => false]);
        $this->assertTrue(ClinicMode::esReal(), 'Se apagó desde la pantalla: eso reabre las cuentas de demostración');
    }

    public function test_por_omision_el_sistema_nace_en_modo_demostracion(): void
    {
        // Nacer en «uso real» dejaría fuera a cualquier instalación nueva desde el minuto
        // uno; la decisión de cerrar es de la clínica y se toma a conciencia.
        $this->assertTrue(ClinicMode::esDemostracion());
        $this->assertFalse(ClinicMode::esReal());
    }

    // ── no hay «uso real» con los adjuntos en el disco efímero ───────────────

    private function adminConBanderas(): array
    {
        $admin = User::forceCreate([
            'name' => 'Admin', 'email' => 'admin@disco.test', 'password' => Hash::make('x'),
            'role' => \App\Enums\UserRole::ADMIN, 'active' => true,
        ]);

        return [$admin, [
            'worklist_enabled' => true, 'quirofano_enabled' => false,
            'expediente_qx_enabled' => true, 'inventario_avanzado_enabled' => true,
            'residente_ia_enabled' => false,
        ]];
    }

    public function test_en_cloud_run_con_adjuntos_en_disco_local_no_se_puede_declarar_uso_real(): void
    {
        // Cloud Run siempre define K_SERVICE. Con UPLOADS_DISK sin fijar, el expediente
        // subido se borraría en la siguiente revisión: declarar «datos reales» así es
        // prometer un expediente que el servidor no va a conservar.
        putenv('K_SERVICE=exclie-hospital');
        config(['filesystems.uploads_disk' => 'local']);
        try {
            [$admin, $banderas] = $this->adminConBanderas();
            Setting::set('worklist_enabled', false);
            $this->actingAs($admin)
                ->put('/configuracion/sistema', $banderas + ['clinic_live' => true])
                ->assertSessionHasErrors('clinic_live');

            $this->assertFalse(ClinicMode::esReal());
            // Se rechaza el formulario entero, no a medias.
            $this->assertFalse((bool) Setting::query()->where('key', 'worklist_enabled')->value('value'));
        } finally {
            putenv('K_SERVICE');
        }
    }

    public function test_en_cloud_run_con_adjuntos_en_la_nube_si_se_puede_declarar_uso_real(): void
    {
        putenv('K_SERVICE=exclie-hospital');
        config([
            'filesystems.uploads_disk' => 'gcs',
            'filesystems.disks.gcs.driver' => 'gcs',
        ]);
        try {
            [$admin, $banderas] = $this->adminConBanderas();
            $this->actingAs($admin)
                ->put('/configuracion/sistema', $banderas + ['clinic_live' => true])
                ->assertSessionHasNoErrors();

            $this->assertTrue(ClinicMode::esReal());
        } finally {
            putenv('K_SERVICE');
        }
    }

    public function test_en_desarrollo_el_disco_local_no_estorba(): void
    {
        // En la máquina de desarrollo el disco local sí persiste: no hay nada que proteger.
        putenv('K_SERVICE');
        config(['filesystems.uploads_disk' => 'local']);
        $this->assertFalse(ClinicMode::adjuntosEnDiscoEfimero());
    }
}
