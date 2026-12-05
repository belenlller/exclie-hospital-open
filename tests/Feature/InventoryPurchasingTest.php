<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Exceptions\InsufficientStockException;
use App\Models\Branch;
use App\Models\Material;
use App\Models\MaterialEntry;
use App\Models\MaterialLot;
use App\Models\MaterialStock;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\ProductCategory;
use App\Models\PurchaseOrder;
use App\Models\PurchaseQuote;
use App\Models\Setting;
use App\Models\Study;
use App\Models\StudyMaterialConsumption;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\User;
use App\Services\MaterialConsumptionService;
use App\Services\PurchaseOrderAutomationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Inventario correcto: el clamp que inflaba, el factor de precio de venta y el
 * circuito de compra completo.
 *
 * Tres defectos de distinta gravedad viven aquí:
 *
 *  1. 🔴 El consumo bajaba el stock con `max(0, cantidad − delta)`: cumplía «el
 *     almacén nunca queda negativo» y por eso parecía correcto, pero NO recordaba
 *     haber recortado. Como la corrección se calcula por delta, devolvía más de
 *     lo que había salido. Consumir 8 sobre un stock de 5 y luego quitar la línea
 *     dejaba el almacén con 8 donde había 5 — existencias inventadas, que en un
 *     almacén con implantes se traducen en cirugías programadas sin material.
 *
 *  2. El precio de venta no existía: se capturaba el costo y alguien calculaba
 *     el precio aparte, en otra hoja, con otro criterio.
 *
 *  3. La orden de compra saltaba de borrador a enviada: «autorizada» no existía
 *     y la cotización previa tampoco. Almacén podía comprarle a un proveedor sin
 *     que nadie revisara el gasto.
 *
 * Nota de contexto: hoy este árbol es un borrador con datos dummy. Las reglas se
 * amarran ANTES de que entren los datos reales, no después.
 */
class InventoryPurchasingTest extends TestCase
{
    use RefreshDatabase;

    private static int $seq = 0;

    private User $admin;

    private Branch $principal;

    private Branch $sucursal;

    protected function setUp(): void
    {
        parent::setUp();

        // Setting memoiza la tabla por PROCESO (propiedad static): con
        // RefreshDatabase la BD se revierte pero el cache no.
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setAccessible(true);
        $prop->setValue(null, null);

        $this->principal = Branch::create(['name' => 'Unidad Principal']);
        $this->sucursal = Branch::create(['name' => 'Unidad Norte']);
        $this->admin = $this->user(UserRole::ADMIN, $this->principal->id);
    }

    private function user(UserRole $role, ?int $branchId = null): User
    {
        return User::forceCreate([
            'name' => 'Test ' . $role->name,
            'email' => 'compras' . (++self::$seq) . '@test.local',
            'password' => bcrypt('secret'),
            'role' => $role->value,
            'branch_id' => $branchId,
            'active' => true,
        ]);
    }

    private function material(array $extra = []): Material
    {
        return Material::create(array_merge([
            'name' => 'Insumo ' . (++self::$seq),
            'provider' => 'Distribuidora Norte',
            'measure_unit' => 'Pieza',
            'presentation' => 'Caja c/10',
            'cost' => 100,
            'min_quantity' => 0,
            'active' => true,
            'is_high_risk' => false,
        ], $extra));
    }

    private function conStock(Material $m, float $cantidad, ?Branch $branch = null): MaterialStock
    {
        return MaterialStock::create([
            'material_id' => $m->id,
            'branch_id' => ($branch ?? $this->principal)->id,
            'quantity' => $cantidad,
        ]);
    }

    private function estudio(?Branch $branch = null): Study
    {
        $branch ??= $this->principal;
        $payer = Payer::firstOrCreate(['name' => 'Particular'], ['active' => true]);
        $patient = Patient::forceCreate([
            'first_name' => 'Mariana', 'paternal_last_name' => 'Prueba', 'maternal_last_name' => 'Compras',
            'gender' => 'Femenino', 'birth_date' => '1990-05-05', 'municipality' => 'Chihuahua',
            'phone_primary' => '6141112233',
        ]);

        return Study::forceCreate([
            'patient_id' => $patient->id,
            'branch_id' => $branch->id,
            'payer_id' => $payer->id,
            'study_date' => now(),
            'status' => 1,
        ]);
    }

    private function servicio(): MaterialConsumptionService
    {
        return app(MaterialConsumptionService::class);
    }

    // ═════════ 1. El defecto: el clamp que inflaba existencias ═════════

    public function test_consumir_mas_de_lo_disponible_se_rechaza_y_no_escribe_nada(): void
    {
        // La conducta vieja: descontaba 5, dejaba el stock en 0 y guardaba una
        // línea de consumo de 8. Ahora se rechaza. Consumir 8 de un producto del
        // que solo hay 5 registradas casi siempre significa que falta capturar
        // una ENTRADA, y recortar en silencio destruye esa señal.
        $study = $this->estudio();
        $escaso = $this->material(['name' => 'Gasas 10x10']);
        $sobrado = $this->material(['name' => 'Guantes']);
        $this->conStock($escaso, 5);
        $this->conStock($sobrado, 50);

        try {
            $this->servicio()->sync($study, [
                ['material_id' => $sobrado->id, 'quantity' => 2],
                ['material_id' => $escaso->id, 'quantity' => 8],
            ], $this->admin->id);
            $this->fail('El consumo excedido debió rechazarse.');
        } catch (InsufficientStockException $e) {
            $this->assertStringContainsString('Gasas 10x10', $e->getMessage());
            $this->assertStringContainsString('se piden 8', $e->getMessage());
            $this->assertStringContainsString('hay 5', $e->getMessage());
        }

        // TODO o NADA: el renglón que sí alcanzaba tampoco se movió. Un rechazo
        // que descuenta la mitad de los insumos deja el estudio a medias.
        $this->assertSame('5.00', (string) MaterialStock::where('material_id', $escaso->id)->value('quantity'));
        $this->assertSame('50.00', (string) MaterialStock::where('material_id', $sobrado->id)->value('quantity'));
        $this->assertSame(0, StudyMaterialConsumption::where('study_id', $study->id)->count());
        $this->assertSame(0, MaterialEntry::count(), 'Un rechazo no deja movimientos en la bitácora de almacén');
    }

    public function test_la_pantalla_rechaza_con_mensaje_claro_y_lo_deja_en_bitacora(): void
    {
        $study = $this->estudio();
        $material = $this->material(['name' => 'Sutura 3-0']);
        $this->conStock($material, 3);

        $this->actingAs($this->admin)
            ->put("/studies/{$study->id}/materials", [
                'items' => [['material_id' => $material->id, 'quantity' => 10]],
            ])
            ->assertSessionHasErrors('items');

        $this->assertSame('3.00', (string) MaterialStock::where('material_id', $material->id)->value('quantity'));
        $this->assertDatabaseHas('audit_log', [
            'action' => 'STUDY_MATERIALS_REJECTED',
            'study_id' => $study->id,
        ]);
    }

