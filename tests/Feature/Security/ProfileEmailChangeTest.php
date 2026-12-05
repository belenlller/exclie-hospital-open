<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * B4 (revisión de seguridad 2026-11-23): CAMBIAR EL CORREO PIDE LA CONTRASEÑA ACTUAL.
 *
 * El correo es la llave de «¿Olvidaste tu contraseña?». Con una sesión ajena abierta bastaba
 * cambiarlo en Configuración para quedarse con la cuenta; el cambio de contraseña ya pedía la
 * actual y este no.
 */
class ProfileEmailChangeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setAccessible(true);
        $prop->setValue(null, null);
    }

    private function cuenta(bool $demo = false): User
    {
        return User::forceCreate([
            'name' => 'Persona ficticia', 'email' => 'antes@ejemplo.test', 'password' => bcrypt('clave-ficticia-1'),
            'role' => UserRole::RECEPCION, 'active' => true, 'is_demo' => $demo,
        ]);
    }

    public function test_sin_la_contrasena_actual_el_correo_no_cambia(): void
    {
        $u = $this->cuenta();

        $this->actingAs($u)->put('/configuracion/perfil', ['email' => 'otro@ejemplo.test'])
            ->assertSessionHasErrors('current_password');

        $this->assertSame('antes@ejemplo.test', $u->fresh()->email);
    }

    public function test_con_una_contrasena_equivocada_el_correo_no_cambia(): void
    {
        $u = $this->cuenta();

        $this->actingAs($u)->put('/configuracion/perfil', ['email' => 'otro@ejemplo.test', 'current_password' => 'no-es-esta'])
            ->assertSessionHasErrors('current_password');

        $this->assertSame('antes@ejemplo.test', $u->fresh()->email);
    }

    public function test_con_la_contrasena_actual_el_correo_cambia_y_queda_asentado(): void
    {
        $u = $this->cuenta();

        $this->actingAs($u)->put('/configuracion/perfil', ['email' => 'nuevo@ejemplo.test', 'current_password' => 'clave-ficticia-1'])
            ->assertSessionHasNoErrors();

        $this->assertSame('nuevo@ejemplo.test', $u->fresh()->email);
        $this->assertTrue(AuditLog::where('user_id', $u->id)->where('action', 'USER_EMAIL_CHANGED')->exists());
    }

    public function test_una_cuenta_de_demostracion_no_cambia_su_correo(): void
    {
        // Su correo es el que abre su acceso rápido: cambiarlo dejaría la demo sin ese botón.
        $u = $this->cuenta(demo: true);

        $this->actingAs($u)->put('/configuracion/perfil', ['email' => 'mio@ejemplo.test', 'current_password' => 'clave-ficticia-1'])
            ->assertSessionHasErrors('email');

        $this->assertSame('antes@ejemplo.test', $u->fresh()->email);
    }
}
