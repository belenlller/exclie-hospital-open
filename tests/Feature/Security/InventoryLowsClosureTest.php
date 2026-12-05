<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Mail\PurchaseOrderMail;
use App\Models\AccessProfile;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Material;
use App\Models\MaterialStock;
use App\Models\PurchaseOrder;
use App\Models\Setting;
use App\Models\SterilizationLoad;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\SurgicalTray;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\MaterialLotService;
use Database\Seeders\AccessProfileSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Revisión de seguridad 2026-11-25, tercera tanda: LOS BAJOS QUE QUEDARON ABIERTOS EN INVENTARIO.
 *
 *  · I1: enviar la orden de compra aceptaba cualquier correo de destino en la petición.
 *  · I2: facturas de proveedor, cargas de CEYE y charolas se listaban de todas las unidades.
 *  · I3: el detalle de las excepciones (SQL, rutas, host de correo) llegaba a la pantalla.
 *  · I4: consultar el libro de controlados (nombres de pacientes) no dejaba asiento.
 *  · I5: Proveedores mostraba órdenes y facturas de todas las unidades a quien solo los ve.
 *
 * Datos ficticios.
 */
class InventoryLowsClosureTest extends TestCase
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

        Setting::set('inventario_avanzado_enabled', true);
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

    private function material(): Material
    {
        return Material::create([
            'name' => 'Insumo ficticio '.(++self::$n), 'provider' => 'Proveedor ficticio', 'measure_unit' => 'Pieza',
            'presentation' => 'Caja', 'cost' => 10, 'min_quantity' => 0, 'active' => true, 'is_high_risk' => false,
        ]);
    }

    private function orden(Branch $unidad, string $estado = 'enviada'): PurchaseOrder
    {
        $proveedor = Supplier::create(['name' => 'Proveedor '.(++self::$n), 'email' => 'ventas'.self::$n.'@ejemplo.test', 'active' => true]);
        $po = PurchaseOrder::create([
            'folio' => 'OC-F-'.(++self::$n), 'supplier_id' => $proveedor->id, 'branch_id' => $unidad->id,
            'status' => $estado, 'order_date' => now()->toDateString(), 'total' => 50,
        ]);
        $po->items()->create(['material_id' => $this->material()->id, 'quantity' => 5, 'unit_cost' => 10]);

        return $po;
    }

    private function factura(PurchaseOrder $po): SupplierInvoice
    {
        return SupplierInvoice::create([
            'supplier_id' => $po->supplier_id, 'purchase_order_id' => $po->id, 'invoice_number' => 'F-'.(++self::$n),
            'invoice_date' => now()->toDateString(), 'amount' => 50, 'status' => 'pendiente',
        ]);
    }

    private function carga(Branch $unidad): SterilizationLoad
    {
        $almacen = Warehouse::create(['branch_id' => $unidad->id, 'name' => 'CEYE '.(++self::$n), 'type' => 'ceye']);

        return SterilizationLoad::create(['warehouse_id' => $almacen->id, 'load_date' => now(), 'status' => 'pendiente']);
    }

    // ── I1 ───────────────────────────────────────────────────────────────────────────

    public function test_la_orden_de_compra_sale_solo_al_correo_del_proveedor(): void
    {
        Mail::fake();
        $almacen = $this->puesto('almacen', UserRole::TECNICO);
        $po = $this->orden($this->a, 'autorizada');

        $this->actingAs($almacen)->post("/inventory/purchase-orders/{$po->id}/send", ['email' => 'alguien@externo.test'])
            ->assertSessionHasNoErrors();

        Mail::assertSent(PurchaseOrderMail::class, fn ($m) => $m->hasTo($po->supplier->email) && ! $m->hasTo('alguien@externo.test'));
        $this->assertSame($po->supplier->email, $po->fresh()->sent_to);
    }

    // ── I2 ───────────────────────────────────────────────────────────────────────────

    public function test_inventarios_lista_facturas_cargas_y_charolas_de_su_unidad(): void
    {
        $almacen = $this->puesto('almacen', UserRole::TECNICO);
        $facturaA = $this->factura($this->orden($this->a));
        $this->factura($this->orden($this->b));
        $cargaA = $this->carga($this->a);
        $this->carga($this->b);
        SurgicalTray::create(['branch_id' => $this->a->id, 'code' => 'CH-A', 'name' => 'Charola A', 'status' => 'disponible']);
        SurgicalTray::create(['branch_id' => $this->b->id, 'code' => 'CH-B', 'name' => 'Charola B', 'status' => 'disponible']);

        $this->actingAs($almacen)->get('/inventory')->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p
                ->has('supplierInvoices', 1)->where('supplierInvoices.0.id', $facturaA->id)
                ->has('ceyeLoads', 1)->where('ceyeLoads.0.id', $cargaA->id)
                ->has('trays', 1)->where('trays.0.code', 'CH-A'));

        $admin = $this->puesto('admin', UserRole::ADMIN);
        $this->actingAs($admin)->get('/inventory')->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p->has('supplierInvoices', 2)->has('ceyeLoads', 2)->has('trays', 2));
    }

    // ── I3 ───────────────────────────────────────────────────────────────────────────

    public function test_un_error_interno_no_muestra_su_detalle_en_pantalla(): void
    {
        $almacen = $this->puesto('almacen', UserRole::TECNICO);
        $m = $this->material();
        MaterialStock::create(['material_id' => $m->id, 'branch_id' => $this->a->id, 'quantity' => 20]);
        $this->mock(MaterialLotService::class)->shouldReceive('transferFefo')
            ->andThrow(new \RuntimeException('SQLSTATE[HY000] /private/var/detalle-interno'));

        $respuesta = $this->actingAs($almacen)->post('/inventory/transfer', [
            'material_id' => $m->id, 'from_branch_id' => $this->a->id, 'to_branch_id' => $this->b->id, 'quantity' => 5,
        ])->assertSessionHasErrors('error');

        $mensaje = session('errors')->first('error');
        $this->assertStringNotContainsString('SQLSTATE', $mensaje);
        $this->assertStringNotContainsString('/private/var', $mensaje);
        $this->assertSame(20.0, (float) MaterialStock::where('material_id', $m->id)->where('branch_id', $this->a->id)->value('quantity'));
    }

    // ── I4 ───────────────────────────────────────────────────────────────────────────

    public function test_consultar_el_libro_de_controlados_deja_asiento(): void
    {
        $almacen = $this->puesto('almacen', UserRole::TECNICO);

        $this->actingAs($almacen)->get('/libro-controlados')->assertOk();

        $this->assertSame($almacen->id, AuditLog::where('action', 'CONTROLLED_BOOK_VIEWED')->value('user_id'));
    }

    // ── I5 ───────────────────────────────────────────────────────────────────────────

    public function test_proveedores_muestra_compras_y_facturas_de_su_unidad(): void
    {
        $quirurgica = $this->puesto('enfermera-quirurgica', UserRole::ENFERMERIA);
        $poA = $this->orden($this->a);
        $poB = $this->orden($this->b);
        $this->factura($poA);
        $this->factura($poB);

        $this->actingAs($quirurgica)->get('/proveedores')->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p
                ->has('purchases', 1)->where('purchases.0.id', $poA->id)
                ->has('supplierInvoices', 1)->where('supplierInvoices.0.purchase_order_id', $poA->id));
    }

    // ── Sigue trabajando ────────────────────────────────────────────────────────────

    public function test_quien_entraba_a_inventarios_proveedores_y_libro_sigue_entrando(): void
    {
        $esperado = [
            // slug => [inventario, proveedores, libro]
            'admin' => [200, 200, 200],
            'admision' => [403, 200, 403],
            'almacen' => [200, 200, 200],
            'enfermeria' => [403, 403, 403],
            'enfermera-quirurgica' => [403, 200, 403],
            'jefa-enfermeria' => [200, 200, 200],
            'medico' => [403, 403, 403],
        ];
        foreach ($esperado as $slug => [$inv, $prov, $libro]) {
            $u = $this->puesto($slug, UserRole::RECEPCION);
            $this->actingAs($u)->get('/inventory')->assertStatus($inv);
            $this->actingAs($u)->get('/proveedores')->assertStatus($prov);
            $this->actingAs($u)->get('/libro-controlados')->assertStatus($libro);
        }
        $tecnico = $this->puesto(null, UserRole::TECNICO);
        $this->actingAs($tecnico)->get('/inventory')->assertForbidden();
    }
}
