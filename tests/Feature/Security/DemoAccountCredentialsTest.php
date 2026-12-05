<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\AccessProfile;
use App\Models\Branch;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\ResetPasswordNotification;
use App\Support\ClinicMode;
use Database\Seeders\AccessProfileSeeder;
use Database\Seeders\DemoUsersSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

/**
 * Revisión de seguridad 2026-11-25 (pendientes del agente de cuentas y portal).
 *
 *  1. Las cuentas demo se sembraban con la contraseña que estuvo en el JS público del login.
 *     Ahora nacen con una aleatoria y desconocida, el seeder rota la pública de las ya
 *     sembradas, `demo:rotar-contrasenas` rota todas, y una cuenta demo no cambia su
 *     contraseña (ni por su perfil ni por Configuración → Usuarios), no da de alta cuentas y
 *     no toca cuentas reales. Los accesos rápidos siguen entrando sin contraseña.
 *  2. «¿Olvidaste tu contraseña?» de una cuenta demo ya no manda el enlace (su dominio es de
 *     un tercero real); la respuesta al usuario es la misma.
 *
 * Datos ficticios.
 */
class DemoAccountCredentialsTest extends TestCase
{
    use RefreshDatabase;

    private Branch $unidad;

    protected function setUp(): void
    {
        parent::setUp();
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setAccessible(true);
        $prop->setValue(null, null);

        $this->unidad = Branch::factory()->create(['name' => 'Unidad de prueba']);
    }

    private function cuenta(bool $demo, string $email, string $password = 'secreto-ficticio', UserRole $rol = UserRole::ADMIN): User
    {
        return User::forceCreate([
            'name' => $demo ? 'Cuenta de demostración' : 'Cuenta real ficticia',
            'email' => $email, 'password' => Hash::make($password), 'role' => $rol,
            'branch_id' => $this->unidad->id, 'is_demo' => $demo, 'active' => true,
        ]);
    }

    // ── 1 · contraseñas desconocidas ─────────────────────────────────────────────────

    public function test_el_seeder_siembra_las_cuentas_demo_sin_la_contrasena_publica(): void
    {
        $this->seed(DemoUsersSeeder::class);

        $demo = User::where('is_demo', true)->get();
        $this->assertCount(9, $demo);
        foreach ($demo as $u) {
            $this->assertFalse(Hash::check('password', $u->password), "{$u->email} sigue con la contraseña pública");
        }
        $this->post('/login', ['email' => 'admin@his.test', 'password' => 'password'])->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_los_accesos_rapidos_siguen_entrando_sin_contrasena(): void
    {
        config(['app.login_quick_access' => true]);
        $this->seed(DemoUsersSeeder::class);

        $this->post('/login/rapido', ['email' => 'medico@his.test'])->assertRedirect();
        $this->assertAuthenticatedAs(User::where('email', 'medico@his.test')->first());
    }

    public function test_el_seeder_rota_la_contrasena_publica_de_una_cuenta_demo_ya_sembrada_y_nada_mas(): void
    {
        $vieja = $this->cuenta(true, 'admin@his.test', 'password');
        $ajustada = $this->cuenta(true, 'medico@his.test', 'otra-que-puso-la-casa', UserRole::MEDICO);
        $real = $this->cuenta(false, 'real@ejemplo.test', 'password');

        $this->seed(DemoUsersSeeder::class);

        $this->assertFalse(Hash::check('password', $vieja->fresh()->password));
        $this->assertTrue(Hash::check('otra-que-puso-la-casa', $ajustada->fresh()->password), 'no se pisa una contraseña puesta a propósito');
        $this->assertTrue(Hash::check('password', $real->fresh()->password), 'una cuenta real no se toca');
    }

    public function test_la_orden_de_rotacion_ensaya_por_defecto_y_rota_solo_cuentas_demo(): void
    {
        $demo = $this->cuenta(true, 'admin@his.test', 'password');
        $otraDemo = $this->cuenta(true, 'medico@his.test', 'otra-conocida', UserRole::MEDICO);
        $real = $this->cuenta(false, 'real@ejemplo.test', 'password');

        $this->artisan('demo:rotar-contrasenas')->expectsOutputToContain('Ensayo: 2')->assertSuccessful();
        $this->assertTrue(Hash::check('password', $demo->fresh()->password), 'el ensayo no cambia nada');

        $this->artisan('demo:rotar-contrasenas', ['--ejecutar' => true])->expectsOutputToContain('2 cuenta(s)')->assertSuccessful();
        $this->assertFalse(Hash::check('password', $demo->fresh()->password));
        $this->assertFalse(Hash::check('otra-conocida', $otraDemo->fresh()->password));
        $this->assertTrue(Hash::check('password', $real->fresh()->password));
        $this->assertDatabaseHas('audit_log', ['action' => 'DEMO_PASSWORDS_ROTATED']);
    }

    public function test_una_cuenta_demo_no_cambia_su_contrasena_y_una_real_si(): void
    {
        $demo = $this->cuenta(true, 'demo@ejemplo.test');
        $this->actingAs($demo)->put('/configuracion/contrasena', [
            'current_password' => 'secreto-ficticio', 'password' => 'nueva-ficticia-1', 'password_confirmation' => 'nueva-ficticia-1',
        ])->assertSessionHasErrors('password');
        $this->assertTrue(Hash::check('secreto-ficticio', $demo->fresh()->password));

        $real = $this->cuenta(false, 'real@ejemplo.test');
        $this->actingAs($real)->put('/configuracion/contrasena', [
            'current_password' => 'secreto-ficticio', 'password' => 'nueva-ficticia-1', 'password_confirmation' => 'nueva-ficticia-1',
        ])->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check('nueva-ficticia-1', $real->fresh()->password));
    }

