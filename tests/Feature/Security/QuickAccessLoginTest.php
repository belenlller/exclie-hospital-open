<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Setting;
use App\Models\User;
use App\Support\ClinicMode;
use App\Support\DemoQuickAccess;
use Database\Seeders\DemoUsersSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * A3 (revisión de seguridad 2026-11-23): LOS ACCESOS RÁPIDOS YA NO PUBLICAN CONTRASEÑAS.
 *
 * La lista de cuentas vivía en `Login.vue` con la contraseña en claro, dentro del JS público,
 * y la bandera nacía encendida. Aquí se prueba lo que cierra: la bandera nace apagada, la
 * pantalla solo recibe nombre y correo, y `/login/rapido` responde 403 en cuanto la bandera se
 * apaga o la clínica declara datos reales. Porte del HIS base.
 */
class QuickAccessLoginTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setAccessible(true);
        $prop->setValue(null, null);

        config(['app.login_quick_access' => true]);
        Branch::factory()->create(['name' => 'Unidad de prueba']);
        $this->seed(DemoUsersSeeder::class);
    }

    private function propsDelLogin(): array
    {
        return $this->get('/login')->assertOk()->viewData('page')['props'];
    }

    public function test_el_js_del_login_ya_no_trae_cuentas_ni_contrasenas(): void
    {
        $login = file_get_contents(resource_path('js/Pages/Auth/Login.vue'));

        foreach (array_keys(DemoQuickAccess::CUENTAS) as $correo) {
            $this->assertStringNotContainsString($correo, $login);
        }
        $this->assertDoesNotMatchRegularExpression("/password:\\s*'[^']+'/", $login);
        $this->assertStringContainsString('/login/rapido', $login);
    }

    public function test_por_omision_la_bandera_nace_apagada(): void
    {
        // Lo que dice config/app.php cuando el .env no menciona la variable.
        $antes = [getenv('LOGIN_QUICK_ACCESS'), $_ENV['LOGIN_QUICK_ACCESS'] ?? null, $_SERVER['LOGIN_QUICK_ACCESS'] ?? null];
        putenv('LOGIN_QUICK_ACCESS');
        unset($_ENV['LOGIN_QUICK_ACCESS'], $_SERVER['LOGIN_QUICK_ACCESS']);
        try {
            $config = require config_path('app.php');
            $this->assertFalse($config['login_quick_access']);
        } finally {
            if ($antes[0] !== false) {
                putenv('LOGIN_QUICK_ACCESS='.$antes[0]);
            }
            if ($antes[1] !== null) {
                $_ENV['LOGIN_QUICK_ACCESS'] = $antes[1];
            }
            if ($antes[2] !== null) {
                $_SERVER['LOGIN_QUICK_ACCESS'] = $antes[2];
            }
        }
    }

    public function test_en_demostracion_la_pantalla_recibe_nombre_y_correo_sin_contrasena(): void
    {
        $props = $this->propsDelLogin();

        $this->assertTrue($props['quickAccess']);
        $this->assertCount(count(DemoQuickAccess::CUENTAS), $props['testingAccounts']);
        foreach ($props['testingAccounts'] as $boton) {
            $this->assertSame(['name', 'email'], array_keys($boton));
            $this->assertArrayHasKey($boton['email'], DemoQuickAccess::CUENTAS);
        }
        $this->assertStringNotContainsString('password', json_encode($props['testingAccounts']));
    }

    public function test_el_boton_entra_sin_contrasena_y_queda_en_la_bitacora(): void
    {
        $this->post('/login/rapido', ['email' => 'admin@his.test'])
            ->assertRedirect('/dashboard');

        $admin = User::where('email', 'admin@his.test')->first();
        $this->assertAuthenticatedAs($admin);
        $this->assertTrue(AuditLog::where('user_id', $admin->id)
            ->where('action', 'LOGIN_SUCCESS')
            ->where('description', 'like', '%acceso rápido%')
            ->exists());
    }

    public function test_con_la_bandera_apagada_no_hay_lista_y_la_ruta_responde_403(): void
    {
        config(['app.login_quick_access' => false]);

        $props = $this->propsDelLogin();
        $this->assertFalse($props['quickAccess']);
        $this->assertSame([], $props['testingAccounts']);

        $this->post('/login/rapido', ['email' => 'admin@his.test'])->assertForbidden();
        $this->assertGuest();
    }

    public function test_con_datos_reales_no_hay_lista_y_la_ruta_responde_403_aunque_la_bandera_siga_puesta(): void
    {
        Setting::set(ClinicMode::AJUSTE, true);

        $props = $this->propsDelLogin();
        $this->assertFalse($props['quickAccess']);
        $this->assertSame([], $props['testingAccounts']);

        $this->post('/login/rapido', ['email' => 'admin@his.test'])->assertForbidden();
        $this->assertGuest();
    }

    public function test_la_ruta_no_abre_cuentas_reales_inactivas_ni_fuera_de_la_lista(): void
    {
        // Una cuenta real cualquiera: no está en la lista.
        User::forceCreate([
            'name' => 'Persona ficticia', 'email' => 'real@ejemplo.test', 'password' => Hash::make('secreto-ficticio'),
            'role' => UserRole::ADMIN, 'active' => true,
        ]);
        $this->post('/login/rapido', ['email' => 'real@ejemplo.test'])->assertForbidden();

        // Una cuenta de la lista que la clínica convirtió en real: ya no es de demostración.
        User::where('email', 'medico@his.test')->update(['is_demo' => false]);
        $this->post('/login/rapido', ['email' => 'medico@his.test'])->assertForbidden();

        // Una cuenta demo dada de baja.
        User::where('email', 'almacen@his.test')->update(['active' => false]);
        $this->post('/login/rapido', ['email' => 'almacen@his.test'])->assertForbidden();

        $this->assertGuest();

        // Y sus botones dejan de pintarse.
        $correos = array_column($this->propsDelLogin()['testingAccounts'], 'email');
        $this->assertNotContains('medico@his.test', $correos);
        $this->assertNotContains('almacen@his.test', $correos);
        $this->assertContains('admin@his.test', $correos);
    }
}
