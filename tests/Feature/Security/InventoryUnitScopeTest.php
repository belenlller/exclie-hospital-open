<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\AccessProfile;
use App\Models\Bed;
use App\Models\Branch;
use App\Models\CrashCart;
use App\Models\Material;
use App\Models\MaterialStock;
use App\Models\Patient;
use App\Models\PurchaseOrder;
use App\Models\Setting;
use App\Models\SterilizationLoad;
use App\Models\Study;
use App\Models\StudyMaterialConsumption;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\SurgicalTray;
use App\Models\User;
use App\Models\Warehouse;
use Database\Seeders\AccessProfileSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Revisión de seguridad 2026-11-25 (segunda mitad): Inventarios, Farmacia, CEYE, camas y compras.
 *
 *  · El gate del grupo (`gestionar-inventario`) solo dice «entra a Inventarios». La jefa de
 *    enfermería entra a CONSULTAR y aun así traspasaba existencias, autorizaba y RECIBÍA
 *    órdenes de compra (metía existencia), registraba cargas de CEYE y su resultado, y daba
 *    de alta camas y carros rojos. Ahora esas rutas piden la capacidad de su vista.
 *  · Las escrituras tomaban la unidad (o el registro) de la petición: el almacén de una unidad
 *    daba entradas, recibía órdenes y cerraba cargas de OTRA. Ahora, solo en su unidad.
 *  · El resultado de una carga de esterilización se podía recapturar (NO CONFORME → conforme,
 *    y sus charolas volvían a «disponibles»). Ahora se registra una vez.
 *  · Una factura de proveedor ya PAGADA se reescribía registrándola otra vez; y la marcaba
 *    pagada el almacén aunque su manual dice que el pago lo registra administración.
 *  · Quien solo da de alta (capturista) editaba proveedores existentes por la ruta de alta.
 *  · El costeo por procedimiento (con nombre de la paciente) salía de todas las unidades.
 *
 * Datos ficticios.
 */
class InventoryUnitScopeTest extends TestCase
{
    use RefreshDatabase;

    private Branch $unidad;

    private Branch $otra;

    private static int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setAccessible(true);
        $prop->setValue(null, null);