    public function test_corregir_a_la_baja_devuelve_lo_aplicado_ni_una_pieza_mas(): void
    {
        // ── EL caso que reportó el defecto ──────────────────────────────
        // Una línea que se aplicó A MEDIAS (por la vía de reparación, la única
        // que sigue recortando porque el consumo YA consta en el expediente):
        // se registran 8, el almacén solo tenía 5, se aplican 5.
        $study = $this->estudio();
        $material = $this->material(['name' => 'Guantes de cirujano']);
        $this->conStock($material, 5);

        StudyMaterialConsumption::create([
            'study_id' => $study->id, 'material_id' => $material->id,
            'quantity' => 8, 'recorded_by' => $this->admin->id,
        ]);

        $this->assertSame(1, $this->servicio()->backfillMissingMovements($study));
        $this->assertSame('0.00', (string) MaterialStock::where('material_id', $material->id)->value('quantity'));

        // Y RECUERDA cuánto aplicó: 5, no 8.
        $linea = StudyMaterialConsumption::where('study_id', $study->id)->first();
        $this->assertSame('8.00', (string) $linea->quantity, 'El expediente conserva lo que dice el cirujano');
        $this->assertSame('5.00', (string) $linea->applied_quantity, 'El almacén conserva lo que de verdad salió');

        // Quitar la línea devuelve 5 — con el clamp viejo devolvía 8 y el
        // almacén quedaba con 3 piezas que nunca existieron.
        $this->servicio()->sync($study, [], $this->admin->id);
        $this->assertSame('5.00', (string) MaterialStock::where('material_id', $material->id)->value('quantity'),
            'La corrección devuelve exactamente lo aplicado');
        $this->assertSame(0, StudyMaterialConsumption::where('study_id', $study->id)->count());
    }

    public function test_repetir_la_correccion_no_duplica_la_devolucion(): void
    {
        $study = $this->estudio();
        $material = $this->material();
        $this->conStock($material, 20);

        $this->servicio()->sync($study, [['material_id' => $material->id, 'quantity' => 8]], $this->admin->id);
        $this->assertSame('12.00', (string) MaterialStock::where('material_id', $material->id)->value('quantity'));

        // Tres veces la misma corrección: el almacén queda igual que tras la primera.
        foreach ([1, 2, 3] as $vuelta) {
            $this->servicio()->sync($study, [], $this->admin->id);
            $this->assertSame('20.00', (string) MaterialStock::where('material_id', $material->id)->value('quantity'),
                "Vuelta {$vuelta}: devolver dos veces no regala piezas");
        }

        // Un solo movimiento de salida y uno de entrada; el resto fueron ceros.
        $this->assertSame(2, MaterialEntry::where('material_id', $material->id)->count());
    }

    public function test_ida_y_vuelta_completa_deja_el_almacen_como_estaba(): void
    {
        // Consumir → corregir a la baja → corregir al alza → quitar. El almacén
        // tiene que volver exactamente al punto de partida, y el lote también.
        $study = $this->estudio();
        $material = $this->material();
        $this->conStock($material, 30);
        $lote = MaterialLot::create([
            'material_id' => $material->id, 'branch_id' => $this->principal->id,
            'lot_number' => 'L-1', 'expiry_date' => now()->addDays(120), 'quantity' => 30,
        ]);

        foreach ([12, 4, 9, 1] as $cantidad) {
            $this->servicio()->sync($study, [['material_id' => $material->id, 'quantity' => $cantidad]], $this->admin->id);
            $this->assertSame(
                number_format(30 - $cantidad, 2, '.', ''),
                (string) MaterialStock::where('material_id', $material->id)->value('quantity'),
                "Tras fijar el consumo en {$cantidad} el almacén debe tener " . (30 - $cantidad),
            );
            $this->assertSame(
                number_format(30 - $cantidad, 2, '.', ''),
                (string) $lote->fresh()->quantity,
                'El lote sigue al stock en cada corrección',
            );
        }

        $this->servicio()->sync($study, [], $this->admin->id);
        $this->assertSame('30.00', (string) MaterialStock::where('material_id', $material->id)->value('quantity'));
        $this->assertSame('30.00', (string) $lote->fresh()->quantity);
    }

    public function test_el_stock_nunca_queda_negativo_por_ningun_camino(): void
    {
        $study = $this->estudio();
        $material = $this->material();
        $this->conStock($material, 2);

        // Camino interactivo: rechazo.
        $this->expectException(InsufficientStockException::class);
        try {
            $this->servicio()->sync($study, [['material_id' => $material->id, 'quantity' => 5]], $this->admin->id);
        } finally {
            $this->assertSame(0, MaterialStock::where('quantity', '<', 0)->count());
        }
    }

    public function test_la_reparacion_aplica_lo_que_alcanza_y_no_deja_negativos(): void
    {
        // La reparación NO rechaza: el consumo ya ocurrió y consta en el
        // expediente; negarse no lo deshace, solo dejaría el inventario sin
        // reparar. Lo que no puede hacer es aplicar de menos SIN anotarlo.
        $study = $this->estudio();
        $material = $this->material();
        $this->conStock($material, 4);
        StudyMaterialConsumption::create([
            'study_id' => $study->id, 'material_id' => $material->id, 'quantity' => 10,
        ]);

        $this->assertSame(1, $this->servicio()->backfillMissingMovements($study));
        $this->assertSame('0.00', (string) MaterialStock::where('material_id', $material->id)->value('quantity'));
        $this->assertSame(0, MaterialStock::where('quantity', '<', 0)->count());
        $this->assertSame('4.00', (string) StudyMaterialConsumption::where('study_id', $study->id)->value('applied_quantity'));

        // Y la segunda corrida no vuelve a tocar nada (ya tiene su movimiento).
        $this->assertSame(0, $this->servicio()->backfillMissingMovements($study));
        $this->assertSame(1, MaterialEntry::where('material_id', $material->id)->count());
    }

