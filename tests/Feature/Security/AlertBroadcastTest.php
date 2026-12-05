<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\Alert;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * B5 (revisión de seguridad 2026-11-23): NO CUALQUIERA PINTA UNA ALERTA EN LA CAMPANA DE TODOS.
 *
 * `POST /alerts` aceptaba de cualquier sesión una alerta «crítica» para todo el hospital o para un
 * puesto entero (en la demo, de cualquiera que entrara por un acceso rápido). Difundir queda para
 * administración; escribirle a una persona sigue abierto a todos.
 */
class AlertBroadcastTest extends TestCase
{
    use RefreshDatabase;

    private function usuario(UserRole $rol, bool $activo = true): User
    {
        static $n = 0;

        return User::forceCreate([
            'name' => 'Persona ficticia '.(++$n), 'email' => "alerta{$n}@ejemplo.test", 'password' => bcrypt('x'),
            'role' => $rol, 'active' => $activo,
        ]);
    }

    private function alerta(array $extra = []): array
    {
        return $extra + ['title' => 'Aviso ficticio', 'message' => 'Texto', 'severity' => 'critical'];
    }

    public function test_sin_permiso_de_difusion_no_se_alerta_a_todos_ni_a_un_puesto(): void
    {
        $recepcion = $this->usuario(UserRole::RECEPCION);

        $this->actingAs($recepcion)->postJson('/alerts', $this->alerta())->assertForbidden();
        $this->actingAs($recepcion)->postJson('/alerts', $this->alerta(['target_role' => UserRole::MEDICO->value]))->assertForbidden();
        // Un destinatario no tapa un puesto entero.
        $this->actingAs($recepcion)->postJson('/alerts', $this->alerta([
            'target_user_id' => $this->usuario(UserRole::MEDICO)->id, 'target_role' => UserRole::ENFERMERIA->value,
        ]))->assertForbidden();

        $this->assertSame(0, Alert::count());
    }

    public function test_a_una_persona_activa_le_escribe_cualquiera(): void
    {
        $medico = $this->usuario(UserRole::MEDICO);

        $this->actingAs($this->usuario(UserRole::RECEPCION))
            ->postJson('/alerts', $this->alerta(['target_user_id' => $medico->id]))->assertOk();

        $this->assertSame(1, Alert::where('target_user_id', $medico->id)->count());
    }

    public function test_no_se_escribe_a_una_cuenta_dada_de_baja(): void
    {
        $baja = $this->usuario(UserRole::MEDICO, activo: false);

        $this->actingAs($this->usuario(UserRole::RECEPCION))
            ->postJson('/alerts', $this->alerta(['target_user_id' => $baja->id]))->assertInvalid('target_user_id');
    }

    public function test_administracion_si_difunde(): void
    {
        $this->actingAs($this->usuario(UserRole::ADMIN))->postJson('/alerts', $this->alerta())->assertOk();
        $this->actingAs($this->usuario(UserRole::ADMINISTRATIVO))
            ->postJson('/alerts', $this->alerta(['target_role' => UserRole::MEDICO->value]))->assertOk();

        $this->assertSame(2, Alert::count());
    }

    public function test_la_campana_sabe_si_ofrecer_para_todos(): void
    {
        $this->actingAs($this->usuario(UserRole::ADMIN))->getJson('/alerts')->assertOk()->assertJsonPath('can_broadcast', true);
        $this->actingAs($this->usuario(UserRole::RECEPCION))->getJson('/alerts')->assertOk()->assertJsonPath('can_broadcast', false);
    }
}