    public function test_el_admin_demo_no_se_pone_contrasena_ni_da_de_alta_ni_toca_cuentas_reales(): void
    {
        $this->seed(AccessProfileSeeder::class);
        $adminDemo = $this->cuenta(true, 'admin@his.test');
        $otraDemo = $this->cuenta(true, 'medico@his.test', 'secreto-ficticio', UserRole::MEDICO);
        $real = $this->cuenta(false, 'real@ejemplo.test');
        $base = ['role' => UserRole::ADMIN->value, 'show_kpis' => false, 'active' => true];

        // Su propia contraseña, por Configuración y por Catálogos.
        foreach (['/configuracion/usuarios', '/catalogs/users'] as $ruta) {
            $this->actingAs($adminDemo)->post($ruta, $base + [
                'id' => $adminDemo->id, 'name' => 'x', 'email' => 'admin@his.test', 'password' => 'tomada-ficticia',
            ])->assertSessionHasErrors('email');
        }
        $this->assertTrue(Hash::check('secreto-ficticio', $adminDemo->fresh()->password));

        // Alta de una cuenta (nacería NO demo: sobreviviría al cierre de los accesos).
        $this->actingAs($adminDemo)->post('/configuracion/usuarios', $base + [
            'name' => 'Intrusa', 'email' => 'intrusa@ejemplo.test', 'password' => 'tomada-ficticia',
        ])->assertSessionHasErrors('email');
        $this->assertDatabaseMissing('users', ['email' => 'intrusa@ejemplo.test']);

        // La cuenta real: datos, permisos y perfil.
        $this->actingAs($adminDemo)->post('/configuracion/usuarios', $base + [
            'id' => $real->id, 'name' => 'Cambiada', 'email' => 'real@ejemplo.test', 'active' => false,
        ])->assertSessionHasErrors('email');
        $this->actingAs($adminDemo)->put("/configuracion/usuarios/{$real->id}/permisos", ['overrides' => ['menu.finanzas|ver' => 'off']])
            ->assertSessionHasErrors('overrides');
        $this->actingAs($adminDemo)->put("/perfiles/usuarios/{$real->id}", ['access_profile_id' => AccessProfile::where('slug', 'medico')->value('id')]);
        $real->refresh();
        $this->assertTrue($real->active);
        $this->assertSame('Cuenta real ficticia', $real->name);
        $this->assertNull($real->access_profile_id);
        $this->assertDatabaseMissing('user_view_overrides', ['user_id' => $real->id]);

        // Otra cuenta demo sin contraseña ni correo nuevo: sí (la demo sigue enseñando la pantalla).
        $this->actingAs($adminDemo)->post('/configuracion/usuarios', $base + [
            'id' => $otraDemo->id, 'name' => 'Dr. Renombrado', 'email' => 'medico@his.test', 'role' => UserRole::MEDICO->value,
        ])->assertSessionHasNoErrors();
        $this->assertSame('Dr. Renombrado', $otraDemo->fresh()->name);
        $this->actingAs($adminDemo)->post('/configuracion/usuarios', $base + [
            'id' => $otraDemo->id, 'name' => 'Dr. Renombrado', 'email' => 'mio@ejemplo.test', 'role' => UserRole::MEDICO->value,
        ])->assertSessionHasErrors('email');
        $this->assertSame('medico@his.test', $otraDemo->fresh()->email);
    }