    public function test_una_linea_anterior_a_la_columna_se_lee_como_lo_registrado(): void
    {
        // Compatibilidad: `applied_quantity` es NULL en las líneas viejas y la
        // migración NO las rellena (no hay evidencia de cuánto movieron). El
        // servicio las lee como «lo registrado», que es lo que suponía el código
        // anterior, y las convierte en número real en cuanto las toca.
        $study = $this->estudio();
        $material = $this->material();
        $this->conStock($material, 10);

        $linea = StudyMaterialConsumption::create([
            'study_id' => $study->id, 'material_id' => $material->id, 'quantity' => 6,
        ]);
        $this->assertNull($linea->applied_quantity);

        // Corregir 6 → 4 devuelve 2 (no 4, ni 6).
        $this->servicio()->sync($study, [['material_id' => $material->id, 'quantity' => 4]], $this->admin->id);
        $this->assertSame('12.00', (string) MaterialStock::where('material_id', $material->id)->value('quantity'));
        $this->assertSame('4.00', (string) $linea->fresh()->applied_quantity);
    }

    // ═════════ 2. Factor de precio de venta («factor X») ═════════

    public function test_el_factor_se_resuelve_producto_categoria_configuracion(): void
    {
        Setting::set('precio_venta_factor', 1.5);

        $familia = ProductCategory::create([
            'name' => 'Material de curación', 'slug' => 'curacion',
            'is_medication' => false, 'price_factor' => 2.0, 'active' => true,
        ]);

        // 1. Sin categoría ni factor propio → el de configuración.
        $suelto = $this->material(['cost' => 100]);
        $this->assertSame(1.5, $suelto->priceFactor());
        $this->assertSame('configuracion', $suelto->priceFactorSource());
        $this->assertSame(150.0, $suelto->suggestedSalePrice());

        // 2. Con categoría → el de la familia (el nivel al que se negocia).
        $deFamilia = $this->material(['cost' => 100, 'product_category_id' => $familia->id]);
        $this->assertSame(2.0, $deFamilia->priceFactor());
        $this->assertSame('categoria', $deFamilia->priceFactorSource());
        $this->assertSame(200.0, $deFamilia->suggestedSalePrice());

        // 3. Con factor propio → la excepción gana.
        $excepcion = $this->material(['cost' => 100, 'product_category_id' => $familia->id, 'price_factor' => 3.25]);
        $this->assertSame(3.25, $excepcion->priceFactor());
        $this->assertSame('producto', $excepcion->priceFactorSource());
        $this->assertSame(325.0, $excepcion->suggestedSalePrice());
    }

    public function test_un_factor_invalido_no_regala_el_producto(): void
    {
        // Un 0 mal capturado en configuración vaciaría la caja: se ignora.
        Setting::set('precio_venta_factor', 0);
        $this->assertSame(1.4, Material::defaultPriceFactor());

        $m = $this->material(['cost' => 200]);
        $this->assertSame(280.0, $m->suggestedSalePrice());
    }

    public function test_el_precio_calculado_sigue_al_costo_y_el_manual_no(): void
    {
        Setting::set('precio_venta_factor', 2);
        $m = $this->material(['cost' => 100]);

        $this->assertFalse($m->salePriceIsManual());
        $this->assertSame(200.0, $m->salePrice());

        // Sube el costo: el calculado se mueve solo.
        $m->update(['cost' => 150]);
        $this->assertSame(300.0, $m->fresh()->salePrice());

        // Fijado a mano: el cálculo ya no lo pisa.
        $m->update(['sale_price' => 275]);
        $this->assertTrue($m->fresh()->salePriceIsManual());
        $this->assertSame(275.0, $m->fresh()->salePrice());
        $m->update(['cost' => 400]);
        $this->assertSame(275.0, $m->fresh()->salePrice(), 'El precio manual no se recalcula solo');
    }

    public function test_el_precio_de_venta_se_captura_y_se_borra_desde_la_pantalla(): void
    {
        Setting::set('precio_venta_factor', 2);

        $this->actingAs($this->admin)->post('/inventory/materials', [
            'name' => 'Implante mamario', 'provider' => 'Implantes Ejemplo', 'measure_unit' => 'Pieza',
            'presentation' => 'Caja', 'cost' => 1000, 'min_quantity' => 1,
            'price_factor' => 1.8, 'sale_price' => 2100, 'active' => true,
        ])->assertSessionHasNoErrors();

        $m = Material::where('name', 'Implante mamario')->firstOrFail();
        $this->assertSame(1.8, (float) $m->price_factor);
        $this->assertSame(2100.0, $m->salePrice());
        $this->assertSame(1800.0, $m->suggestedSalePrice(), 'El calculado sigue disponible como referencia');

        // Vaciar los campos en pantalla llega como cadena vacía. Vacío significa
        // «hereda» y «calculado», no «cero»: si `numeric` los rechazara, el
        // usuario no podría volver nunca al precio automático.
        $this->actingAs($this->admin)->put("/inventory/materials/{$m->id}", [
            'name' => 'Implante mamario', 'provider' => 'Implantes Ejemplo', 'measure_unit' => 'Pieza',
            'presentation' => 'Caja', 'cost' => 1000, 'min_quantity' => 1,
            'price_factor' => '', 'sale_price' => '', 'active' => true,
        ])->assertSessionHasNoErrors();

        $m->refresh();
        $this->assertNull($m->price_factor);
        $this->assertNull($m->sale_price);
        $this->assertSame(2000.0, $m->salePrice(), 'Vuelve al calculado con el factor de configuración');
    }

    public function test_el_factor_de_la_familia_se_edita_en_catalogos_sin_borrarse_al_renombrar(): void
    {
        $familia = ProductCategory::create([
            'name' => 'Medicamento', 'slug' => 'medicamento', 'is_medication' => true, 'active' => true,
        ]);

        $this->actingAs($this->admin)->post('/catalogs/product-categories', [
            'id' => $familia->id, 'name' => 'Medicamento', 'is_medication' => true,
            'price_factor' => 2.5, 'active' => true,
        ])->assertSessionHasNoErrors();
        $this->assertSame('2.500', (string) $familia->fresh()->price_factor);

        // Otra pantalla corrige el NOMBRE y no manda el factor: no se borra.
        $this->actingAs($this->admin)->post('/catalogs/product-categories', [
            'id' => $familia->id, 'name' => 'Medicamentos', 'is_medication' => true, 'active' => true,
        ])->assertSessionHasNoErrors();
        $this->assertSame('2.500', (string) $familia->fresh()->price_factor, 'Renombrar no borra el margen de la familia');

        // Vaciarlo a propósito SÍ lo suelta (vuelve a heredar de configuración).
        $this->actingAs($this->admin)->post('/catalogs/product-categories', [
            'id' => $familia->id, 'name' => 'Medicamentos', 'is_medication' => true,
            'price_factor' => '', 'active' => true,
        ])->assertSessionHasNoErrors();
        $this->assertNull($familia->fresh()->price_factor);
    }

