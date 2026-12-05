<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\HospitalCharge;
use App\Models\Material;
use App\Models\ProductCategory;
use App\Models\Quote;
use App\Models\Setting;
use App\Models\StudyType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * F2 · Cotización con medicamentos (sin IVA) y cargos hospitalarios, a precio al paciente.
 *
 *   Insumos       2 × gasa $150            = $300.00     16 %
 *   Medicamentos  3 × ketorolaco $80       = $240.00      0 %
 *   Cargos        sala $4,500 + recup. $450 = $4,950.00  16 %
 *   Honorarios    $20,000 + anestesia $5,000            16 %
 *   subtotal $30,490 · IVA 16 % sobre $30,250 = $4,840 · total $35,330
 */
class F2CotizacionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private StudyType $servicio;

    private function olvidarAjustes(): void
    {
        (new \ReflectionProperty(Setting::class, 'cache'))->setValue(null, null);
    }

    protected function tearDown(): void
    {
        $this->olvidarAjustes();
        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->olvidarAjustes();
        $branch = Branch::factory()->create();
        $this->admin = User::factory()->create(['role' => UserRole::ADMIN, 'branch_id' => $branch->id]);
        $this->servicio = StudyType::factory()->create(['name' => 'Mastopexia']);

        $ins = ProductCategory::create(['name' => 'Curación', 'slug' => 'curacion', 'is_medication' => false, 'active' => true]);
        $med = ProductCategory::create(['name' => 'Medicamentos', 'slug' => 'medicamentos', 'is_medication' => true, 'active' => true]);
        $gasa = Material::create(['name' => 'Gasa', 'cost' => 100, 'sale_price' => 150, 'product_category_id' => $ins->id, 'active' => true]);
        $keto = Material::create(['name' => 'Ketorolaco', 'cost' => 50, 'sale_price' => 80, 'product_category_id' => $med->id, 'active' => true]);
        foreach ([[$gasa, 2], [$keto, 3]] as [$m, $q]) {
            DB::table('study_type_materials')->insert(['study_type_id' => $this->servicio->id, 'material_id' => $m->id, 'quantity' => $q, 'created_at' => now(), 'updated_at' => now()]);
        }

        $sala = HospitalCharge::create(['name' => 'Uso de sala', 'price' => 4500, 'iva_rate' => 0.16]);
        $recup = HospitalCharge::create(['name' => 'Recuperación', 'price' => 450, 'iva_rate' => 0.16]);
        $retirado = HospitalCharge::create(['name' => 'Retirado', 'price' => 9999, 'iva_rate' => 0.16, 'retired_at' => now()]);
        foreach ([$sala, $recup, $retirado] as $hc) {
            $this->servicio->hospitalCharges()->attach($hc->id, ['quantity' => 1]);
        }
    }

    private function cotizar(array $extra = []): Quote
    {
        $this->actingAs($this->admin)->post('/cotizaciones', array_merge([
            'client_name' => 'Valeria Prospecto', 'study_type_id' => $this->servicio->id,
            'doctor_fee' => 20000, 'anesthesia_fee' => 5000,
        ], $extra))->assertSessionHasNoErrors();

        return Quote::latest('id')->firstOrFail();
    }

    public function test_cotizacion_con_cargos_hospitalarios_y_medicamentos_sin_iva(): void
    {
        $q = $this->cotizar(['hospital_charges_total' => 1, 'medications_total' => 1, 'tax' => 0]);

        $this->assertEquals(300.00, (float) $q->supplies_total);
        $this->assertEquals(240.00, (float) $q->medications_total);
        $this->assertEquals(4950.00, (float) $q->hospital_charges_total, 'Solo cargos vigentes de la plantilla.');
        $this->assertEquals(30490.00, (float) $q->subtotal);
        $this->assertEquals(4840.00, (float) $q->tax, 'El medicamento no paga IVA.');
        $this->assertEquals(35330.00, (float) $q->total);

        $html = $this->actingAs($this->admin)->get("/cotizaciones/{$q->id}/print")->assertOk()->getContent();
        foreach (['Insumos y material', 'Medicamentos', '(sin IVA)', 'Cargos hospitalarios', 'Honorarios médicos', 'Honorarios de anestesiología', '$4,950.00', '$35,330.00', 'IVA 0 %', 'IVA 16 %'] as $txt) {
            $this->assertStringContainsString($txt, $html);
        }
    }

    public function test_honorarios_con_iva_configurable(): void
    {
        Setting::set('iva_honorarios', 0);
        $q = $this->cotizar();

        // 16 % solo sobre insumos + cargos: (300 + 4,950) × 0.16 = $840.
        $this->assertEquals(840.00, (float) $q->tax);
    }

    public function test_una_cotizacion_anterior_a_f2_se_imprime_igual(): void
    {
        $vieja = Quote::create([
            'client_name' => 'Paciente previa', 'study_type_id' => $this->servicio->id, 'status' => 'borrador',
            'supplies_total' => 200, 'doctor_fee' => 1000, 'anesthesia_fee' => 0, 'commission' => 0,
            'subtotal' => 1200, 'tax' => 192, 'total' => 1392, 'created_by' => $this->admin->id,
        ]);

        $html = $this->actingAs($this->admin)->get("/cotizaciones/{$vieja->id}/print")->assertOk()->getContent();
        $this->assertStringContainsString('IVA (16%)', $html);
        $this->assertStringContainsString('$1,392.00', $html);
        $this->assertStringNotContainsString('Cargos hospitalarios', $html, 'El formato viejo no inventa conceptos que no cotizó.');
    }

    public function test_la_vista_previa_recibe_los_conceptos_del_servidor(): void
    {
        $this->actingAs($this->admin)->get('/cotizaciones')->assertOk()->assertInertia(function ($page) {
            $s = collect($page->toArray()['props']['services'])->firstWhere('id', $this->servicio->id);
            $this->assertEquals(300.0, $s['supplies_total']);
            $this->assertEquals(240.0, $s['medications_total']);
            $this->assertEquals(4950.0, $s['hospital_charges_total']);
            $this->assertEquals(['0.0000' => 240.0, '0.1600' => 5250.0], $s['bases']);
        });
    }
}
