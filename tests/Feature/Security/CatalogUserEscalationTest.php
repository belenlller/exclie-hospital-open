<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Cierre de auditoría M-001: POST /catalogs/users y /catalogs/users/{id}/pin estaban
 * bajo 'gestionar-catalogos' (Admin + Administrativo + Capturista), permitiendo a un no-admin
 * crear usuarios con rol Admin (escalada) o re-asignar PINs de cobro (suplantación en POS).
 * Ambas rutas quedan gateadas a can:es-admin, con defensa en profundidad en el controlador.
 */
class CatalogUserEscalationTest extends TestCase
{
    use RefreshDatabase;

    private function user(UserRole $role): User
    {
        return User::factory()->create(['role' => $role, 'active' => true]);
    }

    private array $newUserPayload = [
        'name' => 'Intruso Escalado',
        'email' => 'intruso@example.com',
        'password' => 'secreto123',
        'role' => 1, // UserRole::ADMIN
        'show_kpis' => false,
        'active' => true,
    ];

    public function test_administrativo_no_puede_crear_usuarios_por_catalogs(): void
    {
        $this->actingAs($this->user(UserRole::ADMINISTRATIVO))
            ->post('/catalogs/users', $this->newUserPayload)
            ->assertForbidden();

        $this->assertDatabaseMissing('users', ['email' => 'intruso@example.com']);
    }

    public function test_capturista_no_puede_crear_usuarios_por_catalogs(): void
    {
        $this->actingAs($this->user(UserRole::CAPTURISTA))
            ->post('/catalogs/users', $this->newUserPayload)
            ->assertForbidden();

        $this->assertDatabaseMissing('users', ['email' => 'intruso@example.com']);
    }

    public function test_administrativo_no_puede_tomar_una_cuenta_existente(): void
    {
        $victim = $this->user(UserRole::ADMIN);

        $this->actingAs($this->user(UserRole::ADMINISTRATIVO))
            ->post('/catalogs/users', [
                'id' => $victim->id,
                'name' => $victim->name,
                'email' => $victim->email,
                'password' => 'hackeado123',
                'role' => UserRole::ADMIN->value,
                'show_kpis' => false,
                'active' => true,
            ])
            ->assertForbidden();
    }

    public function test_administrativo_no_puede_cambiar_pin_ajeno(): void
    {
        $victim = $this->user(UserRole::RECEPCION);
        $victim->forceFill(['pin' => '1111'])->save();

        $this->actingAs($this->user(UserRole::ADMINISTRATIVO))
            ->post("/catalogs/users/{$victim->id}/pin", ['pin' => '2222'])
            ->assertForbidden();

        $this->assertSame('1111', $victim->fresh()->pin);
    }

    public function test_admin_sigue_pudiendo_crear_usuarios_por_catalogs(): void
    {
        $this->actingAs($this->user(UserRole::ADMIN))
            ->post('/catalogs/users', [
                'name' => 'Usuaria Legítima',
                'email' => 'legitima@example.com',
                'password' => 'secreto123',
                'role' => UserRole::RECEPCION->value,
                'show_kpis' => false,
                'active' => true,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('users', ['email' => 'legitima@example.com']);
    }

    public function test_rol_fuera_del_enum_es_rechazado(): void
    {
        $this->actingAs($this->user(UserRole::ADMIN))
            ->from('/u')
            ->post('/catalogs/users', array_merge($this->newUserPayload, ['role' => 999]))
            ->assertSessionHasErrors('role');
    }

    public function test_el_pin_no_se_serializa_en_respuestas(): void
    {
        $cashier = $this->user(UserRole::RECEPCION);
        $cashier->forceFill(['pin' => '4321'])->save();

        $this->assertArrayNotHasKey('pin', $cashier->fresh()->toArray());
    }
}