    public function test_la_configuracion_del_modulo_se_edita_sin_programador(): void
    {
        $this->actingAs($this->admin)->post('/inventory/config', [
            'precio_venta_factor' => 1.75,
            'correo_almacen' => 'almacen@ejemplo.test',
            'oc_automatica_enabled' => true,
            'oc_factor_reposicion' => 3,
        ])->assertSessionHasNoErrors();

        $this->assertSame(1.75, Material::defaultPriceFactor());
        $this->assertSame('almacen@ejemplo.test', PurchaseOrder::correoDeSalida());
        $this->assertSame(3.0, app(PurchaseOrderAutomationService::class)->factorReposicion());
        $this->assertDatabaseHas('audit_log', ['action' => 'INVENTORY_CONFIG_SAVE']);
    }

    // ═════════ 3. Órdenes de compra automáticas y circuito de compra ═════════

    public function test_bajar_del_minimo_genera_una_orden_por_proveedor_en_borrador(): void
    {
        $norte = Supplier::create(['name' => 'Distribuidora Norte', 'email' => 'ventas@distribuidora-norte.test', 'active' => true]);
        $otro = Supplier::create(['name' => 'Distribuidora Sur', 'email' => 'ventas@distribuidora-sur.test', 'active' => true]);

        $a = $this->material(['name' => 'Gasa', 'min_quantity' => 10, 'cost' => 12, 'supplier_id' => $norte->id]);
        $b = $this->material(['name' => 'Venda', 'min_quantity' => 10, 'cost' => 20, 'supplier_id' => $norte->id]);
        $c = $this->material(['name' => 'Solución', 'min_quantity' => 5, 'cost' => 30, 'supplier_id' => $otro->id]);
        $suficiente = $this->material(['name' => 'Cinta', 'min_quantity' => 5, 'cost' => 8, 'supplier_id' => $norte->id]);

        $this->conStock($a, 2);
        $this->conStock($b, 0);
        $this->conStock($c, 4);
        $this->conStock($suficiente, 50); // por encima del mínimo: no entra

        $ordenes = app(PurchaseOrderAutomationService::class)->generateForLowStock(null, $this->admin->id);

        $this->assertCount(2, $ordenes, 'Un pedido por proveedor, no uno por renglón');
        $this->assertTrue($ordenes->every(fn ($o) => $o->status === 'borrador'),
            'El sistema propone; la compra la sigue autorizando una persona');
        $this->assertTrue($ordenes->every(fn ($o) => $o->auto_generated));

        $deNorte = $ordenes->firstWhere('supplier_id', $norte->id);
        $this->assertCount(2, $deNorte->items);
        // Nivel objetivo = mínimo × 2 (factor por omisión): 20 − 2 = 18 y 20 − 0 = 20.
        $this->assertSame(18.0, (float) $deNorte->items->firstWhere('material_id', $a->id)->quantity);
        $this->assertSame(20.0, (float) $deNorte->items->firstWhere('material_id', $b->id)->quantity);
        $this->assertSame(18.0 * 12 + 20.0 * 20, (float) $deNorte->total);
        $this->assertStringContainsString('mínimo', $deNorte->notes);
    }

    public function test_no_se_genera_una_segunda_orden_para_lo_que_ya_esta_pedido(): void
    {
        $material = $this->material(['min_quantity' => 10, 'cost' => 12]);
        $this->conStock($material, 1);
        $motor = app(PurchaseOrderAutomationService::class);

        $this->assertCount(1, $motor->generateForLowStock());
        // Segunda y tercera corrida: la orden abierta ya lo cubre.
        $this->assertCount(0, $motor->generateForLowStock());
        $this->assertCount(0, $motor->generateForLowStock());
        $this->assertSame(1, PurchaseOrder::count());

        // Cancelada la orden, el producto vuelve a quedar descubierto.
        PurchaseOrder::first()->update(['status' => 'cancelada']);
        $this->assertCount(1, $motor->generateForLowStock());
        $this->assertSame(2, PurchaseOrder::count());
    }

    public function test_el_consumo_que_cruza_el_minimo_dispara_la_reposicion(): void
    {
        $study = $this->estudio();
        $material = $this->material(['name' => 'Sutura nylon', 'min_quantity' => 10, 'cost' => 45]);
        $this->conStock($material, 12);

        $this->assertSame(0, PurchaseOrder::count());

        $this->actingAs($this->admin)->put("/studies/{$study->id}/materials", [
            'items' => [['material_id' => $material->id, 'quantity' => 8]],
        ])->assertSessionHasNoErrors();

        // 12 − 8 = 4, por debajo del mínimo de 10 → orden en borrador.
        $orden = PurchaseOrder::first();
        $this->assertNotNull($orden, 'El consumo es EL momento en que la existencia cruza el mínimo');
        $this->assertSame('borrador', $orden->status);
        $this->assertTrue($orden->auto_generated);
        $this->assertSame($this->principal->id, $orden->branch_id);
    }

    public function test_apagada_la_reposicion_el_consumo_no_genera_ordenes(): void
    {
        Setting::set('oc_automatica_enabled', false);

        $study = $this->estudio();
        $material = $this->material(['min_quantity' => 10]);
        $this->conStock($material, 12);

        $this->actingAs($this->admin)->put("/studies/{$study->id}/materials", [
            'items' => [['material_id' => $material->id, 'quantity' => 8]],
        ])->assertSessionHasNoErrors();

        $this->assertSame(0, PurchaseOrder::count());
    }

    public function test_el_boton_de_reposicion_genera_lo_que_la_pantalla_anuncia(): void
    {
        $material = $this->material(['name' => 'Ketorolaco', 'min_quantity' => 6, 'cost' => 32]);
        $this->conStock($material, 1);

        // Lo que la pantalla anuncia ANTES de pulsar el botón…
        $this->actingAs($this->admin)->get('/inventory')->assertOk()
            ->assertInertia(function (AssertableInertia $page) use ($material) {
                $sugerida = collect($page->toArray()['props']['reposicionSugerida']);
                $this->assertCount(1, $sugerida);
                $this->assertSame($material->id, $sugerida->first()['material_id']);
                $this->assertSame(11.0, (float) $sugerida->first()['quantity'], '6×2 − 1');
            });

        // …es lo que genera al pulsarlo.
        $this->actingAs($this->admin)->post('/inventory/purchase-orders/auto')->assertSessionHasNoErrors();
        $this->assertSame(1, PurchaseOrder::count());
        $this->assertSame(11.0, (float) PurchaseOrder::first()->items->first()->quantity);
        $this->assertDatabaseHas('audit_log', ['action' => 'PURCHASE_ORDER_AUTO']);
    }

