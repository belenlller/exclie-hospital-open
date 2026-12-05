<?php

namespace Tests\Feature\Security;

use App\Enums\PaymentMethod;
use App\Enums\UserRole;
use App\Models\AccessProfile;
use App\Models\AccessProfileCapability;
use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\Branch;
use App\Models\IncomeEntry;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Payment;
use App\Models\Setting;
use App\Models\Study;
use App\Models\User;
use Database\Seeders\AccessProfileSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Revisión de seguridad 2026-11-25, tercera tanda: FINANZAS Y CORTE DE CAJA.
 *
 *  · F1: la pantalla de Finanzas mandaba al navegador el expediente entero de cada paciente
 *    con ingreso del mes (CURP, domicilio, teléfono, correo) y la cuenta de cada usuario; pinta
 *    solo el nombre.
 *  · F2: cuentas bancarias y asientos manuales comparaban `role === ADMIN`; desde el 28-ago
 *    manda el PERFIL (gate `es-admin`), como Configuración (B3).
 *  · F3: dar de alta o cambiar una cuenta bancaria no dejaba rastro.
 *  · C1: el corte maestro y el corte de otro cajero traían cobros de TODAS las unidades.
 *
 * Datos ficticios.
 */
class FinanceCashCutScopeTest extends TestCase
{
    use RefreshDatabase;

    private Branch $a;

    private Branch $b;

    private static int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setAccessible(true);
        $prop->setValue(null, null);

