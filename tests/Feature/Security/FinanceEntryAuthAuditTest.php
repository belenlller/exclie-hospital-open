<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Cierre de auditoría (revisión de seguridad): FinanceController::storeEntry creaba
 * asientos manuales de dinero (ingresos/egresos) SIN exigir admin y SIN dejar rastro en
 * audit_log. La ruta solo llevaba el gate coarse `ver-finanzas` (ADMIN + ADMINISTRATIVO +
 * CAPTURISTA), así que un no-admin podía inyectar dinero sin trazabilidad.
 *
 * El cierre espeja a storeBankAccount(): la creación exige UserRole::ADMIN y escribe un
 * AuditLog append-only por cada asiento. Norma: NOM-024 (trazabilidad), control interno SGSI.
 */
class FinanceEntryAuthAuditTest extends TestCase
{
    use RefreshDatabase;

    private function user(UserRole $role): User
    {
        return User::factory()->create(['role' => $role, 'active' => true]);
    }

    private function payload(Branch $branch): array
    {
        return [
            'mode' => 'income',
            'amount' => 1500.50,
            'concept' => 'Inyección de prueba',
            'branch_id' => $branch->id,
            'entry_date' => '2026-07-10',
            'type' => 'capital',
        ];
    }

    public function test_capturista_no_puede_crear_asiento_financiero(): void
    {
        $branch = Branch::create(['name' => 'Unidad '.fake()->unique()->numberBetween(1, 9999)]);

        $this->actingAs($this->user(UserRole::CAPTURISTA))
            ->post('/finances/entries', $this->payload($branch))
            ->assertForbidden();

        $this->assertDatabaseMissing('income_entries', ['concept' => 'Inyección de prueba']);
        $this->assertDatabaseMissing('audit_log', ['action' => 'FINANCE_INCOME_CREATE']);
    }

    public function test_administrativo_no_puede_crear_asiento_financiero(): void
    {
        $branch = Branch::create(['name' => 'Unidad '.fake()->unique()->numberBetween(1, 9999)]);

        $this->actingAs($this->user(UserRole::ADMINISTRATIVO))
            ->post('/finances/entries', $this->payload($branch))
            ->assertForbidden();

        $this->assertDatabaseMissing('income_entries', ['concept' => 'Inyección de prueba']);
    }

    public function test_admin_crea_asiento_y_queda_auditado(): void
    {
        $branch = Branch::create(['name' => 'Unidad '.fake()->unique()->numberBetween(1, 9999)]);
        $admin = $this->user(UserRole::ADMIN);

        $this->actingAs($admin)
            ->post('/finances/entries', $this->payload($branch))
            ->assertRedirect();

        $this->assertDatabaseHas('income_entries', [
            'concept' => 'Inyección de prueba',
            'user_id' => $admin->id,
        ]);
        $this->assertDatabaseHas('audit_log', [
            'action' => 'FINANCE_INCOME_CREATE',
            'user_id' => $admin->id,
        ]);
    }

    public function test_admin_crea_egreso_y_queda_auditado(): void
    {
        $branch = Branch::create(['name' => 'Unidad '.fake()->unique()->numberBetween(1, 9999)]);
        $admin = $this->user(UserRole::ADMIN);

        $this->actingAs($admin)
            ->post('/finances/entries', [
                'mode' => 'expense',
                'amount' => 999.00,
                'concept' => 'Gasto de prueba',
                'branch_id' => $branch->id,
                'entry_date' => '2026-07-10',
                'type' => 'services',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('expense_entries', ['concept' => 'Gasto de prueba']);
        $this->assertDatabaseHas('audit_log', ['action' => 'FINANCE_EXPENSE_CREATE']);
    }
}