    public function test_no_se_manda_a_autorizar_una_orden_sin_cotizacion(): void
    {
        $orden = $this->ordenBorrador();

        // Autorizar sin un precio de proveedor a la vista es firmar en blanco.
        $this->actingAs($this->admin)
            ->post("/inventory/purchase-orders/{$orden->id}/status", ['status' => 'por_autorizar'])
            ->assertSessionHasErrors('error');
        $this->assertSame('borrador', $orden->fresh()->status);

        $this->actingAs($this->admin)
            ->post("/inventory/purchase-orders/{$orden->id}/quotes", [
                'amount' => 1500, 'folio' => 'COT-77', 'quote_date' => now()->toDateString(),
            ])->assertSessionHasNoErrors();
        $this->assertSame(1, PurchaseQuote::where('purchase_order_id', $orden->id)->count());

        $this->actingAs($this->admin)
            ->post("/inventory/purchase-orders/{$orden->id}/status", ['status' => 'por_autorizar'])
            ->assertSessionHasNoErrors();
        $this->assertSame('por_autorizar', $orden->fresh()->status);
    }

    public function test_las_transiciones_prohibidas_se_rechazan(): void
    {
        $orden = $this->ordenBorrador();

        // El agujero viejo: de borrador directo a enviada, saltándose la
        // autorización. «Autorizada» era decorativa.
        foreach (['enviada', 'recibida', 'autorizada'] as $salto) {
            $this->actingAs($this->admin)
                ->post("/inventory/purchase-orders/{$orden->id}/status", ['status' => $salto])
                ->assertSessionHasErrors('error');
            $this->assertSame('borrador', $orden->fresh()->status, "No se puede saltar a {$salto}");
        }

        // Y enviar por su propia ruta tampoco se salta la autorización.
        $this->actingAs($this->admin)
            ->post("/inventory/purchase-orders/{$orden->id}/send")
            ->assertSessionHasErrors('error');
        $this->assertNull($orden->fresh()->sent_at);
    }

    public function test_el_circuito_completo_deja_rastro_y_envia_desde_el_correo_configurable(): void
    {
        Mail::fake();
        Setting::set('correo_almacen', 'almacen@his.test');

        $orden = $this->ordenBorrador();
        PurchaseQuote::create([
            'purchase_order_id' => $orden->id, 'supplier_id' => $orden->supplier_id,
            'amount' => 1500, 'quote_date' => now()->toDateString(),
        ]);

        $this->actingAs($this->admin)->post("/inventory/purchase-orders/{$orden->id}/status", ['status' => 'por_autorizar'])
            ->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post("/inventory/purchase-orders/{$orden->id}/status", ['status' => 'autorizada'])
            ->assertSessionHasNoErrors();

        $orden->refresh();
        $this->assertSame('autorizada', $orden->status);
        $this->assertSame($this->admin->id, $orden->authorized_by, 'Sin el «quién» no hay reclamación posible');
        $this->assertNotNull($orden->authorized_at);

        $this->actingAs($this->admin)->post("/inventory/purchase-orders/{$orden->id}/send")
            ->assertSessionHasNoErrors();

        $orden->refresh();
        $this->assertSame('enviada', $orden->status);
        $this->assertSame('ventas@proveedor.test', $orden->sent_to);
        // El remitente sale de configuración, NUNCA del código: es la condición
        // para que este repo siga sirviendo como demo (hallazgo).
        $this->assertSame('almacen@his.test', $orden->sent_from);
        $this->assertNull($orden->send_error);
        Mail::assertSent(\App\Mail\PurchaseOrderMail::class, fn ($mail) => $mail->hasTo('ventas@proveedor.test'));

        // Recibir ingresa la mercancía (lo que ya hacía) y cierra el circuito.
        $item = $orden->items->first();
        $this->actingAs($this->admin)->post("/inventory/purchase-orders/{$orden->id}/status", ['status' => 'recibida'])
            ->assertSessionHasNoErrors();
        $this->assertSame('recibida', $orden->fresh()->status);
        $this->assertSame('10.00', (string) MaterialStock::where('material_id', $item->material_id)
            ->where('branch_id', $orden->branch_id)->value('quantity'));
    }

    public function test_enviar_sin_correo_de_proveedor_avisa_en_vez_de_fingir(): void
    {
        Mail::fake();
        $sinCorreo = Supplier::create(['name' => 'Sin correo', 'active' => true]);
        $orden = $this->ordenBorrador($sinCorreo);
        PurchaseQuote::create(['purchase_order_id' => $orden->id, 'amount' => 100, 'quote_date' => now()->toDateString()]);

        $this->actingAs($this->admin)->post("/inventory/purchase-orders/{$orden->id}/status", ['status' => 'por_autorizar']);
        $this->actingAs($this->admin)->post("/inventory/purchase-orders/{$orden->id}/status", ['status' => 'autorizada']);

        $this->actingAs($this->admin)->post("/inventory/purchase-orders/{$orden->id}/send")
            ->assertSessionHasErrors('error');

        $this->assertSame('autorizada', $orden->fresh()->status, 'No se marca enviada lo que no salió');
        Mail::assertNothingSent();
    }

    public function test_la_factura_de_proveedor_se_liga_a_su_orden_y_se_paga_una_sola_vez(): void
    {
        $orden = $this->ordenBorrador();

        $this->actingAs($this->admin)->post('/inventory/supplier-invoices', [
            'supplier_id' => $orden->supplier_id,
            'purchase_order_id' => $orden->id,
            'invoice_number' => 'A-1234',
            'invoice_date' => now()->subDays(10)->toDateString(),
            'due_date' => now()->subDay()->toDateString(),
            'amount' => 1500,
        ])->assertSessionHasNoErrors();

        $factura = SupplierInvoice::firstOrFail();
        $this->assertSame('pendiente', $factura->status);
        $this->assertSame($orden->id, $factura->purchase_order_id);
        $this->assertTrue($factura->estaVencida(), 'Pendiente y con vencimiento pasado: es lo que cuesta recargos');

        // Capturarla otra vez ACTUALIZA, no duplica: capturar dos veces la misma
        // factura es la puerta por la que se paga dos veces lo mismo.
        $this->actingAs($this->admin)->post('/inventory/supplier-invoices', [
            'supplier_id' => $orden->supplier_id,
            'purchase_order_id' => $orden->id,
            'invoice_number' => 'A-1234',
            'invoice_date' => now()->subDays(10)->toDateString(),
            'amount' => 1600,
        ])->assertSessionHasNoErrors();
        $this->assertSame(1, SupplierInvoice::count());
        $this->assertSame('1600.00', (string) SupplierInvoice::first()->amount);

        $this->actingAs($this->admin)->post("/inventory/supplier-invoices/{$factura->id}/pay")
            ->assertSessionHasNoErrors();
        $factura->refresh();
        $this->assertSame('pagada', $factura->status);
        $this->assertSame($this->admin->id, $factura->paid_by);
        $this->assertNotNull($factura->paid_at);

        // Pagarla de nuevo no vuelve a marcar nada.
        $pagoOriginal = $factura->paid_at;
        $this->actingAs($this->admin)->post("/inventory/supplier-invoices/{$factura->id}/pay")
            ->assertSessionHasErrors('error');
        $this->assertEquals($pagoOriginal, $factura->fresh()->paid_at);
    }