    public function test_un_admin_real_sigue_administrando_cuentas(): void
    {
        $this->seed(AccessProfileSeeder::class);
        $admin = $this->cuenta(false, 'jefe@ejemplo.test');
        $admin->forceFill(['access_profile_id' => AccessProfile::where('slug', 'admin')->value('id')])->save();
        $base = ['role' => UserRole::ADMIN->value, 'show_kpis' => false, 'active' => true];

        $this->actingAs($admin)->post('/configuracion/usuarios', $base + [
            'name' => 'Nueva ficticia', 'email' => 'nueva@ejemplo.test', 'password' => 'secreto-ficticio-2',
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('users', ['email' => 'nueva@ejemplo.test']);
    }

    public function test_el_admin_demo_sin_base_demo_ya_no_se_trata_como_demo(): void
    {
        // Con datos reales la cuenta demo ni siquiera entra; la regla de cuentas aplica a demo en demo.
        Setting::set(ClinicMode::AJUSTE, true);
        $this->assertNull(\App\Support\DemoOutbound::bloqueoDeCuentas($this->cuenta(true, 'x@ejemplo.test'), null, true));
    }

    // ── 2 · sin correo de restablecimiento a cuentas demo ────────────────────────────

    public function test_olvide_mi_contrasena_no_manda_correo_a_una_cuenta_demo_y_responde_igual(): void
    {
        Notification::fake();
        $demo = $this->cuenta(true, 'admin@his.test');
        $real = $this->cuenta(false, 'real@ejemplo.test');

        $rDemo = $this->post('/forgot-password', ['email' => 'admin@his.test']);
        $rReal = $this->post('/forgot-password', ['email' => 'real@ejemplo.test']);
        $rNadie = $this->post('/forgot-password', ['email' => 'nadie@ejemplo.test']);

        Notification::assertNotSentTo($demo, ResetPasswordNotification::class);
        Notification::assertSentTo($real, ResetPasswordNotification::class);
        $this->assertSame($rReal->getSession()->get('status'), $rDemo->getSession()->get('status'));
        $this->assertSame($rNadie->getSession()->get('status'), $rDemo->getSession()->get('status'));
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => 'admin@his.test']);
    }

    public function test_un_token_viejo_no_le_cambia_la_contrasena_a_una_cuenta_demo(): void
    {
        $demo = $this->cuenta(true, 'admin@his.test');
        $token = Password::broker()->createToken($demo);

        $this->post('/reset-password', [
            'token' => $token, 'email' => 'admin@his.test',
            'password' => 'tomada-ficticia', 'password_confirmation' => 'tomada-ficticia',
        ])->assertSessionHasErrors('email');
        $this->assertTrue(Hash::check('secreto-ficticio', $demo->fresh()->password));

        $real = $this->cuenta(false, 'real@ejemplo.test');
        $tokenReal = Password::broker()->createToken($real);
        $this->post('/reset-password', [
            'token' => $tokenReal, 'email' => 'real@ejemplo.test',
            'password' => 'nueva-ficticia-1', 'password_confirmation' => 'nueva-ficticia-1',
        ])->assertRedirect(route('login'));
        $this->assertTrue(Hash::check('nueva-ficticia-1', $real->fresh()->password));
    }
}
