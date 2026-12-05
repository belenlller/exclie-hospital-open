<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\AccessProfile;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Equipment;
use App\Models\HospitalCharge;
use App\Models\Modality;
use App\Models\Payer;
use App\Models\PriceList;
use App\Models\Setting;
use App\Models\StudyType;
use App\Models\User;
use Database\Seeders\AccessProfileSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Revisión de seguridad 2026-11-25, tercera tanda: CATÁLOGOS.
 *
 *  · K1: las rutas de alta son también las de edición (llevan `id`) y solo pedían
 *    `gestionar-catalogos`: el Capturista («solo agregar») reescribía servicios y PRECIOS.
 *  · K3: equipos, quirófanos, consultorios y personal quirúrgico son de una unidad (así se
 *    listan), pero se daban de alta, corregían o mudaban en otra.
 *  · K4: se borraban los recursos de otra unidad, y una cuenta acotada a su unidad creaba,
 *    renombraba o borraba UNIDADES.
 *  · K5: cambiar precios no dejaba rastro.
 *
 * Datos ficticios.
 */
class CatalogWriteScopeTest extends TestCase
{
    use RefreshDatabase;

    private Branch $a;

    private Branch $b;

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

    private function usuario(UserRole $rol, ?string $perfil = null, ?Branch $unidad = null): User
    {
        return User::factory()->create([
            'role' => $rol, 'active' => true, 'branch_id' => ($unidad ?? $this->a)->id,
            'access_profile_id' => $perfil ? AccessProfile::where('slug', $perfil)->value('id') : null,
        ]);
    }

    private function modalidad(): int
    {
        return Modality::firstOrCreate(['code' => 'CEX'], ['name' => 'Consulta Externa', 'active' => true])->id;
    }

    private function servicio(): array
    {
        $modalidad = Modality::firstOrCreate(['code' => 'CEX'], ['name' => 'Consulta Externa', 'active' => true]);
        $payer = Payer::firstOrCreate(['name' => 'Público en General'], ['active' => true]);
        $tipo = StudyType::create(['name' => 'Servicio ficticio', 'modality_id' => $modalidad->id, 'active' => true]);
        PriceList::create(['study_type_id' => $tipo->id, 'payer_id' => $payer->id, 'price' => 1000]);

        return [$tipo, $payer, $modalidad];
    }

    private function payloadServicio(StudyType $tipo, Payer $payer, Modality $m, float $precio, bool $conId = true): array
    {
        return ($conId ? ['id' => $tipo->id] : []) + [
            'name' => $conId ? $tipo->name : 'Servicio nuevo ficticio', 'modality_id' => $m->id,
            'is_interpretable' => false, 'active' => true, 'prices' => [$payer->id => $precio],
        ];
    }

    // ── K1 ───────────────────────────────────────────────────────────────────────────

    public function test_el_capturista_da_de_alta_pero_no_reescribe_precios_existentes(): void
    {
        [$tipo, $payer, $m] = $this->servicio();
        $capturista = $this->usuario(UserRole::CAPTURISTA);

        $this->actingAs($capturista)->post('/catalogs/services', $this->payloadServicio($tipo, $payer, $m, 1))
            ->assertForbidden();
        $this->assertSame(1000.0, (float) PriceList::where('study_type_id', $tipo->id)->value('price'));

        $this->actingAs($capturista)->post('/catalogs/services', $this->payloadServicio($tipo, $payer, $m, 500, false))
            ->assertRedirect();
        $this->assertDatabaseHas('study_types', ['name' => 'Servicio nuevo ficticio']);
    }

    public function test_el_capturista_no_corrige_convenios_ni_cargos_hospitalarios(): void
    {
        $capturista = $this->usuario(UserRole::CAPTURISTA);
        $payer = Payer::create(['name' => 'Convenio ficticio', 'active' => true]);
        $cargo = HospitalCharge::create(['name' => 'Sala ficticia', 'price' => 4500, 'iva_rate' => 0.16]);

        $this->actingAs($capturista)->post('/catalogs/payers', ['id' => $payer->id, 'name' => 'Renombrado', 'active' => true])
            ->assertForbidden();
        $this->actingAs($capturista)->post('/catalogs/hospital-charges', [
            'id' => $cargo->id, 'name' => 'Sala ficticia', 'price' => 1, 'iva_rate' => 0.16, 'active' => true,
        ])->assertForbidden();

        $this->assertSame('Convenio ficticio', $payer->fresh()->name);
        $this->assertSame(4500.0, (float) $cargo->fresh()->price);
    }

    // ── K3 + K4 ──────────────────────────────────────────────────────────────────────

    public function test_administrativo_de_una_unidad_no_opera_los_recursos_de_otra(): void
    {
        $administrativo = $this->usuario(UserRole::ADMINISTRATIVO);
        $m = $this->modalidad();
        $ajeno = Equipment::create(['name' => 'Equipo B', 'branch_id' => $this->b->id, 'modality_id' => $m, 'capacity' => 1, 'active' => true]);

        $this->actingAs($administrativo)->post('/catalogs/equipment', [
            'name' => 'Equipo nuevo', 'branch_id' => $this->b->id, 'modality_id' => $m, 'active' => true,
        ])->assertForbidden();
        $this->actingAs($administrativo)->post('/catalogs/equipment', [
            'id' => $ajeno->id, 'name' => 'Equipo B mudado', 'branch_id' => $this->a->id, 'modality_id' => $m, 'active' => true,
        ])->assertForbidden();
        $this->actingAs($administrativo)->delete("/catalogs/equipment/{$ajeno->id}")->assertForbidden();

        $this->assertSame($this->b->id, $ajeno->fresh()->branch_id);
        $this->assertSame(1, Equipment::count());
    }