    public function test_la_pantalla_sirve_el_reporte_de_compras_por_proveedor_y_el_total_de_ordenes(): void
    {
        $orden = $this->ordenBorrador();
        SupplierInvoice::create([
            'supplier_id' => $orden->supplier_id, 'purchase_order_id' => $orden->id,
            'invoice_number' => 'A-1', 'invoice_date' => now()->toDateString(),
            'due_date' => now()->subDays(3)->toDateString(), 'amount' => 900, 'status' => 'pendiente',
        ]);
        SupplierInvoice::create([
            'supplier_id' => $orden->supplier_id, 'invoice_number' => 'A-2',
            'invoice_date' => now()->toDateString(), 'amount' => 600, 'status' => 'pagada',
        ]);

        $this->actingAs($this->admin)->get('/inventory')->assertOk()
            ->assertInertia(function (AssertableInertia $page) use ($orden) {
                $props = $page->toArray()['props'];

                $this->assertSame(1, $props['poSummary']['total']);
                $this->assertSame(1500.0, (float) $props['poSummary']['monto']);

                $reporte = collect($props['comprasPorProveedor'])->firstWhere('supplier_id', $orden->supplier_id);
                $this->assertNotNull($reporte);
                $this->assertSame(1, $reporte['ordenes']);
                $this->assertSame(2, $reporte['facturas']);
                $this->assertSame(1, $reporte['pendientes']);
                $this->assertSame(900.0, (float) $reporte['monto_pendiente']);
                $this->assertSame(600.0, (float) $reporte['monto_pagado']);
                $this->assertSame(1, $reporte['vencidas']);

                // Y las facturas viajan con su bandera de vencida ya resuelta en
                // el servidor (la pantalla no recalcula fechas).
                $facturas = collect($props['supplierInvoices']);
                $this->assertTrue($facturas->firstWhere('invoice_number', 'A-1')['vencida']);
                $this->assertFalse($facturas->firstWhere('invoice_number', 'A-2')['vencida']);
            });
    }

    // ═════════ 4. La lista de inventario ═════════

    public function test_la_lista_sirve_precio_de_venta_marca_disponibles_y_utilizadas_por_fechas(): void
    {
        Setting::set('precio_venta_factor', 2);

        $proveedor = Supplier::create(['name' => 'Distribuidora Norte', 'active' => true]);
        $material = $this->material([
            'name' => 'Gasa estéril', 'cost' => 25, 'brand_name' => 'Norte Premium',
            'supplier_id' => $proveedor->id, 'min_quantity' => 5,
        ]);
        $this->conStock($material, 40);
        $this->conStock($material, 10, $this->sucursal);

        // Dos consumos: uno DENTRO del rango y otro fuera.
        $dentro = $this->estudio();
        $dentro->update(['study_date' => now()->subDays(3)]);
        $this->servicio()->sync($dentro, [['material_id' => $material->id, 'quantity' => 6]], $this->admin->id);

        $fuera = $this->estudio();
        $fuera->update(['study_date' => now()->subDays(80)]);
        $this->servicio()->sync($fuera, [['material_id' => $material->id, 'quantity' => 9]], $this->admin->id);

        $this->actingAs($this->admin)->get('/inventory')->assertOk()
            ->assertInertia(function (AssertableInertia $page) use ($material) {
                $props = $page->toArray()['props'];
                $fila = collect($props['materials'])->firstWhere('id', $material->id);

                $this->assertSame('Distribuidora Norte', $fila['supplier']['name'], 'Proveedor');
                $this->assertSame('Norte Premium', $fila['brand_name'], 'Marca');
                $this->assertSame('25.00', (string) $fila['cost'], 'Precio unitario');
                $this->assertSame(50.0, (float) $fila['sale_price_effective'], 'Precio de venta = costo × factor');
                $this->assertSame(2.0, (float) $fila['price_factor_effective']);
                $this->assertFalse($fila['sale_price_manual']);
                // Cantidades disponibles por unidad (la tabla pinta una columna por unidad).
                $this->assertCount(2, $fila['stocks']);
                // Utilizadas EN EL RANGO (últimos 30 días por omisión): 6, no 15.
                $this->assertSame(6.0, (float) $fila['used_in_period']);
                $this->assertArrayHasKey('from', $props['usageRange']);
            });

        // Con un rango que abarca los dos consumos, la cifra cambia a 15.
        $this->actingAs($this->admin)
            ->get('/inventory?used_from=' . now()->subDays(120)->toDateString() . '&used_to=' . now()->toDateString())
            ->assertOk()
            ->assertInertia(function (AssertableInertia $page) use ($material) {
                $fila = collect($page->toArray()['props']['materials'])->firstWhere('id', $material->id);
                $this->assertSame(15.0, (float) $fila['used_in_period']);
            });
    }

    public function test_el_consumo_del_dia_del_corte_entra_en_el_rango(): void
    {
        // El clásico: comparar una fecha contra un datetime deja fuera el propio
        // día del cierre. Se prueba en AMBOS extremos.
        $material = $this->material();
        $this->conStock($material, 100);

        $hoy = $this->estudio();
        $hoy->update(['study_date' => now()->setTime(23, 45)]);
        $this->servicio()->sync($hoy, [['material_id' => $material->id, 'quantity' => 4]], $this->admin->id);

        $this->actingAs($this->admin)
            ->get('/inventory?used_from=' . now()->toDateString() . '&used_to=' . now()->toDateString())
            ->assertOk()
            ->assertInertia(function (AssertableInertia $page) use ($material) {
                $fila = collect($page->toArray()['props']['materials'])->firstWhere('id', $material->id);
                $this->assertSame(4.0, (float) $fila['used_in_period'], 'El día del corte cuenta en los dos extremos');
            });
    }

