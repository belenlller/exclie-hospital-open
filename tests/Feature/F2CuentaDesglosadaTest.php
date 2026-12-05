<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\DiscountReason;
use App\Models\HospitalCharge;
use App\Models\Material;
use App\Models\MaterialStock;
use App\Models\Modality;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Payment;
use App\Models\PaymentCategory;
use App\Models\ProductCategory;
use App\Models\Setting;
use App\Models\Study;
use App\Models\StudyCharge;
use App\Models\StudyCost;
use App\Models\StudyType;
use App\Models\User;
use App\Support\Iva;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * F2 · Cuenta desglosada + IVA por concepto + cobro. ESTO TOCA DINERO: una prueba por
 * invariante.
 *
 * Escenario base (cuenta desglosada):
 *   Gasa (insumo)          2 × $150.00 = $300.00   IVA 16 %
 *   Ketorolaco (medic.)    3 × $80.00  = $240.00   IVA 0 %
 *   Uso de sala (cargo)    1 × $4,500  = $4,500.00 IVA 16 %
 *   subtotal $5,040.00 · IVA 16 % sobre $4,800 = $768.00 · total $5,808.00
 */
class F2CuentaDesglosadaTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private User $admin;

    private Payer $payer;

    private Modality $modality;

    private StudyType $cirugia;

    private Material $gasa;

    private Material $ketorolaco;

    private HospitalCharge $sala;

    /** `Setting` memoiza por PROCESO: sin esto una tasa de una prueba se filtra a la siguiente. */
    private function olvidarAjustes(): void
    {
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setValue(null, null);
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
        $this->branch = Branch::create(['name' => 'Unidad Principal']);
        $this->admin = User::factory()->create(['role' => UserRole::ADMIN, 'active' => true, 'branch_id' => $this->branch->id]);
        $this->payer = Payer::create(['name' => 'Particular F2']);
        $this->modality = Modality::create(['name' => 'Cirugía', 'code' => 'CIRF2', 'active' => true]);

        $this->cirugia = StudyType::create([
            'modality_id' => $this->modality->id, 'name' => 'Mastopexia', 'active' => true, 'is_qx' => true,
            'billing_mode' => 'desglosada',
        ]);
        $this->sala = HospitalCharge::create(['name' => 'Uso de sala de quirófano', 'price' => 4500, 'iva_rate' => 0.16]);
        $this->cirugia->hospitalCharges()->attach($this->sala->id, ['quantity' => 1]);

        $insumos = ProductCategory::create(['name' => 'Material de curación', 'slug' => 'curacion', 'is_medication' => false, 'active' => true]);
        $medicamentos = ProductCategory::create(['name' => 'Medicamentos', 'slug' => 'medicamentos', 'is_medication' => true, 'active' => true]);
        $this->gasa = Material::create(['name' => 'Gasa estéril', 'cost' => 100, 'sale_price' => 150, 'product_category_id' => $insumos->id, 'active' => true]);
        $this->ketorolaco = Material::create(['name' => 'Ketorolaco 30 mg', 'cost' => 50, 'sale_price' => 80, 'product_category_id' => $medicamentos->id, 'active' => true]);
        foreach ([$this->gasa, $this->ketorolaco] as $m) {
            MaterialStock::create(['material_id' => $m->id, 'branch_id' => $this->branch->id, 'quantity' => 100]);
        }
    }

    private function estudio(?StudyType $tipo = null, float $precioLista = 0): Study
    {
        $tipo ??= $this->cirugia;
        $patient = Patient::create([
            'first_name' => 'Lucía', 'paternal_last_name' => 'Ramos', 'birth_date' => '1988-02-01', 'gender' => 'F',
            'municipality' => 'ÁLVARO OBREGÓN', 'state' => 'CIUDAD DE MÉXICO', 'phone_primary' => '5550001111',
        ]);
        $study = Study::create(['patient_id' => $patient->id, 'branch_id' => $this->branch->id, 'payer_id' => $this->payer->id, 'study_date' => now()]);
        $study->studyTypes()->attach($tipo->id);
        StudyCost::create(['study_id' => $study->id, 'study_type_id' => $tipo->id, 'price' => $precioLista]);

        return $study->fresh();
    }

    private function consumir(Study $study, array $items): void
    {
        $this->actingAs($this->admin)->put("/studies/{$study->id}/materials", ['items' => $items])->assertSessionHasNoErrors();
    }

    /** La cuenta del escenario base: consumo + plantilla. */
    private function cuentaBase(): Study
    {
        $study = $this->estudio();
        $this->consumir($study, [
            ['material_id' => $this->gasa->id, 'quantity' => 2],
            ['material_id' => $this->ketorolaco->id, 'quantity' => 3],
        ]);
        $this->actingAs($this->admin)->postJson("/studies/{$study->id}/cuenta/plantilla")->assertOk();

        return $study;
    }

    private function cobrar(Study $study, float $monto, array $extra = [])
    {
        return $this->actingAs($this->admin)->post('/payments', array_merge([
            'study_ids' => [$study->id],
            'tenders' => [['method' => 'efectivo', 'amount' => $monto]],
            'discount_type' => 'pesos',
            'discount_amount' => 0,
        ], $extra));
    }

    // ── IVA por concepto ────────────────────────────────────────────────────

    public function test_medicamento_sin_iva_e_insumo_con_16_en_el_mismo_cobro(): void
    {
        $study = $this->cuentaBase();

        $this->cobrar($study, 5808.00)->assertSessionHasNoErrors();

        $p = Payment::firstOrFail();
        $this->assertEquals(5040.00, (float) $p->subtotal);
        $this->assertEquals(768.00, (float) $p->tax, 'IVA solo sobre insumo + cargo (4,800 × 16 %); el medicamento va a 0 %.');
        $this->assertEquals(5808.00, (float) $p->total);

        $med = PaymentCategory::where('kind', 'medicamento')->firstOrFail();
        $this->assertEquals(0.0, (float) $med->iva_rate);
        $this->assertEquals(0.0, (float) $med->tax);
        $this->assertEquals(240.00, (float) $med->amount);
        $ins = PaymentCategory::where('kind', 'insumo')->firstOrFail();
        $this->assertEquals(0.16, (float) $ins->iva_rate);
        $this->assertEquals(48.00, (float) $ins->tax);
        $this->assertSame(['0.0000', '0.1600'], collect($p->tax_breakdown)->map(fn ($b) => Iva::key($b['rate']))->all());
    }

    public function test_la_tasa_sale_de_la_configuracion_y_la_excepcion_del_producto_manda(): void
    {
        $this->assertEquals(0.0, Iva::forMaterial($this->ketorolaco), 'Medicamentos: 0 % por defecto.');
        $this->assertEquals(0.16, Iva::forMaterial($this->gasa), 'Insumos: 16 % por defecto.');

        Setting::set('iva_insumos', 0.08);
        $this->assertEquals(0.08, Iva::forMaterial($this->gasa->fresh()));

        $this->gasa->update(['iva_rate' => 0]);
        $this->assertEquals(0.0, Iva::forMaterial($this->gasa->fresh()), 'La excepción del producto gana a la configuración.');
    }

    public function test_solo_admin_cambia_las_tasas_y_solo_a_tasas_validas(): void
    {
        $recepcion = User::factory()->create(['role' => UserRole::RECEPCION, 'active' => true, 'branch_id' => $this->branch->id]);
        $this->actingAs($recepcion)->put('/configuracion/iva', ['iva_insumos' => 0])->assertForbidden();

        $this->actingAs($this->admin)->put('/configuracion/iva', ['iva_insumos' => 0.5])->assertSessionHasErrors('iva_insumos');

        $this->actingAs($this->admin)->put('/configuracion/iva', [
            'iva_insumos' => 0.16, 'iva_medicamentos' => 0, 'iva_servicios' => 0.16, 'iva_honorarios' => 0, 'iva_cafeteria' => 0.16,
        ])->assertSessionHasNoErrors();
        $this->assertEquals(0.0, Iva::honorarios());
        $this->assertTrue(AuditLog::where('action', 'SETTINGS_IVA')->exists());
    }

    // ── Cuenta desglosada ──────────────────────────────────────────────────

    public function test_el_consumo_genera_su_cargo_y_cancelarlo_lo_anula(): void
    {
        $study = $this->estudio();
        $this->consumir($study, [['material_id' => $this->gasa->id, 'quantity' => 2]]);

        $cargo = StudyCharge::where('study_id', $study->id)->vigentes()->firstOrFail();
        $this->assertSame('insumo', $cargo->kind);
        $this->assertSame('consumo', $cargo->source);
        $this->assertEquals(150.00, (float) $cargo->unit_price, 'Precio AL PACIENTE (salePrice), no el costo.');
        $this->assertEquals(2.0, (float) $cargo->quantity);

        // Corregir la cantidad: el cargo viejo se anula y nace otro (rastro completo).
        $this->consumir($study, [['material_id' => $this->gasa->id, 'quantity' => 5]]);
        $this->assertNotNull($cargo->fresh()->voided_at);
        $this->assertEquals(5.0, (float) StudyCharge::where('study_id', $study->id)->vigentes()->value('quantity'));

        // Quitar la línea (devolución): no queda ningún cargo vigente, y nada se borró.
        $this->consumir($study, []);
        $this->assertSame(0, StudyCharge::where('study_id', $study->id)->vigentes()->count());
        $this->assertSame(2, StudyCharge::where('study_id', $study->id)->count());
        $this->assertTrue(AuditLog::where('action', 'STUDY_CHARGES_CONSUMPTION')->where('study_id', $study->id)->exists());
        // El inventario sigue intacto: 100 − 0 tras devolver todo.
        $this->assertEquals(100.0, (float) MaterialStock::where('material_id', $this->gasa->id)->value('quantity'));
    }

    public function test_la_plantilla_no_se_duplica(): void
    {
        $study = $this->estudio();
        $this->actingAs($this->admin)->postJson("/studies/{$study->id}/cuenta/plantilla")->assertOk();
        $this->actingAs($this->admin)->postJson("/studies/{$study->id}/cuenta/plantilla")->assertOk()
            ->assertJsonPath('message', 'Los cargos de la cirugía ya estaban en la cuenta.');

        $this->assertSame(1, StudyCharge::where('study_id', $study->id)->where('hospital_charge_id', $this->sala->id)->count());
    }

    public function test_un_estudio_pagado_no_admite_cargos(): void
    {
        $study = $this->cuentaBase();
        $this->cobrar($study, 5808.00)->assertSessionHasNoErrors();
        $cargo = StudyCharge::where('study_id', $study->id)->firstOrFail();
        $otro = HospitalCharge::create(['name' => 'Oximetría', 'price' => 450, 'iva_rate' => 0.16]);

        $this->actingAs($this->admin)->postJson("/studies/{$study->id}/cuenta/plantilla")->assertStatus(422);
        $this->actingAs($this->admin)->postJson("/studies/{$study->id}/cuenta/cargos", ['hospital_charge_id' => $otro->id, 'quantity' => 1])->assertStatus(422);
        $this->actingAs($this->admin)->postJson("/cuenta/cargos/{$cargo->id}/anular", ['reason' => 'error de captura'])->assertStatus(422);
        $this->assertNull($cargo->fresh()->voided_at);

        // Un consumo capturado DESPUÉS del cobro mueve inventario, pero no la cuenta.
        $antes = StudyCharge::where('study_id', $study->id)->count();
        $this->consumir($study, [['material_id' => $this->gasa->id, 'quantity' => 9]]);
        $this->assertSame($antes, StudyCharge::where('study_id', $study->id)->count());
    }

    public function test_el_cliente_no_fija_precios_ni_tasas(): void
    {
        $study = $this->estudio();
        $this->actingAs($this->admin)->postJson("/studies/{$study->id}/cuenta/cargos", [
            'hospital_charge_id' => $this->sala->id, 'quantity' => 1, 'unit_price' => 1, 'iva_rate' => 0, 'kind' => 'medicamento',
        ])->assertOk();

        $c = StudyCharge::where('study_id', $study->id)->firstOrFail();
        $this->assertEquals(4500.00, (float) $c->unit_price);
        $this->assertEquals(0.16, (float) $c->iva_rate);
        $this->assertSame('cargo_hospitalario', $c->kind);

        // Ni en caja: subtotal/IVA/total del cliente se ignoran.
        $this->cobrar($study, 5220.00, ['subtotal' => 1, 'tax' => 0, 'total' => 1])->assertSessionHasNoErrors();
        $this->assertEquals(5220.00, (float) Payment::firstOrFail()->total);
    }

    public function test_anular_exige_motivo_y_deja_bitacora(): void
    {
        $study = $this->estudio();
        $this->actingAs($this->admin)->postJson("/studies/{$study->id}/cuenta/plantilla")->assertOk();
        $cargo = StudyCharge::where('study_id', $study->id)->firstOrFail();

        $this->actingAs($this->admin)->postJson("/cuenta/cargos/{$cargo->id}/anular", [])->assertStatus(422);
        $this->actingAs($this->admin)->postJson("/cuenta/cargos/{$cargo->id}/anular", ['reason' => 'No se usó la sala'])->assertOk();

        $this->assertSame('No se usó la sala', $cargo->fresh()->void_reason);
        $this->assertTrue(AuditLog::where('action', 'STUDY_CHARGE_VOID')->where('study_id', $study->id)->exists());
        $this->assertTrue(AuditLog::where('action', 'STUDY_CHARGES_TEMPLATE')->where('study_id', $study->id)->exists());
    }

    // ── Cobro ──────────────────────────────────────────────────────────────

    public function test_descuento_prorrateado_y_iva_sobre_la_base_descontada(): void
    {
        $study = $this->cuentaBase();
        $motivo = DiscountReason::create(['name' => 'Cortesía', 'active' => true]);

        // 10 % de $5,040 = $504 → neto $4,536; 16 % sobre 4,800 × 0.9 = 4,320 → $691.20.
        $this->cobrar($study, 5227.20, ['discount_type' => 'percentage', 'discount_amount' => 10, 'discount_reason_id' => $motivo->id])
            ->assertSessionHasNoErrors();

        $p = Payment::firstOrFail();
        $this->assertEquals(504.00, (float) $p->discount_amount);
        $this->assertEquals(691.20, (float) $p->tax);
        $this->assertEquals(5227.20, (float) $p->total);
        $this->assertEqualsWithDelta(4536.00, (float) PaymentCategory::sum('amount'), 0.01, 'Σ renglones = subtotal − descuento.');
        $this->assertEquals(216.00, (float) PaymentCategory::where('kind', 'medicamento')->value('amount'), 'El medicamento también absorbe su parte del descuento.');
        $this->assertEquals(80.00, (float) PaymentCategory::where('kind', 'medicamento')->value('unit_price'), 'El precio unitario se guarda ANTES del descuento.');
    }

    public function test_modo_paquete_se_comporta_exactamente_como_antes(): void
    {
        $paquete = StudyType::create(['modality_id' => $this->modality->id, 'name' => 'Consulta', 'active' => true]);
        $otro = StudyType::create(['modality_id' => $this->modality->id, 'name' => 'Curación', 'active' => true]);
        $study = $this->estudio($paquete, 1234.57);
        $study->studyTypes()->attach($otro->id);
        StudyCost::create(['study_id' => $study->id, 'study_type_id' => $otro->id, 'price' => 99.99]);
        // Un cargo colado en un estudio de paquete NO se cobra, y el consumo no genera cargos.
        StudyCharge::create(['study_id' => $study->id, 'kind' => 'otro', 'description' => 'Colado', 'quantity' => 1, 'unit_price' => 999, 'iva_rate' => 0, 'source' => 'manual']);
        $this->consumir($study, [['material_id' => $this->gasa->id, 'quantity' => 1]]);
        $this->assertSame(1, StudyCharge::where('study_id', $study->id)->count());
        $motivo = DiscountReason::create(['name' => 'Cortesía', 'active' => true]);

        // Fórmula de SIEMPRE: neto = subtotal − desc; IVA = round(neto × 0.16); total = round(neto × 1.16).
        $subtotal = 1234.57 + 99.99;
        $neto = $subtotal - $subtotal * 0.075;
        $this->cobrar($study->fresh(), round($neto * 1.16, 2), ['discount_type' => 'percentage', 'discount_amount' => 7.5, 'discount_reason_id' => $motivo->id])
            ->assertSessionHasNoErrors();

        $p = Payment::firstOrFail();
        $this->assertEquals(round($subtotal, 2), (float) $p->subtotal);
        $this->assertEquals(round($neto * 0.16, 2), (float) $p->tax);
        $this->assertEquals(round($neto * 1.16, 2), (float) $p->total);
        $this->assertSame(2, PaymentCategory::count(), 'Un renglón por study_cost, como siempre.');
        $this->assertSame(['servicio', 'servicio'], PaymentCategory::orderBy('id')->pluck('kind')->all());
    }

    public function test_el_servicio_desglosado_va_en_cero_aunque_su_renglon_traiga_precio(): void
    {
        // El renglón nació con precio de lista (cuando el servicio aún era paquete): al
        // cobrar manda el modo vigente y el servicio no se cobra dos veces.
        $study = $this->estudio($this->cirugia, 30000);
        $this->actingAs($this->admin)->postJson("/studies/{$study->id}/cuenta/plantilla")->assertOk();

        $this->cobrar($study, 5220.00)->assertSessionHasNoErrors();
        $this->assertEquals(4500.00, (float) Payment::firstOrFail()->subtotal);
    }

    public function test_el_recibo_cuadra_con_el_pago(): void
    {
        $study = $this->cuentaBase();
        $this->cobrar($study, 5808.00)->assertSessionHasNoErrors();
        $p = Payment::firstOrFail();

        $res = $this->actingAs($this->admin)->get("/payments/{$p->id}/receipt")->assertOk();
        $res->assertSee('Medicamentos (sin IVA)')->assertSee('Insumos y material')->assertSee('Cargos hospitalarios');
        $res->assertSee('$5,040.00')->assertSee('$768.00')->assertSee('$5,808.00');

        $groups = $res->viewData('groups');
        $this->assertEqualsWithDelta((float) $p->subtotal, $groups->sum('subtotal'), 0.001, 'Σ subtotales de grupo = subtotal del cobro.');
        $this->assertEqualsWithDelta((float) $p->tax, collect($res->viewData('taxBreakdown'))->sum('tax'), 0.001, 'Σ IVA por tasa = IVA del cobro.');
        $this->assertEqualsWithDelta((float) $p->total, (float) $p->subtotal - (float) $p->discount_amount + (float) $p->tax, 0.001);
    }

    public function test_el_estado_de_cuenta_usa_la_misma_cuenta(): void
    {
        $study = $this->cuentaBase();
        $html = $this->actingAs($this->admin)->get("/patients/{$study->patient_id}/statement")->assertOk()->getContent();
        $this->assertStringContainsString('5,808.00', $html, 'Pendiente de cobro = la cuenta con IVA por tasa.');
    }

    public function test_la_vista_previa_del_pos_es_la_del_servidor(): void
    {
        $study = $this->cuentaBase();
        $this->actingAs($this->admin)->getJson("/studies/{$study->id}/cuenta")->assertOk()
            ->assertJsonPath('billing_mode', 'desglosada')
            ->assertJsonPath('total', 5808)
            ->assertJsonPath('tax', 768)
            ->assertJsonPath('editable', true);
    }

    // ── CFDI ───────────────────────────────────────────────────────────────

    public function test_el_cfdi_lleva_la_tasa_de_cada_renglon(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        config(['services.facturapi.api_key' => 'sk_test']);
        \Illuminate\Support\Facades\Http::fake([
            '*/invoices/*/xml' => \Illuminate\Support\Facades\Http::response('<cfdi/>', 200),
            '*/invoices/*/pdf' => \Illuminate\Support\Facades\Http::response('%PDF-1.4', 200),
            '*/customers*' => \Illuminate\Support\Facades\Http::response(['id' => 'cus_test'], 200),
            '*/invoices*' => \Illuminate\Support\Facades\Http::response(['id' => 'inv_test', 'uuid' => 'UUID-F2', 'folio_number' => 1], 200),
        ]);
        \App\Models\Emisor::query()->delete();
        $emisor = \App\Models\Emisor::create([
            'name' => 'Unidad Principal', 'rfc' => 'EKU9003173C9', 'active' => true,
            'default_sat_product_key' => '85121800', 'default_sat_unit_key' => 'E48', 'default_cfdi_use' => 'G03',
        ]);
        $client = \App\Models\Client::create([
            'legal_name' => 'CLIENTE SA', 'tax_id' => 'BBB010101BBB', 'tax_system' => '601', 'zip' => '01000',
            'default_cfdi_use' => 'G03', 'created_by' => $this->admin->id,
        ]);

        $study = $this->cuentaBase();
        $this->cobrar($study, 5808.00)->assertSessionHasNoErrors();
        $invoice = app(\App\Domain\Billing\Services\InvoiceService::class)
            ->createNormalInvoice(Payment::firstOrFail(), $client, $this->admin, $emisor);

        $this->assertEquals(768.00, (float) $invoice->tax);
        $this->assertEquals(5808.00, (float) $invoice->total);

        \Illuminate\Support\Facades\Http::assertSent(function ($req) {
            if (! str_ends_with(parse_url($req->url(), PHP_URL_PATH), '/invoices') || $req->method() !== 'POST') {
                return false;
            }
            $items = collect($req->data()['items']);
            $med = $items->firstWhere('product.description', 'Ketorolaco 30 mg');
            $sala = $items->firstWhere('product.description', 'Uso de sala de quirófano');

            // Medicamento: IVA tasa 0 (no exento). El servicio en $0 no viaja como concepto.
            return $items->count() === 3
                && $med['product']['taxes'] === [['type' => 'IVA', 'rate' => 0.0]]
                && $sala['product']['taxes'] === [['type' => 'IVA', 'rate' => 0.16]];
        });
    }

    // ── Modo de cobro ──────────────────────────────────────────────────────

    public function test_el_seeder_enciende_desglosada_sin_pisar_lo_que_decidio_una_persona(): void
    {
        $conPlantilla = StudyType::create(['modality_id' => $this->modality->id, 'name' => 'Rinoplastia', 'active' => true]);
        $manual = StudyType::create(['modality_id' => $this->modality->id, 'name' => 'Blefaroplastia', 'active' => true]);
        $sinPlantilla = StudyType::create(['modality_id' => $this->modality->id, 'name' => 'Consulta', 'active' => true]);
        $conPlantilla->hospitalCharges()->attach($this->sala->id, ['quantity' => 1]);
        $manual->hospitalCharges()->attach($this->sala->id, ['quantity' => 1]);

        // Administración lo dejó en paquete a propósito.
        $this->actingAs($this->admin)->put("/servicios/{$manual->id}/modo-cobro", ['billing_mode' => 'paquete'])->assertSessionHasNoErrors();
        $this->assertTrue($manual->fresh()->billing_mode_manual);

        $this->seed(\Database\Seeders\BillingModeSeeder::class);
        $this->seed(\Database\Seeders\BillingModeSeeder::class);

        $this->assertSame('desglosada', $conPlantilla->fresh()->billing_mode);
        $this->assertSame('paquete', $manual->fresh()->billing_mode, 'Lo que decidió una persona no se pisa.');
        $this->assertSame('paquete', $sinPlantilla->fresh()->billing_mode);
    }

    public function test_solo_admin_cambia_el_modo_de_cobro(): void
    {
        $caja = User::factory()->create(['role' => UserRole::RECEPCION, 'active' => true, 'branch_id' => $this->branch->id]);
        $this->actingAs($caja)->put("/servicios/{$this->cirugia->id}/modo-cobro", ['billing_mode' => 'paquete'])->assertForbidden();
        $this->actingAs($this->admin)->put("/servicios/{$this->cirugia->id}/modo-cobro", ['billing_mode' => 'otro'])->assertSessionHasErrors('billing_mode');
        $this->assertSame('desglosada', $this->cirugia->fresh()->billing_mode);
    }

    public function test_en_desglosada_el_renglon_del_servicio_nace_en_cero(): void
    {
        \App\Models\PriceList::create(['study_type_id' => $this->cirugia->id, 'payer_id' => $this->payer->id, 'price' => 30000]);
        $study = Study::create(['patient_id' => $this->estudio()->patient_id, 'branch_id' => $this->branch->id, 'payer_id' => $this->payer->id, 'study_date' => now()]);
        app(\App\Services\StudyCostService::class)->build($study, [$this->cirugia->id], $this->payer->id);

        $this->assertEquals(0.0, (float) StudyCost::where('study_id', $study->id)->value('price'));
    }

    // ── Todo cuadra con lo cobrado ─────────────────────────────────────────

    private function reporte(string $tipo): array
    {
        // La ruta guarda su controlador entre peticiones de la prueba y la sábana memoiza su
        // resultado: la sábana se pide a una instancia NUEVA del servicio (mismo motor).
        if ($tipo === 'sabana') {
            $filtros = \App\Domain\Reports\ReportFilters::fromRequest(\Illuminate\Http\Request::create('/reports', 'GET', [
                'start_date' => now()->toDateString(), 'end_date' => now()->toDateString(),
            ]), null);

            return app(\App\Domain\Reports\SabanaService::class)->build($filtros);
        }
        return $this->actingAs($this->admin)->get('/reports?'.http_build_query([
            'tipo' => $tipo, 'start_date' => now()->toDateString(), 'end_date' => now()->toDateString(),
        ]))->assertOk()->viewData('page')['props']['report'];
    }

    private function estadoDeCuenta(Study $study): array
    {
        return $this->actingAs($this->admin)->get("/patients/{$study->patient_id}/statement")->assertOk()->viewData('rows')->first();
    }

    public function test_estado_de_cuenta_recibo_corte_y_sabana_dicen_lo_mismo(): void
    {
        $study = $this->cuentaBase();

        // PENDIENTE: la cuenta por cobrar es la misma en los cuatro lados ($5,808.00).
        $this->assertEquals(5808.00, $this->estadoDeCuenta($study)['charge']);
        $this->assertEquals(5808.00, $this->reporte('corte')['totals']['pending']);
        $sabana = $this->reporte('sabana');
        $this->assertEqualsWithDelta(5808.00, $sabana['totals']['pending'], 0.001);
        $this->assertEqualsWithDelta(5040.00, collect($sabana['lines'])->sum('price_subtotal'), 0.001, 'Neto s/IVA, no total ÷ 1.16.');
        $this->assertEqualsWithDelta(768.00, collect($sabana['lines'])->sum('iva'), 0.001);
        $this->assertEquals(5040.00, $this->actingAs($this->admin)->get('/main')->assertOk()->viewData('page')['props']['kpis']['pending_total']);

        // COBRADO con 10 % de descuento: $5,227.20 (IVA $691.20, neto $4,536).
        $motivo = DiscountReason::create(['name' => 'Cortesía', 'active' => true]);
        $this->cobrar($study, 5227.20, ['discount_type' => 'percentage', 'discount_amount' => 10, 'discount_reason_id' => $motivo->id])
            ->assertSessionHasNoErrors();
        $p = Payment::firstOrFail();

        $recibo = $this->actingAs($this->admin)->get("/payments/{$p->id}/receipt")->assertOk();
        $this->assertEquals(5227.20, $recibo->viewData('total'));

        $fila = $this->estadoDeCuenta($study);
        $this->assertEquals(5227.20, $fila['charge'], 'Estado de cuenta = recibo.');
        $this->assertEquals(0.0, $fila['balance']);
        $this->assertEquals(5808.00, $fila['list_price']);

        $corte = $this->reporte('corte');
        $this->assertEquals(5227.20, $corte['totals']['total'], 'Corte = recibo.');
        $this->assertEquals(0.0, $corte['totals']['pending']);

        $sabana = $this->reporte('sabana');
        $this->assertEqualsWithDelta(5227.20, $sabana['totals']['paid'], 0.001, 'Sábana = recibo.');
        $this->assertEqualsWithDelta(4536.00, collect($sabana['lines'])->sum('price_subtotal'), 0.001, 'Neto = subtotal − descuento del cobro.');
        $this->assertEqualsWithDelta(691.20, collect($sabana['lines'])->sum('iva'), 0.001, 'IVA de la sábana = IVA del cobro.');
    }

    public function test_la_lista_de_trabajo_muestra_la_cuenta_y_la_tasa_de_cafeteria(): void
    {
        Setting::set('iva_cafeteria', 0.08);
        $study = $this->cuentaBase();

        $props = $this->actingAs($this->admin)->get('/main')->assertOk()->viewData('page')['props'];
        $fila = collect($props['studies'])->firstWhere('id', $study->id);
        $this->assertSame('desglosada', $fila['cuenta']['billing_mode']);
        $this->assertEquals(5040.00, $fila['cuenta']['subtotal']);
        $this->assertEquals(0.08, $props['ivaCafeteria']);
    }
}