        Setting::set('inventario_avanzado_enabled', true);
        $this->seed(AccessProfileSeeder::class);
        $this->unidad = Branch::factory()->create();
        $this->otra = Branch::factory()->create();
    }

    private function puesto(string $slug, UserRole $role, ?Branch $unidad = null): User
    {
        return User::factory()->create([
            'role' => $role, 'active' => true, 'branch_id' => ($unidad ?? $this->unidad)->id,
            'access_profile_id' => AccessProfile::where('slug', $slug)->value('id'),
        ]);
    }

    private function legado(UserRole $role, ?Branch $unidad = null): User
    {
        return User::factory()->create([
            'role' => $role, 'active' => true, 'branch_id' => ($unidad ?? $this->unidad)->id, 'access_profile_id' => null,
        ]);
    }

    private function material(): Material
    {
        return Material::create([
            'name' => 'Insumo ficticio '.(++self::$n), 'provider' => 'Proveedor ficticio', 'measure_unit' => 'Pieza',
            'presentation' => 'Caja', 'cost' => 10, 'min_quantity' => 0, 'active' => true, 'is_high_risk' => false,
        ]);
    }

    private function ordenEnviada(Branch $unidad, Material $m): PurchaseOrder
    {
        $proveedor = Supplier::create(['name' => 'Proveedor '.(++self::$n), 'email' => 'ventas@ejemplo.test', 'active' => true]);
        $po = PurchaseOrder::create([
            'folio' => 'OC-F-'.(++self::$n), 'supplier_id' => $proveedor->id, 'branch_id' => $unidad->id,
            'status' => 'enviada', 'order_date' => now()->toDateString(), 'total' => 50,
        ]);
        $po->items()->create(['material_id' => $m->id, 'quantity' => 5, 'unit_cost' => 10]);

        return $po;
    }

    private function carga(Branch $unidad): SterilizationLoad
    {
        $almacen = Warehouse::create(['branch_id' => $unidad->id, 'name' => 'CEYE '.(++self::$n), 'type' => 'ceye']);

        return SterilizationLoad::create(['warehouse_id' => $almacen->id, 'load_date' => now(), 'status' => 'pendiente']);
    }

    private function existencia(Material $m, Branch $b): float
    {
        return (float) MaterialStock::where('material_id', $m->id)->where('branch_id', $b->id)->value('quantity');
    }

    // ── Quien solo consulta Inventarios (jefa de enfermería) ────────────────────────────

    public function test_la_jefa_de_enfermeria_consulta_pero_ya_no_mueve_existencias_ni_compras_ni_ceye(): void
    {
        $jefa = $this->puesto('jefa-enfermeria', UserRole::ENFERMERIA);
        $m = $this->material();
        MaterialStock::create(['material_id' => $m->id, 'branch_id' => $this->unidad->id, 'quantity' => 20]);
        $po = $this->ordenEnviada($this->unidad, $m);
        $carga = $this->carga($this->unidad);
        $estudio = Study::factory()->create(['branch_id' => $this->unidad->id]);

        $this->actingAs($jefa)->get('/inventory')->assertOk();

        $this->actingAs($jefa)->postJson('/inventory/transfer', ['material_id' => $m->id, 'from_branch_id' => $this->unidad->id, 'to_branch_id' => $this->otra->id, 'quantity' => 5])->assertForbidden();
        $this->actingAs($jefa)->postJson("/inventory/purchase-orders/{$po->id}/status", ['status' => 'recibida'])->assertForbidden();
        $this->actingAs($jefa)->postJson('/ceye/loads', ['warehouse_id' => $carga->warehouse_id, 'load_date' => now()->toDateString()])->assertForbidden();
        $this->actingAs($jefa)->postJson("/ceye/loads/{$carga->id}/status", ['chemical_indicator' => true, 'biological_indicator' => true])->assertForbidden();
        $this->actingAs($jefa)->postJson("/ceye/loads/{$carga->id}/link-study", ['study_id' => $estudio->id])->assertForbidden();
        $this->actingAs($jefa)->postJson('/ward/beds', ['branch_id' => $this->unidad->id, 'name' => 'CAMA-F', 'area' => array_key_first(Bed::AREAS)])->assertForbidden();
        $this->actingAs($jefa)->postJson('/ward/crash-carts', ['branch_id' => $this->unidad->id, 'location' => 'Piso F'])->assertForbidden();

        $this->assertSame(20.0, $this->existencia($m, $this->unidad));
        $this->assertSame('enviada', $po->fresh()->status);
        $this->assertSame('pendiente', $carga->fresh()->status);
        $this->assertSame(1, SterilizationLoad::count());
        $this->assertSame(0, $carga->studies()->count());
        $this->assertSame(0, Bed::count());
        $this->assertSame(0, CrashCart::count());
    }

    public function test_la_jefa_sigue_cambiando_el_estado_de_camas_y_revisando_el_carro_rojo_de_su_unidad(): void
    {
        $jefa = $this->puesto('jefa-enfermeria', UserRole::ENFERMERIA);
        $cama = Bed::create(['branch_id' => $this->unidad->id, 'name' => 'CAMA-1', 'area' => array_key_first(Bed::AREAS), 'status' => 'disponible', 'active' => true]);
        $carro = CrashCart::create(['branch_id' => $this->unidad->id, 'location' => 'Piso 1', 'status' => 'sellado', 'active' => true]);

        $this->actingAs($jefa)->post("/ward/beds/{$cama->id}/status", ['status' => 'limpieza'])->assertSessionHasNoErrors();
        $this->assertSame('limpieza', $cama->fresh()->status);
        $this->actingAs($jefa)->post("/ward/crash-carts/{$carro->id}/check", ['items' => ['x' => ['ok' => true]]])->assertSessionHasNoErrors();
        $this->assertNotNull($carro->fresh()->last_check_at);

        // La de otra unidad, no.
        $ajena = Bed::create(['branch_id' => $this->otra->id, 'name' => 'CAMA-2', 'area' => array_key_first(Bed::AREAS), 'status' => 'disponible', 'active' => true]);
        $carroAjeno = CrashCart::create(['branch_id' => $this->otra->id, 'location' => 'Piso 2', 'status' => 'sellado', 'active' => true]);
        $this->actingAs($jefa)->postJson("/ward/beds/{$ajena->id}/status", ['status' => 'mantenimiento'])->assertForbidden();
        $this->actingAs($jefa)->postJson("/ward/crash-carts/{$carroAjeno->id}/check", ['items' => ['x' => ['ok' => true]]])->assertForbidden();
        $this->assertSame('disponible', $ajena->fresh()->status);
        $this->assertNull($carroAjeno->fresh()->last_check_at);
    }

    // ── El almacén de una unidad, sobre otra ────────────────────────────────────────────

    public function test_el_almacen_de_una_unidad_no_escribe_en_otra(): void
    {
        $almacen = $this->puesto('almacen', UserRole::TECNICO);
        $m = $this->material();
        MaterialStock::create(['material_id' => $m->id, 'branch_id' => $this->otra->id, 'quantity' => 30]);
        $poAjena = $this->ordenEnviada($this->otra, $m);
        $cargaAjena = $this->carga($this->otra);
        $estudioAjeno = Study::factory()->create(['branch_id' => $this->otra->id]);
        $miCarga = $this->carga($this->unidad);

        $this->actingAs($almacen)->postJson('/inventory/stock', ['material_id' => $m->id, 'branch_id' => $this->otra->id, 'quantity' => 100, 'entry_date' => now()->toDateString()])->assertForbidden();
        $this->actingAs($almacen)->postJson('/inventory/transfer', ['material_id' => $m->id, 'from_branch_id' => $this->otra->id, 'to_branch_id' => $this->unidad->id, 'quantity' => 30])->assertForbidden();
        $this->actingAs($almacen)->postJson('/inventory/purchase-orders', ['branch_id' => $this->otra->id, 'items' => [['material_id' => $m->id, 'quantity' => 1]]])->assertForbidden();
        $this->actingAs($almacen)->postJson("/inventory/purchase-orders/{$poAjena->id}/status", ['status' => 'recibida'])->assertForbidden();
        $this->actingAs($almacen)->postJson("/inventory/purchase-orders/{$poAjena->id}/quotes", ['amount' => 1])->assertForbidden();
        $this->actingAs($almacen)->postJson("/ceye/loads/{$cargaAjena->id}/status", ['chemical_indicator' => true, 'biological_indicator' => true])->assertForbidden();
        $this->actingAs($almacen)->postJson("/ceye/loads/{$miCarga->id}/link-study", ['study_id' => $estudioAjeno->id])->assertForbidden();
        $this->actingAs($almacen)->postJson('/inventory/warehouses', ['branch_id' => $this->otra->id, 'name' => 'Ajeno', 'type' => 'general'])->assertForbidden();

        $this->assertSame(30.0, $this->existencia($m, $this->otra));
        $this->assertSame(0.0, $this->existencia($m, $this->unidad));
        $this->assertSame('enviada', $poAjena->fresh()->status);
        $this->assertSame('pendiente', $cargaAjena->fresh()->status);
        $this->assertSame(0, $miCarga->studies()->count());
        $this->assertSame(1, PurchaseOrder::count());
    }

    public function test_el_almacen_sigue_operando_su_unidad_y_el_admin_todas(): void
    {
        $m = $this->material();
        foreach ([$this->puesto('almacen', UserRole::TECNICO), $this->puesto('admin', UserRole::ADMIN, $this->otra)] as $u) {
            $this->actingAs($u)->post('/inventory/stock', ['material_id' => $m->id, 'branch_id' => $this->unidad->id, 'quantity' => 10, 'entry_date' => now()->toDateString()])->assertSessionHasNoErrors();
            $this->actingAs($u)->post('/inventory/transfer', ['material_id' => $m->id, 'from_branch_id' => $this->unidad->id, 'to_branch_id' => $this->otra->id, 'quantity' => 2])->assertSessionHasNoErrors();
            $po = $this->ordenEnviada($this->unidad, $m);
            $this->actingAs($u)->post("/inventory/purchase-orders/{$po->id}/status", ['status' => 'recibida'])->assertSessionHasNoErrors();
            $this->assertSame('recibida', $po->fresh()->status);
            $carga = $this->carga($this->unidad);
            $this->actingAs($u)->post("/ceye/loads/{$carga->id}/status", ['chemical_indicator' => true, 'biological_indicator' => true])->assertSessionHasNoErrors();
            $this->assertSame('conforme', $carga->fresh()->status);
            $this->actingAs($u)->post('/ward/beds', ['branch_id' => $this->unidad->id, 'name' => 'CAMA-'.(++self::$n), 'area' => array_key_first(Bed::AREAS)])->assertSessionHasNoErrors();
        }
        // 2 × (10 entrada − 2 traspaso + 5 recibido) = 26
        $this->assertSame(26.0, $this->existencia($m, $this->unidad));
        $this->assertSame(2, Bed::count());
    }

    // ── CEYE: el resultado se registra una vez ──────────────────────────────────────────

    public function test_una_carga_no_conforme_no_se_vuelve_conforme(): void
    {
        $almacen = $this->puesto('almacen', UserRole::TECNICO);
        $carga = $this->carga($this->unidad);
        $charola = SurgicalTray::create(['code' => 'CH-F-1', 'name' => 'Charola ficticia', 'status' => 'en_esterilizacion', 'active' => true]);
        $carga->trays()->attach($charola->id);

        $this->actingAs($almacen)->post("/ceye/loads/{$carga->id}/status", ['chemical_indicator' => true, 'biological_indicator' => false])->assertSessionHasNoErrors();
        $this->assertSame('no_conforme', $carga->fresh()->status);
        $this->assertSame('por_esterilizar', $charola->fresh()->status);

        $this->actingAs($almacen)->post("/ceye/loads/{$carga->id}/status", ['chemical_indicator' => true, 'biological_indicator' => true])->assertSessionHasErrors('status');
        $this->assertSame('no_conforme', $carga->fresh()->status);
        $this->assertSame('por_esterilizar', $charola->fresh()->status);
    }

    // ── Facturas de proveedor ───────────────────────────────────────────────────────────

    public function test_el_almacen_carga_facturas_pero_el_pago_lo_registra_administracion(): void
    {
        $almacen = $this->puesto('almacen', UserRole::TECNICO);
        $po = $this->ordenEnviada($this->unidad, $this->material());

        $this->actingAs($almacen)->post('/inventory/supplier-invoices', [
            'supplier_id' => $po->supplier_id, 'purchase_order_id' => $po->id, 'invoice_number' => 'F-1',
            'invoice_date' => now()->toDateString(), 'amount' => 50,
        ])->assertSessionHasNoErrors();
        $factura = SupplierInvoice::sole();

        $this->actingAs($almacen)->postJson("/inventory/supplier-invoices/{$factura->id}/pay")->assertForbidden();
        $this->assertSame('pendiente', $factura->fresh()->status);

        $this->actingAs($this->puesto('admin', UserRole::ADMIN))->post("/inventory/supplier-invoices/{$factura->id}/pay")->assertSessionHasNoErrors();
        $this->assertSame('pagada', $factura->fresh()->status);
    }

    public function test_una_factura_pagada_no_se_reescribe_registrandola_otra_vez(): void
    {
        $almacen = $this->puesto('almacen', UserRole::TECNICO);
        $po = $this->ordenEnviada($this->unidad, $this->material());
        $factura = SupplierInvoice::create([
            'supplier_id' => $po->supplier_id, 'purchase_order_id' => $po->id, 'invoice_number' => 'F-9',
            'invoice_date' => now()->toDateString(), 'amount' => 50, 'status' => 'pagada', 'paid_at' => now(),
        ]);

        $this->actingAs($almacen)->post('/inventory/supplier-invoices', [
            'supplier_id' => $po->supplier_id, 'invoice_number' => 'F-9', 'invoice_date' => now()->toDateString(), 'amount' => 999,
        ])->assertSessionHasErrors('invoice_number');
        $this->assertSame(50.0, (float) $factura->fresh()->amount);
    }

    // ── Proveedores por la ruta de alta ─────────────────────────────────────────────────

    public function test_quien_solo_da_de_alta_no_edita_un_proveedor_existente(): void
    {
        $proveedor = Supplier::create(['name' => 'Proveedor original', 'email' => 'ventas@ejemplo.test', 'active' => true]);
        $capturista = $this->legado(UserRole::CAPTURISTA);

        $this->actingAs($capturista)->postJson('/inventory/suppliers', ['id' => $proveedor->id, 'name' => 'Desviado', 'email' => 'otro@ejemplo.test'])->assertForbidden();
        $this->assertSame('ventas@ejemplo.test', $proveedor->fresh()->email);

        $this->actingAs($capturista)->post('/inventory/suppliers', ['name' => 'Proveedor nuevo ficticio'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('suppliers', ['name' => 'Proveedor nuevo ficticio']);
        $this->actingAs($this->puesto('almacen', UserRole::TECNICO))
            ->post('/inventory/suppliers', ['id' => $proveedor->id, 'name' => 'Proveedor corregido'])->assertSessionHasNoErrors();
        $this->assertSame('Proveedor corregido', $proveedor->fresh()->name);
    }

    // ── Costeo con nombre de paciente ───────────────────────────────────────────────────

    public function test_el_costeo_por_procedimiento_solo_trae_la_unidad_en_alcance(): void
    {
        $m = $this->material();
        $propio = Study::factory()->create(['branch_id' => $this->unidad->id]);
        $ajeno = Study::factory()->create(['branch_id' => $this->otra->id]);
        foreach ([$propio, $ajeno] as $s) {
            StudyMaterialConsumption::create(['study_id' => $s->id, 'material_id' => $m->id, 'quantity' => 1]);
        }

        $this->actingAs($this->puesto('almacen', UserRole::TECNICO))->get('/inventory')->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p->where('costing', fn ($c) => collect($c)->pluck('study_id')->all() === [$propio->id]));

        $this->actingAs($this->puesto('admin', UserRole::ADMIN))->get('/inventory')->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p->where('costing', fn ($c) => collect($c)->pluck('study_id')->sort()->values()->all() === collect([$propio->id, $ajeno->id])->sort()->values()->all()));
    }

    public function test_inventarios_no_manda_los_datos_bancarios_de_los_proveedores(): void
    {
        Supplier::create(['name' => 'Proveedor con banco', 'active' => true, 'bank_clabe' => '012345678901234567', 'bank_account' => '1234567890']);

        $props = $this->actingAs($this->puesto('jefa-enfermeria', UserRole::ENFERMERIA))->get('/inventory')->assertOk()
            ->viewData('page')['props'];
        $this->assertSame('Proveedor con banco', $props['suppliers'][0]['name']);
        $this->assertStringNotContainsString('012345678901234567', json_encode($props));
        $this->assertStringNotContainsString('bank_', json_encode($props['suppliers']));
    }

    public function test_los_puestos_sin_inventarios_siguen_fuera(): void
    {
        foreach ([
            $this->puesto('admision', UserRole::RECEPCION), $this->puesto('enfermeria', UserRole::ENFERMERIA),
            $this->puesto('enfermera-quirurgica', UserRole::ENFERMERIA), $this->puesto('medico', UserRole::MEDICO),
            $this->legado(UserRole::TECNICO),
        ] as $u) {
            $this->actingAs($u)->get('/inventory')->assertForbidden();
        }
    }
}