    public function test_quien_no_gestiona_inventario_no_autoriza_ni_paga_ni_configura(): void
    {
        // El circuito de compra mueve dinero: autorizar, enviar al proveedor y
        // marcar facturas pagadas tienen que quedar detrás del mismo gate que el
        // resto del almacén. Un endpoint nuevo sin candado es una escalada de
        // privilegio silenciosa.
        $medico = $this->user(UserRole::MEDICO, $this->principal->id);
        $orden = $this->ordenBorrador();
        $factura = SupplierInvoice::create([
            'supplier_id' => $orden->supplier_id, 'invoice_number' => 'X-1',
            'invoice_date' => now()->toDateString(), 'amount' => 100, 'status' => 'pendiente',
        ]);

        $this->actingAs($medico)->post("/inventory/purchase-orders/{$orden->id}/status", ['status' => 'autorizada'])->assertStatus(403);
        $this->actingAs($medico)->post("/inventory/purchase-orders/{$orden->id}/send")->assertStatus(403);
        $this->actingAs($medico)->post("/inventory/purchase-orders/{$orden->id}/quotes", ['amount' => 1])->assertStatus(403);
        $this->actingAs($medico)->post('/inventory/purchase-orders/auto')->assertStatus(403);
        $this->actingAs($medico)->post("/inventory/supplier-invoices/{$factura->id}/pay")->assertStatus(403);
        $this->actingAs($medico)->post('/inventory/config', [
            'precio_venta_factor' => 9, 'oc_automatica_enabled' => true, 'oc_factor_reposicion' => 2,
        ])->assertStatus(403);

        $this->assertSame('borrador', $orden->fresh()->status);
        $this->assertSame('pendiente', $factura->fresh()->status);
        $this->assertSame(0, PurchaseQuote::count());
        $this->assertSame(1.4, Material::defaultPriceFactor(), 'La configuración no se movió');
    }

    public function test_el_archivo_de_la_cotizacion_se_guarda_privado_y_se_puede_volver_a_ver(): void
    {
        // «Cargar cotizaciones» sin poder abrirlas después es un cajón sin llave.
        // Y el archivo NO puede vivir en disco público: lleva precios pactados.
        \Illuminate\Support\Facades\Storage::fake(config('filesystems.uploads_disk', 'local'));
        $orden = $this->ordenBorrador();

        $this->actingAs($this->admin)->post("/inventory/purchase-orders/{$orden->id}/quotes", [
            'amount' => 1500,
            'folio' => 'COT-9',
            'file' => \Illuminate\Http\UploadedFile::fake()->create('cotizacion.pdf', 20, 'application/pdf'),
        ])->assertSessionHasNoErrors();

        $cotizacion = PurchaseQuote::firstOrFail();
        $this->assertNotNull($cotizacion->file_path);
        $this->assertStringStartsWith('purchase-quotes/', $cotizacion->file_path);
        \Illuminate\Support\Facades\Storage::disk(config('filesystems.uploads_disk', 'local'))
            ->assertExists($cotizacion->file_path);

        $this->actingAs($this->admin)->get("/inventory/attachments/quote/{$cotizacion->id}")->assertOk();

        // Una cotización sin archivo no finge tener uno.
        $sinArchivo = PurchaseQuote::create([
            'purchase_order_id' => $orden->id, 'amount' => 10, 'quote_date' => now()->toDateString(),
        ]);
        $this->actingAs($this->admin)->get("/inventory/attachments/quote/{$sinArchivo->id}")->assertNotFound();
        $this->actingAs($this->admin)->get('/inventory/attachments/otro/1')->assertNotFound();
    }

    public function test_el_sembrado_demo_compra_antes_de_gastar_y_es_idempotente(): void
    {
        // El seeder de demostración consumía insumos que NUNCA habían entrado al
        // almacén: sembraba un gasto sin la compra que lo respalda, que es
        // exactamente lo que producía existencias imposibles. Con el rechazo
        // activo eso ya no pasa desapercibido — reventaría el sembrado.
        Payer::firstOrCreate(['name' => 'Particular'], ['active' => true]);
        $modalidad = \App\Models\Modality::firstOrCreate(['name' => 'QX'], ['active' => true]);
        \App\Models\StudyType::firstOrCreate(
            ['name' => 'Rinoplastia funcional'],
            ['modality_id' => $modalidad->id, 'active' => true],
        );

        $sembrar = fn () => (new \Database\Seeders\DemoSurgicalDocsSeeder)->run();

        $sembrar();
        $primeras = MaterialStock::orderBy('material_id')->pluck('quantity', 'material_id')->all();
        $this->assertNotEmpty($primeras, 'El sembrado tiene que dejar existencias');
        $this->assertSame(0, MaterialStock::where('quantity', '<', 0)->count());

        // Correrlo de nuevo deja el almacén EXACTAMENTE igual.
        $sembrar();
        $this->assertSame($primeras, MaterialStock::orderBy('material_id')->pluck('quantity', 'material_id')->all(),
            'Sembrar dos veces no puede mover el inventario');
    }

    // ═════════ 5. La pantalla y el backend no se separan ═════════

    /** El bloque `<script>` del archivo (donde viven props, computed y métodos). */
    private function inventoryVue(): array
    {
        $path = resource_path('js/Pages/Inventory.vue');
        $this->assertFileExists($path);
        $vue = file_get_contents($path);

        $corte = strpos($vue, "\n<script>");
        $this->assertNotFalse($corte, 'Inventory.vue perdió su bloque <script>.');

        return ['template' => substr($vue, 0, $corte), 'script' => substr($vue, $corte)];
    }