    public function test_solo_quien_ve_todas_las_unidades_administra_unidades(): void
    {
        $administrativo = $this->usuario(UserRole::ADMINISTRATIVO);

        $this->actingAs($administrativo)->post('/catalogs/branches', ['id' => $this->b->id, 'name' => 'Renombrada'])
            ->assertForbidden();
        $this->actingAs($administrativo)->delete("/catalogs/branches/{$this->b->id}")->assertForbidden();
        $this->assertSame('Unidad B ficticia', $this->b->fresh()->name);

        $admin = $this->usuario(UserRole::ADMIN, 'admin');
        $this->actingAs($admin)->post('/catalogs/branches', ['id' => $this->b->id, 'name' => 'Unidad B renombrada'])
            ->assertRedirect();
        $this->assertSame('Unidad B renombrada', $this->b->fresh()->name);
    }

    public function test_administrativo_sigue_operando_su_unidad_y_el_admin_todas(): void
    {
        $administrativo = $this->usuario(UserRole::ADMINISTRATIVO);
        $m = $this->modalidad();
        $this->actingAs($administrativo)->post('/catalogs/equipment', [
            'name' => 'Equipo A', 'branch_id' => $this->a->id, 'modality_id' => $m, 'active' => true,
        ])->assertRedirect();
        $propio = Equipment::where('name', 'Equipo A')->firstOrFail();
        $this->actingAs($administrativo)->post('/catalogs/equipment', [
            'id' => $propio->id, 'name' => 'Equipo A corregido', 'branch_id' => $this->a->id, 'modality_id' => $m, 'active' => true,
        ])->assertRedirect();
        $this->assertSame('Equipo A corregido', $propio->fresh()->name);

        $admin = $this->usuario(UserRole::ADMIN, 'admin');
        $this->actingAs($admin)->post('/catalogs/equipment', [
            'name' => 'Equipo B del admin', 'branch_id' => $this->b->id, 'modality_id' => $m, 'active' => true,
        ])->assertRedirect();
        $this->assertDatabaseHas('equipment', ['name' => 'Equipo B del admin', 'branch_id' => $this->b->id]);
    }

    // ── K5 ───────────────────────────────────────────────────────────────────────────

    public function test_cambiar_precios_deja_rastro_con_antes_y_despues(): void
    {
        [$tipo, $payer, $m] = $this->servicio();
        $admin = $this->usuario(UserRole::ADMIN, 'admin');
        $cargo = HospitalCharge::create(['name' => 'Sala ficticia', 'price' => 4500, 'iva_rate' => 0.16]);

        $this->actingAs($admin)->post('/catalogs/services', $this->payloadServicio($tipo, $payer, $m, 1200))->assertRedirect();
        $this->actingAs($admin)->post('/catalogs/hospital-charges', [
            'id' => $cargo->id, 'name' => 'Sala ficticia', 'price' => 5000, 'iva_rate' => 0.16, 'active' => true,
        ])->assertRedirect();

        $servicio = AuditLog::where('action', 'CATALOG_SERVICE_PRICES')->firstOrFail();
        $this->assertSame($admin->id, $servicio->user_id);
        $this->assertEquals(1000, $servicio->old_values['precios'][$payer->id]);
        $this->assertEquals(1200, $servicio->new_values['precios'][$payer->id]);
        $sala = AuditLog::where('action', 'CATALOG_HOSPITAL_CHARGE_PRICE')->firstOrFail();
        $this->assertEquals(4500, $sala->old_values['price']);
        $this->assertEquals(5000, $sala->new_values['price']);

        // Guardar sin cambiar precios no llena la bitácora de ruido.
        $this->actingAs($admin)->post('/catalogs/services', $this->payloadServicio($tipo, $payer, $m, 1200))->assertRedirect();
        $this->assertSame(1, AuditLog::where('action', 'CATALOG_SERVICE_PRICES')->count());
    }

    // ── Sigue trabajando ────────────────────────────────────────────────────────────

    public function test_quien_entraba_a_catalogos_sigue_entrando(): void
    {
        foreach (['admin' => 200, 'admision' => 403, 'almacen' => 403, 'enfermeria' => 403,
            'enfermera-quirurgica' => 403, 'jefa-enfermeria' => 403, 'medico' => 403] as $slug => $estado) {
            $this->actingAs($this->usuario(UserRole::RECEPCION, $slug))->get('/catalogs')->assertStatus($estado);
        }
        $this->actingAs($this->usuario(UserRole::TECNICO))->get('/catalogs')->assertForbidden();
        $this->actingAs($this->usuario(UserRole::ADMINISTRATIVO))->get('/catalogs')->assertOk();
    }
}