        $this->seed(AccessProfileSeeder::class);
        $this->a = Branch::factory()->create(['name' => 'Unidad A ficticia']);
        $this->b = Branch::factory()->create(['name' => 'Unidad B ficticia']);
    }

    private function puesto(?string $slug, UserRole $role, ?Branch $unidad = null): User
    {
        return User::factory()->create([
            'role' => $role, 'active' => true, 'branch_id' => ($unidad ?? $this->a)->id,
            'access_profile_id' => $slug ? AccessProfile::where('slug', $slug)->value('id') : null,
        ]);
    }

    private function cobro(Branch $unidad, User $cajero): Payment
    {
        $payer = Payer::firstOrCreate(['name' => 'Público en General'], ['active' => true]);
        $paciente = Patient::factory()->create(['first_name' => 'Paciente'.(++self::$n), 'paternal_last_name' => 'Ficticia']);
        $estudio = Study::create([
            'patient_id' => $paciente->id, 'branch_id' => $unidad->id,
            'payer_id' => $payer->id, 'study_date' => now(),
        ]);
        $pago = Payment::create([
            'branch_id' => $unidad->id, 'collected_by' => $cajero->id,
            'payment_method' => PaymentMethod::EFECTIVO->value,
            'subtotal' => 100, 'tax' => 16, 'discount_amount' => 0, 'discount_type' => 'pesos', 'total' => 116,
        ]);
        $pago->studies()->attach($estudio->id);

        return $pago;
    }

    private function cuentaPayload(array $extra = []): array
    {
        return $extra + [
            'alias' => 'Cuenta ficticia', 'bank_name' => 'Banco Ficticio',
            'account_number' => '0011223344556677', 'clabe' => '012345678901234567',
            'estimated_balance' => 1000, 'active' => true,
        ];
    }

    // ── F1: datos mínimos al navegador ──────────────────────────────────────────────

    public function test_finanzas_manda_el_nombre_de_la_paciente_y_no_su_expediente(): void
    {
        $admin = $this->puesto('admin', UserRole::ADMIN);
        $pago = $this->cobro($this->a, $admin);
        $paciente = $pago->studies()->first()->patient;
        $paciente->forceFill(['curp' => 'CURPFICTICIA000000', 'email' => 'paciente@ejemplo.test', 'address' => 'Calle Ficticia 123'])->save();
        IncomeEntry::create([
            'branch_id' => $this->a->id, 'user_id' => $admin->id, 'payment_id' => $pago->id,
            'amount' => 116, 'concept' => 'Cobro ficticio', 'type' => 3, 'entry_date' => now(),
        ]);

        $respuesta = $this->actingAs($admin)->get('/finances')->assertOk();
        $respuesta->assertInertia(fn (AssertableInertia $p) => $p
            ->where('incomeEntries.0.payment.studies.0.patient.first_name', $paciente->first_name)
            ->where('incomeEntries.0.user.name', $admin->name));

        $json = json_encode($respuesta->viewData('page')['props']['incomeEntries']);
        $this->assertStringNotContainsString('CURPFICTICIA', $json);
        $this->assertStringNotContainsString('paciente@ejemplo.test', $json);
        $this->assertStringNotContainsString('Calle Ficticia', $json);
        $this->assertStringNotContainsString($admin->email, $json);
    }

    // ── F2 + F3: cuentas bancarias por perfil y con bitácora ─────────────────────────

    public function test_un_rol_administrador_movido_a_otro_perfil_ya_no_da_de_alta_cuentas_bancarias(): void
    {
        // Perfil hecho a la medida que VE Finanzas, sin ser administrador.
        $perfil = AccessProfile::create(['name' => 'Contabilidad ficticia', 'slug' => 'conta-ficticia', 'is_admin' => false, 'active' => true]);
        AccessProfileCapability::create(['access_profile_id' => $perfil->id, 'view_key' => 'menu.finanzas', 'capability' => 'ver', 'enabled' => true]);
        $exAdmin = User::factory()->create(['role' => UserRole::ADMIN, 'active' => true, 'branch_id' => $this->a->id, 'access_profile_id' => $perfil->id]);

        $this->actingAs($exAdmin)->get('/finances')->assertOk();
        $this->actingAs($exAdmin)->post('/finances/accounts', $this->cuentaPayload())->assertForbidden();
        $this->actingAs($exAdmin)->post('/finances/entries', [
            'mode' => 'income', 'amount' => 10, 'concept' => 'Ajuste ficticio', 'branch_id' => $this->a->id,
            'entry_date' => now()->toDateString(), 'type' => 'capital',
        ])->assertForbidden();

        $this->assertSame(0, BankAccount::count());
        $this->assertSame(0, IncomeEntry::count());
    }

    public function test_un_perfil_administrador_con_otro_rol_si_administra_finanzas(): void
    {
        $admin = $this->puesto('admin', UserRole::RECEPCION);

        $this->actingAs($admin)->post('/finances/accounts', $this->cuentaPayload())->assertRedirect();
        $this->assertSame(1, BankAccount::count());
    }

    public function test_alta_y_cambio_de_cuenta_bancaria_dejan_rastro_sin_el_numero_completo(): void
    {
        $admin = $this->puesto('admin', UserRole::ADMIN);

        $this->actingAs($admin)->post('/finances/accounts', $this->cuentaPayload())->assertRedirect();
        $cuenta = BankAccount::firstOrFail();
        $this->actingAs($admin)->post('/finances/accounts', $this->cuentaPayload([
            'id' => $cuenta->id, 'clabe' => '999999999999999999',
        ]))->assertRedirect();

        $alta = AuditLog::where('action', 'FINANCE_BANK_ACCOUNT_CREATE')->firstOrFail();
        $cambio = AuditLog::where('action', 'FINANCE_BANK_ACCOUNT_UPDATE')->firstOrFail();
        $this->assertSame($admin->id, $alta->user_id);
        $this->assertSame('…4567', $cambio->old_values['clabe']);
        $this->assertSame('…9999', $cambio->new_values['clabe']);
        foreach ([$alta, $cambio] as $asiento) {
            $texto = $asiento->description.json_encode($asiento->old_values).json_encode($asiento->new_values);
            $this->assertStringNotContainsString('0011223344556677', $texto);
            $this->assertStringNotContainsString('012345678901234567', $texto);
        }
    }

    // ── C1: corte de caja por unidad ────────────────────────────────────────────────

    public function test_el_corte_maestro_y_el_de_otro_cajero_no_cruzan_de_unidad(): void
    {
        // Recepción sin perfil: la decisión del cliente le da «ver el corte de otros».
        $recepcionA = $this->puesto(null, UserRole::RECEPCION, $this->a);
        $cajeroA = $this->puesto(null, UserRole::RECEPCION, $this->a);
        $cajeroB = $this->puesto(null, UserRole::RECEPCION, $this->b);
        $this->cobro($this->a, $cajeroA);
        $this->cobro($this->b, $cajeroB);

        $this->actingAs($recepcionA)->get('/corte?usuario=maestro')->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p
                ->has('detalle', 1)
                ->where('detalle.0.unidad', 'Unidad A ficticia')
                ->where('cajeros', fn ($c) => collect($c)->pluck('id')->all() === [$cajeroA->id]));

        $this->actingAs($recepcionA)->get('/corte?usuario='.$cajeroB->id)->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p->has('detalle', 0));
    }

    public function test_el_admin_sigue_viendo_todas_las_unidades_y_cada_cajero_su_corte_completo(): void
    {
        $admin = $this->puesto('admin', UserRole::ADMIN, $this->a);
        $cajeroA = $this->puesto(null, UserRole::RECEPCION, $this->a);
        $cajeroB = $this->puesto(null, UserRole::RECEPCION, $this->b);
        $this->cobro($this->a, $cajeroA);
        $this->cobro($this->b, $cajeroB);
        // El cajero A cobró también en la unidad B (lo cubre: su corte es su dinero).
        $this->cobro($this->b, $cajeroA);

        $this->actingAs($admin)->get('/corte?usuario=maestro')->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p->has('detalle', 3));
        $this->actingAs($admin)->get('/corte?usuario='.$cajeroB->id)->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p->has('detalle', 1));
        $this->actingAs($cajeroA)->get('/corte')->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p->has('detalle', 2));
    }

    // ── Sigue trabajando: los siete perfiles de fábrica más Técnico ──────────────────

    public function test_quien_entraba_a_finanzas_y_al_corte_sigue_entrando(): void
    {
        $esperado = [
            // slug => [finanzas, corte]
            'admin' => [200, 200],
            'admision' => [403, 200],
            'almacen' => [403, 403],
            'enfermeria' => [403, 403],
            'enfermera-quirurgica' => [403, 403],
            'jefa-enfermeria' => [403, 403],
            'medico' => [403, 403],
        ];
        foreach ($esperado as $slug => [$finanzas, $corte]) {
            $u = $this->puesto($slug, UserRole::RECEPCION);
            $this->actingAs($u)->get('/finances')->assertStatus($finanzas);
            $this->actingAs($u)->get('/corte')->assertStatus($corte);
        }

        // Técnico: sin perfil a propósito (AccessProfileSeeder::ROLE_TO_PROFILE).
        $tecnico = $this->puesto(null, UserRole::TECNICO);
        $this->actingAs($tecnico)->get('/finances')->assertForbidden();
        $this->actingAs($tecnico)->get('/corte?usuario=maestro')->assertOk();
    }
}