    public function test_la_pantalla_declara_los_props_y_helpers_nuevos_que_usa(): void
    {
        // La lección cara de este árbol: el backend responde perfecto mientras la
        // pantalla está rota. Inventarios llegó a tener 6 defectos por desajuste
        // plantilla↔script (props no declarados y funciones inexistentes) y
        // ninguna prueba de servidor podía verlo. Estas dos leen el .vue.
        ['template' => $template, 'script' => $script] = $this->inventoryVue();

        // Lo que la PLANTILLA pinta directamente.
        foreach (['poSummary', 'supplierInvoices', 'comprasPorProveedor', 'reposicionSugerida'] as $prop) {
            $this->assertStringContainsString($prop, $template, "La plantilla dejó de usar `{$prop}`.");
        }

        // Lo que consume el SCRIPT (etiquetas, transiciones, rango y configuración
        // se leen con `this.`, no se pintan crudos). Un prop que llega y nadie
        // toca es backend hablando solo.
        foreach (['poLabels', 'poTransitions', 'usageRange', 'inventoryConfig'] as $prop) {
            $this->assertStringContainsString('this.' . $prop, $script, "Nadie lee el prop `{$prop}`.");
        }

        // Y TODOS tienen que estar DECLARADOS como prop, o Vue los ignora y lo
        // que manda el controlador se tira sin avisar.
        foreach ([
            'poLabels', 'poTransitions', 'poSummary', 'supplierInvoices',
            'comprasPorProveedor', 'reposicionSugerida', 'usageRange', 'inventoryConfig',
        ] as $prop) {
            $this->assertMatchesRegularExpression(
                '/^\s{4}' . $prop . ':/m',
                $script,
                "Inventory.vue usa `{$prop}` pero no lo declara como prop: llega del backend y se tira.",
            );
        }

        foreach ([
            'poLabel', 'canPoGoTo', 'poTone', 'generateAutoPos', 'openQuoteModal', 'saveQuote',
            'sendPo', 'openInvoiceModal', 'saveInvoice', 'payInvoice', 'openConfigModal', 'saveConfig',
            'applyUsageRange', 'totalQuantity', 'formPriceFactor', 'formPriceFactorSource',
            'formSuggestedSalePrice', 'formEffectiveSalePrice', 'pendingInvoices', 'pendingInvoicesTotal',
        ] as $helper) {
            $this->assertStringContainsString($helper, $template, "La plantilla dejó de usar `{$helper}`.");
            $this->assertMatchesRegularExpression(
                '/^\s{4}' . $helper . '\s*\(/m',
                $script,
                "Inventory.vue llama a `{$helper}` en la plantilla y no lo define en el <script>.",
            );
        }

        // Los campos de precio tienen que nacer en `data`: Vue no hace reactivo
        // lo que aparece después, y un campo así se captura sin enviarse nunca.
        preg_match('/function emptyMaterialForm\(\)\s*\{.*?\n\}/s', $script, $m);
        $this->assertNotEmpty($m, 'Desapareció el formulario base del material.');
        foreach (['price_factor:', 'sale_price:'] as $campo) {
            $this->assertStringContainsString($campo, $m[0], "El formulario de material no declara `{$campo}`.");
        }

        // Y las rutas que la pantalla invoca existen de verdad.
        foreach ([
            'inventory.po.auto', 'inventory.po.quotes', 'inventory.po.send',
            'inventory.supplier-invoices.store', 'inventory.supplier-invoices.pay', 'inventory.config',
        ] as $ruta) {
            $this->assertTrue(\Illuminate\Support\Facades\Route::has($ruta), "Falta la ruta {$ruta}.");
        }
    }

    public function test_la_pantalla_solo_ofrece_los_botones_que_el_servidor_acepta(): void
    {
        // La máquina de estados es UNA (PurchaseOrder::TRANSITIONS) y la pantalla
        // la consulta con `canPoGoTo`. Duplicarla en JavaScript era garantizar que
        // un día la pantalla ofreciera un botón que el servidor rechaza.
        ['template' => $template, 'script' => $script] = $this->inventoryVue();

        $this->assertStringContainsString('canPoGoTo(po,', $template);
        preg_match('/canPoGoTo\(po, status\)\s*\{.*?\n    \},/s', $script, $m);
        $this->assertNotEmpty($m, 'No se pudo leer canPoGoTo().');
        $this->assertStringContainsString('poTransitions', $m[0],
            'canPoGoTo() no consulta la tabla de transiciones del backend.');

        // Y ningún estado del backend se quedó sin etiqueta legible.
        foreach (PurchaseOrder::STATUSES as $estado) {
            $this->assertArrayHasKey($estado, PurchaseOrder::LABELS, "El estado {$estado} no tiene etiqueta.");
            $this->assertArrayHasKey($estado, PurchaseOrder::TRANSITIONS, "El estado {$estado} no está en la máquina.");
        }
    }

    // ═════════ 6. Migraciones ═════════

    public function test_las_migraciones_nuevas_soportan_up_down_up(): void
    {
        $this->assertTrue(Schema::hasColumn('study_material_consumptions', 'applied_quantity'));
        $this->assertTrue(Schema::hasColumn('materials', 'price_factor'));
        $this->assertTrue(Schema::hasTable('supplier_invoices'));

        $mConsumo = require database_path('migrations/2026_08_29_000100_add_applied_quantity_to_study_material_consumptions.php');
        $mPrecio = require database_path('migrations/2026_08_29_000200_add_sale_price_factor_to_materials.php');
        $mCompra = require database_path('migrations/2026_08_29_000300_create_purchase_flow_tables.php');

        $mCompra->down();
        $mPrecio->down();
        $mConsumo->down();

        $this->assertFalse(Schema::hasColumn('study_material_consumptions', 'applied_quantity'));
        $this->assertFalse(Schema::hasColumn('materials', 'price_factor'));
        $this->assertFalse(Schema::hasColumn('materials', 'sale_price'));
        $this->assertFalse(Schema::hasColumn('product_categories', 'price_factor'));
        $this->assertFalse(Schema::hasTable('purchase_quotes'));
        $this->assertFalse(Schema::hasTable('supplier_invoices'));
        $this->assertFalse(Schema::hasColumn('purchase_orders', 'authorized_by'));
        // ADITIVAS: lo que ya existía sigue en pie.
        $this->assertTrue(Schema::hasTable('purchase_orders'));
        $this->assertTrue(Schema::hasColumn('purchase_orders', 'folio'));
        $this->assertTrue(Schema::hasColumn('materials', 'cost'));
        $this->assertTrue(Schema::hasColumn('study_material_consumptions', 'quantity'));

        $mConsumo->up();
        $mPrecio->up();
        $mCompra->up();

        $this->assertTrue(Schema::hasColumn('study_material_consumptions', 'applied_quantity'));
        $this->assertTrue(Schema::hasColumn('materials', 'sale_price'));
        $this->assertTrue(Schema::hasTable('purchase_quotes'));
        $this->assertTrue(Schema::hasColumn('purchase_orders', 'sent_from'));

        // Y la estructura reconstruida SIRVE (no solo existe).
        $material = $this->material(['cost' => 10, 'price_factor' => 2.5]);
        $this->assertSame(25.0, $material->fresh()->suggestedSalePrice());

        // Reejecutar `up()` sobre lo ya migrado no truena (varias ventanas
        // trabajan sobre este árbol y una migración a medias deja la base rota).
        $mConsumo->up();
        $mPrecio->up();
        $mCompra->up();
        $this->assertTrue(Schema::hasColumn('materials', 'sale_price'));
    }

    /** Orden en borrador con proveedor, correo y un renglón de 10 piezas. */
    private function ordenBorrador(?Supplier $supplier = null): PurchaseOrder
    {
        $supplier ??= Supplier::create([
            'name' => 'Proveedor de prueba', 'email' => 'ventas@proveedor.test', 'active' => true,
        ]);
        $material = $this->material(['cost' => 150]);

        $orden = PurchaseOrder::create([
            'folio' => 'OC-TEST-' . (++self::$seq),
            'supplier_id' => $supplier->id,
            'branch_id' => $this->principal->id,
            'status' => 'borrador',
            'order_date' => now()->toDateString(),
            'total' => 1500,
            'created_by' => $this->admin->id,
        ]);
        $orden->items()->create(['material_id' => $material->id, 'quantity' => 10, 'unit_cost' => 150]);

        return $orden->load('items');
    }
}
