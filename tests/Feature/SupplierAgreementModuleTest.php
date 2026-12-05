<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\CompanyDocument;
use App\Models\Material;
use App\Models\Payer;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * PROVEEDORES · CONVENIOS · CONFIGURACIÓN (§3 de la spec de la clínica).
 *
 * Lo que estas pruebas amarran, y por qué cada una vale su renglón:
 *
 *  1. **Los datos bancarios son otra cosa que un teléfono.** Se capturan por su propia
 *     ruta, con su propio permiso, y NO salen del servidor para quien sólo puede mirar
 *     proveedores. Ocultarlos en el navegador no es ocultarlos: viajan en el JSON.
 *  2. **La bitácora no puede volverse una segunda copia de la CLABE.** Queda que la
 *     cuenta cambió y quién la cambió; el número, nunca.
 *  3. **Las compras realizadas se LEEN.** No hay un campo «total comprado» que alguien
 *     teclee: si lo hubiera, mentiría desde la primera orden que nadie actualice.
 *  4. **Un convenio tiene con quién y de qué tipo**, y su vigencia la decide el servidor
 *     — no `new Date()` del navegador, que en Chihuahua adelanta un día por la tarde.
 *  5. **La pantalla y el servidor concuerdan.** La lección cara de este árbol: el backend
 *     respondía perfecto con la pantalla rota. Aquí se lee el `.vue`.
 *
 * Contexto: hoy el árbol es un borrador con datos dummy. Por eso existe `bank_is_demo`:
 * un dato bancario de relleno tiene que poder distinguirse del real ANTES de que entren
 * los datos de verdad, no después de la primera transferencia.
 */
class SupplierAgreementModuleTest extends TestCase
{
    use RefreshDatabase;

    private static int $seq = 0;

    private User $admin;

    private Branch $principal;

    protected function setUp(): void
    {
        parent::setUp();

        // `Setting` memoiza la tabla por PROCESO: con RefreshDatabase la BD se revierte
        // pero el cache no, y la configuración quedaría pegada entre casos.
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setAccessible(true);
        $prop->setValue(null, null);

        $this->principal = Branch::create(['name' => 'Unidad Principal']);
        $this->admin = $this->user(UserRole::ADMIN, $this->principal->id);
    }

    private function user(UserRole $role, ?int $branchId = null): User
    {
        return User::forceCreate([
            'name' => 'Test ' . $role->name,
            'email' => 'prov' . (++self::$seq) . '@test.local',
            'password' => bcrypt('secret'),
            'role' => $role->value,
            'branch_id' => $branchId,
            'active' => true,
        ]);
    }

    private function proveedor(array $extra = []): Supplier
    {
        return Supplier::create(array_merge([
            'name' => 'Distribuidora Médica ' . (++self::$seq),
            'rfc' => 'DME010101AB1',
            'email' => 'ventas@dme.test',
            'active' => true,
        ], $extra));
    }

    private function material(array $extra = []): Material
    {
        return Material::create(array_merge([
            'name' => 'Insumo ' . (++self::$seq),
            'measure_unit' => 'Pieza',
            'presentation' => 'Caja c/10',
            'cost' => 100,
            'min_quantity' => 0,
            'active' => true,
            'is_high_risk' => false,
        ], $extra));
    }

    // ═════════ 1. Proveedor: generales, facturación y banco ═════════

    public function test_el_alta_guarda_generales_y_facturacion_y_el_banco_va_por_su_propia_ruta(): void
    {
        $this->actingAs($this->admin)->post('/proveedores', [
            'name' => 'Distribuidora Ejemplo',
            'legal_name' => 'Distribuidora Ejemplo, S.A. de C.V.',
            'contact_name' => 'Rakel Mraz',
            'phone' => '555 010 0000',
            'email' => 'contacto@distribuidora-ejemplo.test',
            'address' => 'Av. Ficticia 200',
            'active' => true,
            'rfc' => 'SDI050505XY0',
            'tax_regime' => '601 General de Ley Personas Morales',
            'billing_email' => 'facturas@distribuidora-ejemplo.test',
            'billing_address' => 'Av. Universidad 100',
            'billing_zip' => '00000',
            'payment_terms_days' => 30,
        ])->assertRedirect();

        $s = Supplier::where('name', 'Distribuidora Ejemplo')->firstOrFail();
        $this->assertSame('Distribuidora Ejemplo, S.A. de C.V.', $s->legal_name);
        $this->assertSame('facturas@distribuidora-ejemplo.test', $s->billing_email);
        $this->assertSame(30, $s->payment_terms_days);
        // El alta NO toca el banco: ni siquiera si alguien manda los campos.
        $this->assertFalse($s->tieneDatosBancarios());

        // Y el banco entra por su ruta, dejando fecha y autor.
        $this->actingAs($this->admin)->put("/proveedores/{$s->id}/bancarios", [
            'bank_name' => 'BBVA',
            'bank_account_holder' => 'Distribuidora Ejemplo SA de CV',
            'bank_account' => '0123456789',
            'bank_clabe' => '012320001234567890',
            'bank_reference' => 'EJEMPLO01',
            'bank_is_demo' => false,
        ])->assertRedirect();

        $s->refresh();
        $this->assertTrue($s->tieneDatosBancarios());
        $this->assertSame('012320001234567890', $s->bank_clabe);
        $this->assertSame($this->admin->id, $s->bank_updated_by);
        $this->assertNotNull($s->bank_updated_at);
        // La CLABE enmascarada sirve para confirmar por teléfono sin leerla completa.
        $this->assertSame('••••••••••••••7890', $s->clabeEnmascarada());
    }

    public function test_la_bitacora_del_cambio_bancario_no_guarda_el_numero_de_cuenta(): void
    {
        $s = $this->proveedor();

        $this->actingAs($this->admin)->put("/proveedores/{$s->id}/bancarios", [
            'bank_name' => 'Banorte',
            'bank_account_holder' => 'Proveedor SA',
            'bank_account' => '9988776655',
            'bank_clabe' => '072320009988776655',
            'bank_reference' => '',
            'bank_is_demo' => false,
        ])->assertRedirect();

        $log = AuditLog::where('action', 'SUPPLIER_BANK_UPDATE')->firstOrFail();
        // Queda el rastro…
        $this->assertSame($this->admin->id, $log->user_id);
        $this->assertStringContainsString('modificados', $log->description);
        $this->assertStringContainsString('Banorte', $log->description);
        // …y NO queda el número. La bitácora no tiene control de acceso propio:
        // copiar ahí la CLABE es multiplicar el dato sensible.
        $this->assertStringNotContainsString('072320009988776655', $log->description);
        $this->assertStringNotContainsString('9988776655', $log->description);
        $this->assertStringNotContainsString('9988776655', json_encode($log->new_values));
    }

    public function test_una_clabe_que_no_son_18_digitos_se_rechaza_y_no_se_guarda(): void
    {
        $s = $this->proveedor();

        $this->actingAs($this->admin)
            ->from('/proveedores')
            ->put("/proveedores/{$s->id}/bancarios", [
                'bank_name' => 'BBVA',
                'bank_clabe' => '0123',           // corta
                'bank_account' => '12-34-56',     // con guiones
                'bank_is_demo' => false,
            ])
            ->assertSessionHasErrors(['bank_clabe', 'bank_account']);

        $s->refresh();
        $this->assertNull($s->bank_clabe);
        $this->assertNull($s->bank_updated_at);
    }

    public function test_un_dato_bancario_de_demostracion_queda_marcado_y_la_pantalla_lo_recibe(): void
    {
        $s = $this->proveedor();

        $this->actingAs($this->admin)->put("/proveedores/{$s->id}/bancarios", [
            'bank_name' => 'Banco Demo',
            'bank_account_holder' => 'Cuenta de ejemplo',
            'bank_clabe' => '111122223333444455',
            'bank_is_demo' => true,
        ])->assertRedirect();

        $this->assertTrue($s->fresh()->bank_is_demo);

        $this->actingAs($this->admin)->get('/proveedores')
            ->assertInertia(fn (AssertableInertia $p) => $p
                ->component('Suppliers', false)
                ->where('suppliers.0.bank_is_demo', true)
                ->where('suppliers.0.tiene_bancarios', true));

        // Y la bitácora lo grita, para que nadie programe un pago contra eso.
        $log = AuditLog::where('action', 'SUPPLIER_BANK_UPDATE')->firstOrFail();
        $this->assertStringContainsString('DEMO', $log->description);
    }

    // ═════════ 2. Los bancarios no viajan a quien sólo mira ═════════

    public function test_quien_solo_visualiza_proveedores_no_recibe_los_datos_bancarios(): void
    {
        $s = $this->proveedor();
        $s->update([
            'bank_name' => 'BBVA', 'bank_clabe' => '012320001234567890',
            'bank_account' => '0123456789',
        ]);

        // Enfermera quirúrgica: el documento le da «visualizar proveedores».
        $enfermeria = $this->user(UserRole::ENFERMERIA, $this->principal->id);

        $this->actingAs($enfermeria)->get('/proveedores')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p
                ->component('Suppliers', false)
                ->where('puedeVerBancarios', false)
                // Se le dice SI HAY cuenta (eso no es el dato sensible)…
                ->where('suppliers.0.tiene_bancarios', true)
                // …y no viaja ni el número ni la versión enmascarada.
                ->missing('suppliers.0.bank_clabe')
                ->missing('suppliers.0.bank_account')
                ->missing('suppliers.0.bank_clabe_masked'));

        // Prueba de fuego: el JSON crudo tampoco lo lleva. Un `missing()` sobre una
        // llave mal escrita pasaría solo; esto no.
        $html = $this->actingAs($enfermeria)->get('/proveedores')->getContent();
        $this->assertStringNotContainsString('012320001234567890', $html);
        $this->assertStringNotContainsString('0123456789', $html);
    }

    public function test_enfermeria_ve_la_pantalla_pero_no_escribe_nada(): void
    {
        $s = $this->proveedor();
        $material = $this->material();
        $enfermeria = $this->user(UserRole::ENFERMERIA, $this->principal->id);

        $this->actingAs($enfermeria)->get('/proveedores')->assertOk();

        // Cada ruta de escritura se cierra por gate, no por menú oculto: escribir
        // la URL a mano es exactamente lo que hace quien quiere saltarse el menú.
        $this->actingAs($enfermeria)->post('/proveedores', [
            'name' => 'Proveedor colado', 'active' => true,
        ])->assertForbidden();
        $this->actingAs($enfermeria)->put("/proveedores/{$s->id}", [
            'name' => 'Renombrado', 'active' => true,
        ])->assertForbidden();
        $this->actingAs($enfermeria)->put("/proveedores/{$s->id}/bancarios", [
            'bank_name' => 'Banco', 'bank_is_demo' => false,
        ])->assertForbidden();
        $this->actingAs($enfermeria)->post("/proveedores/{$s->id}/productos", [
            'material_id' => $material->id,
        ])->assertForbidden();

        $this->assertSame(0, Supplier::where('name', 'Proveedor colado')->count());
        $this->assertSame(0, DB::table('supplier_materials')->count());
    }

    public function test_quien_no_alcanza_el_gate_no_entra_a_proveedores(): void
    {
        // Recepción no está en la matriz de proveedores del documento.
        $recepcion = $this->user(UserRole::RECEPCION, $this->principal->id);
        $this->actingAs($recepcion)->get('/proveedores')->assertForbidden();
    }

    public function test_el_capturista_agrega_pero_no_edita_ni_toca_la_cuenta(): void
    {
        // Perfil "solo-agregar" del sistema: `editar` es false para capturista.
        $capturista = $this->user(UserRole::CAPTURISTA, $this->principal->id);
        $s = $this->proveedor();

        $this->actingAs($capturista)->post('/proveedores', [
            'name' => 'Alta del capturista', 'active' => true,
        ])->assertRedirect();
        $this->assertSame(1, Supplier::where('name', 'Alta del capturista')->count());

        $this->actingAs($capturista)->put("/proveedores/{$s->id}", [
            'name' => 'No debería', 'active' => true,
        ])->assertForbidden();
        $this->actingAs($capturista)->put("/proveedores/{$s->id}/bancarios", [
            'bank_name' => 'Banco', 'bank_is_demo' => false,
        ])->assertForbidden();
    }

    // ═════════ 3. Qué vende cada proveedor ═════════

    public function test_el_catalogo_del_proveedor_se_captura_sin_duplicar_y_corrige_el_renglon(): void
    {
        $s = $this->proveedor();
        $gasas = $this->material(['name' => 'Gasa 10x10']);

        $this->actingAs($this->admin)->post("/proveedores/{$s->id}/productos", [
            'material_id' => $gasas->id,
            'supplier_sku' => 'GZ-1010',
            'last_price' => 45.50,
            'lead_time_days' => 3,
            'preferred' => false,
        ])->assertRedirect();

        // El MISMO producto otra vez no duplica: corrige (unicidad en la base).
        $this->actingAs($this->admin)->post("/proveedores/{$s->id}/productos", [
            'material_id' => $gasas->id,
            'supplier_sku' => 'GZ-1010-B',
            'last_price' => 48.00,
            'lead_time_days' => 5,
            'preferred' => true,
        ])->assertRedirect();

        $this->assertSame(1, DB::table('supplier_materials')->where('supplier_id', $s->id)->count());
        $fila = DB::table('supplier_materials')->where('supplier_id', $s->id)->first();
        $this->assertSame('GZ-1010-B', $fila->supplier_sku);
        $this->assertEquals(48.00, (float) $fila->last_price);
        $this->assertEquals(5, $fila->lead_time_days);

        // Y la pantalla lo recibe con su clave y su precio.
        $this->actingAs($this->admin)->get('/proveedores')
            ->assertInertia(fn (AssertableInertia $p) => $p
                ->component('Suppliers', false)
                ->where('suppliers.0.productos.0.supplier_sku', 'GZ-1010-B')
                ->where('suppliers.0.productos.0.preferred', true));
    }

    public function test_un_producto_tiene_un_solo_proveedor_preferente(): void
    {
        $a = $this->proveedor(['name' => 'Proveedor A']);
        $b = $this->proveedor(['name' => 'Proveedor B']);
        $material = $this->material(['name' => 'Jeringa 5 ml']);

        $this->actingAs($this->admin)->post("/proveedores/{$a->id}/productos", [
            'material_id' => $material->id, 'preferred' => true,
        ])->assertRedirect();
        $this->actingAs($this->admin)->post("/proveedores/{$b->id}/productos", [
            'material_id' => $material->id, 'preferred' => true,
        ])->assertRedirect();

        // Dos «primeros» no son un primero: la reposición elegiría por id.
        $preferentes = DB::table('supplier_materials')
            ->where('material_id', $material->id)->where('preferred', true)->pluck('supplier_id');
        $this->assertCount(1, $preferentes);
        $this->assertSame($b->id, (int) $preferentes->first());

        // Y el mismo insumo sí puede tener DOS proveedores (para eso es N:N).
        $this->assertSame(2, DB::table('supplier_materials')->where('material_id', $material->id)->count());
    }

    public function test_retirar_un_producto_lo_quita_del_catalogo_del_proveedor(): void
    {
        $s = $this->proveedor();
        $material = $this->material();
        $s->productos()->attach($material->id, ['active' => true]);

        $this->actingAs($this->admin)
            ->delete("/proveedores/{$s->id}/productos/{$material->id}")
            ->assertRedirect();

        $this->assertSame(0, DB::table('supplier_materials')->count());
        // El producto del catálogo general NO se borra: se retiró de ese proveedor.
        $this->assertNotNull(Material::find($material->id));
    }

    // ═════════ 4. Compras realizadas: salen del dato, no de un campo ═════════

    public function test_el_historial_de_compras_se_lee_de_las_ordenes_y_las_facturas(): void
    {
        $s = $this->proveedor();
        $material = $this->material(['name' => 'Sutura 3-0']);

        $orden = PurchaseOrder::create([
            'folio' => 'OC-0001', 'supplier_id' => $s->id, 'branch_id' => $this->principal->id,
            'status' => 'recibida', 'order_date' => now()->subDays(10), 'total' => 1200,
            'received_at' => now()->subDays(8),
        ]);
        PurchaseOrderItem::create([
            'purchase_order_id' => $orden->id, 'material_id' => $material->id,
            'quantity' => 12, 'unit_cost' => 100, 'received_quantity' => 12,
        ]);
        // Una cancelada NO cuenta como compra: se pidió y no llegó nada.
        PurchaseOrder::create([
            'folio' => 'OC-0002', 'supplier_id' => $s->id, 'branch_id' => $this->principal->id,
            'status' => 'cancelada', 'order_date' => now()->subDays(3), 'total' => 5000,
        ]);
        SupplierInvoice::create([
            'supplier_id' => $s->id, 'purchase_order_id' => $orden->id,
            'invoice_number' => 'A-100', 'invoice_date' => now()->subDays(7),
            'due_date' => now()->addDays(20), 'amount' => 1200, 'status' => 'pendiente',
        ]);

        $this->actingAs($this->admin)->get('/proveedores')
            ->assertInertia(fn (AssertableInertia $p) => $p
                ->component('Suppliers', false)
                ->where('suppliers.0.compras.ordenes', 1)
                ->where('suppliers.0.compras.monto', 1200)
                ->where('suppliers.0.compras.facturas', 1)
                ->where('suppliers.0.compras.pendiente', 1200));

        // El renglón de la orden llega con el producto real (la lista viene de la
        // más reciente a la más vieja, así que se busca por folio, no por posición).
        $this->actingAs($this->admin)->get('/proveedores')
            ->assertInertia(function (AssertableInertia $p) {
                $ordenes = collect($p->toArray()['props']['purchases'])->keyBy('folio');
                $this->assertSame('Sutura 3-0', $ordenes['OC-0001']['items'][0]['material']);
                $this->assertEquals(12, $ordenes['OC-0001']['items'][0]['received_quantity']);
                // La cancelada se LISTA (existió) aunque no cuente como compra.
                $this->assertArrayHasKey('OC-0002', $ordenes->all());
            });

        // Y ES un dato leído: mover la orden mueve el total, sin tocar al proveedor.
        $orden->update(['total' => 1500]);
        $this->actingAs($this->admin)->get('/proveedores')
            ->assertInertia(fn (AssertableInertia $p) => $p
                ->where('suppliers.0.compras.monto', 1500));

        // Nada de esto vive en la tabla de proveedores.
        $this->assertFalse(Schema::hasColumn('suppliers', 'total_comprado'));
    }

    public function test_la_factura_vencida_del_proveedor_se_marca_en_el_servidor(): void
    {
        $s = $this->proveedor();
        SupplierInvoice::create([
            'supplier_id' => $s->id, 'invoice_number' => 'B-200',
            'invoice_date' => now()->subDays(60), 'due_date' => now()->subDay(),
            'amount' => 800, 'status' => 'pendiente',
        ]);

        $this->actingAs($this->admin)->get('/proveedores')
            ->assertInertia(fn (AssertableInertia $p) => $p
                ->where('supplierInvoices.0.vencida', true)
                ->where('supplierInvoices.0.status', 'pendiente'));
    }

    // ═════════ 5. Convenios: con quién y de qué tipo ═════════

    public function test_el_convenio_guarda_contraparte_y_tipo_y_la_pantalla_los_recibe(): void
    {
        $this->actingAs($this->admin)->post('/catalogs/payers', [
            'name' => 'Hospital Ejemplo',
            'active' => true,
            'category' => 'convenio',
            'entity_type' => 'hospital',
            'agreement_type' => 'subrogacion',
            'contact_name' => 'Lic. Contratos',
            'phone' => '614 000 0000',
            'email' => 'convenios@hospital-ejemplo.test',
            'agreement_start' => '2026-01-01',
            'agreement_end' => '2027-12-31',
            'notes' => 'Tarifas anexo A',
        ])->assertRedirect();

        $p = Payer::where('name', 'Hospital Ejemplo')->firstOrFail();
        $this->assertSame('hospital', $p->entity_type);
        $this->assertSame('subrogacion', $p->agreement_type);
        $this->assertSame('Prestación de servicios (subrogación)', $p->agreementTypeLabel());
        // El eje viejo (tipo de PACIENTE) sigue intacto: son dos preguntas distintas.
        $this->assertSame('convenio', $p->category);

        $this->actingAs($this->admin)->get('/catalogs')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Catalogs', false)
                ->has('payerEntityTypes')
                ->has('payerAgreementTypes')
                ->where('payers.0.entity_type_label', 'Hospital')
                ->where('payers.0.agreement_type_label', 'Prestación de servicios (subrogación)')
                ->where('payers.0.vigente', true));
    }

    public function test_un_convenio_vencido_lo_dice_el_servidor_y_no_el_navegador(): void
    {
        $p = Payer::create([
            'name' => 'Laboratorio Vencido', 'active' => true, 'category' => 'convenio',
            'entity_type' => 'laboratorio', 'agreement_type' => 'tarifa',
            'agreement_end' => now()->subDay()->toDateString(),
        ]);
        $vigente = Payer::create([
            'name' => 'Empresa Vigente', 'active' => true, 'category' => 'convenio',
            'entity_type' => 'empresa', 'agreement_type' => 'credito',
            'agreement_end' => now()->addMonth()->toDateString(),
        ]);
        $sinFin = Payer::create([
            'name' => 'Zeta Indefinido', 'active' => true, 'category' => 'convenio',
            'entity_type' => 'empresa',
        ]);

        $this->assertFalse($p->estaVigente());
        $this->assertTrue($vigente->estaVigente());
        // Sin fecha de fin se asume vigente: muchos convenios son indefinidos.
        $this->assertTrue($sinFin->estaVigente());

        $this->actingAs($this->admin)->get('/catalogs')
            ->assertInertia(function (AssertableInertia $page) {
                $payers = collect($page->toArray()['props']['payers'])->keyBy('name');
                $this->assertFalse($payers['Laboratorio Vencido']['vigente']);
                $this->assertTrue($payers['Empresa Vigente']['vigente']);
                $this->assertTrue($payers['Zeta Indefinido']['vigente']);
            });
    }

    public function test_un_tipo_de_convenio_inventado_se_rechaza(): void
    {
        $this->actingAs($this->admin)
            ->from('/catalogs')
            ->post('/catalogs/payers', [
                'name' => 'Convenio raro', 'active' => true,
                'entity_type' => 'nave_espacial',
                'agreement_type' => 'trueque',
            ])
            ->assertSessionHasErrors(['entity_type', 'agreement_type']);

        $this->assertSame(0, Payer::where('name', 'Convenio raro')->count());
    }

    public function test_un_convenio_no_puede_terminar_antes_de_empezar(): void
    {
        $this->actingAs($this->admin)
            ->from('/catalogs')
            ->post('/catalogs/payers', [
                'name' => 'Convenio al revés', 'active' => true,
                'agreement_start' => '2027-01-01',
                'agreement_end' => '2026-01-01',
            ])
            ->assertSessionHasErrors('agreement_end');

        $this->assertSame(0, Payer::where('name', 'Convenio al revés')->count());
    }

    // ═════════ 6. Configuración: documentos con vigencia ═════════

    public function test_los_documentos_de_configuracion_suben_listan_y_avisan_su_vencimiento(): void
    {
        $disk = (string) config('filesystems.uploads_disk', 'local');
        Storage::fake($disk);

        $this->actingAs($this->admin)->post('/configuracion/documentos', [
            'type' => 'licencia',
            'name' => 'Licencia sanitaria',
            'file' => UploadedFile::fake()->create('licencia.pdf', 20, 'application/pdf'),
            'issued_on' => now()->subYear()->toDateString(),
            'expires_on' => now()->subDay()->toDateString(),
        ])->assertRedirect();

        $this->actingAs($this->admin)->post('/configuracion/documentos', [
            'type' => 'bancario',
            'name' => 'Carátula bancaria',
            'file' => UploadedFile::fake()->create('banco.pdf', 20, 'application/pdf'),
            'expires_on' => now()->addDays(30)->toDateString(),
        ])->assertRedirect();

        $this->assertSame(2, CompanyDocument::count());

        $this->actingAs($this->admin)->get('/configuracion')
            ->assertInertia(function (AssertableInertia $page) {
                $docs = collect($page->toArray()['props']['companyDocuments'])->keyBy('name');

                // El semáforo lo calcula el SERVIDOR: la pantalla comparaba contra
                // `new Date().toISOString()` (UTC) y en Chihuahua eso adelanta un día.
                $this->assertTrue($docs['Licencia sanitaria']['vencido']);
                $this->assertLessThan(0, $docs['Licencia sanitaria']['dias_para_vencer']);

                $this->assertFalse($docs['Carátula bancaria']['vencido']);
                $this->assertSame(30, $docs['Carátula bancaria']['dias_para_vencer']);
            });
    }

    public function test_los_cuatro_papeles_que_pide_la_spec_existen_como_tipo(): void
    {
        // «constancia de situación fiscal, cuenta bancaria, licencias, permisos».
        foreach (['csf', 'bancario', 'licencia', 'permiso'] as $tipo) {
            $this->assertArrayHasKey($tipo, CompanyDocument::TYPES, "Falta el tipo de documento {$tipo}.");
        }
    }

    // ═════════ 7. La pantalla concuerda con el servidor ═════════

    public function test_la_pantalla_de_proveedores_declara_los_props_y_define_lo_que_llama(): void
    {
        // La lección cara de este árbol: el backend responde perfecto mientras la
        // pantalla está rota (props no declarados, funciones inexistentes). Ninguna
        // prueba de servidor lo ve. Ésta lee el .vue.
        $vue = file_get_contents(resource_path('js/Pages/Suppliers.vue'));
        $this->assertNotFalse($vue, 'No se pudo leer Suppliers.vue');

        [, $script, $template] = $this->partesVue($vue);

        // 1. Cada prop que el controlador manda está DECLARADO, o Vue lo tira.
        foreach ([
            'suppliers', 'purchases', 'supplierInvoices', 'materials', 'puedeVerBancarios', 'caps',
        ] as $prop) {
            $this->assertMatchesRegularExpression(
                '/^\s{2}' . $prop . ':/m',
                $script,
                "Suppliers.vue usa `{$prop}` pero no lo declara: llega del backend y se tira.",
            );
        }

        // 2. Cada función que la plantilla invoca EXISTE en el script.
        foreach ([
            'dinero', 'seleccionar', 'abrirProveedor', 'guardarProveedor',
            'abrirBanco', 'guardarBanco', 'abrirProducto', 'guardarProducto', 'quitarProducto',
        ] as $fn) {
            $this->assertStringContainsString($fn, $template, "La plantilla dejó de usar `{$fn}`.");
            $this->assertMatchesRegularExpression(
                '/const\s+' . $fn . '\s*=/',
                $script,
                "Suppliers.vue llama a `{$fn}` en la plantilla y no lo define en el <script>.",
            );
        }

        // 3. Y cada computada que la plantilla pinta existe.
        foreach (['filtrados', 'seleccionado', 'comprasDelProveedor', 'facturasDelProveedor'] as $c) {
            $this->assertStringContainsString($c, $template);
            $this->assertMatchesRegularExpression('/const\s+' . $c . '\s*=\s*computed/', $script);
        }

        // 4. Las rutas que invoca existen de verdad.
        foreach ([
            'suppliers.index', 'suppliers.store', 'suppliers.update', 'suppliers.bank',
            'suppliers.products.store', 'suppliers.products.destroy',
        ] as $ruta) {
            $this->assertTrue(\Illuminate\Support\Facades\Route::has($ruta), "Falta la ruta {$ruta}.");
        }

        // 5. La pantalla NO compara fechas contra el reloj del navegador: lo vencido
        //    viene marcado del servidor (`vencida`), que sabe en qué huso vive la clínica.
        $this->assertStringNotContainsString('new Date()', $script,
            'Suppliers.vue volvió a decidir vigencias con el reloj del navegador.');
    }

    public function test_la_pantalla_de_proveedores_entra_al_menu_con_su_llave(): void
    {
        // Una pantalla sin entrada de menú es una pantalla que nadie encuentra.
        $this->assertTrue(\App\Support\ViewRegistry::exists('menu.proveedores'));

        $layout = file_get_contents(resource_path('js/Layouts/AppLayout.vue'));
        $this->assertStringContainsString("view: 'menu.proveedores'", $layout);
        $this->assertStringContainsString("path: '/proveedores'", $layout);
    }

    public function test_la_pantalla_de_catalogos_declara_los_catalogos_de_convenio(): void
    {
        $vue = file_get_contents(resource_path('js/Pages/Catalogs.vue'));
        [, $script, $template] = $this->partesVue($vue);

        foreach (['payerEntityTypes', 'payerAgreementTypes'] as $prop) {
            $this->assertStringContainsString($prop, $template, "La plantilla no usa `{$prop}`.");
            $this->assertMatchesRegularExpression(
                '/^\s{4}' . $prop . ':/m',
                $script,
                "Catalogs.vue usa `{$prop}` pero no lo declara como prop.",
            );
        }

        // Y el formulario declara los campos nuevos en `data`: Vue no hace reactivo
        // lo que aparece después, y un campo así se captura sin enviarse nunca.
        preg_match('/payerForm:\s*\{.*?\n      \},/s', $script, $m);
        $this->assertNotEmpty($m, 'Desapareció el formulario del convenio.');
        foreach (['entity_type:', 'agreement_type:', 'agreement_start:', 'agreement_end:'] as $campo) {
            $this->assertStringContainsString($campo, $m[0], "payerForm no declara `{$campo}`.");
        }
    }

    // ═════════ 8. Migraciones ═════════

    public function test_la_migracion_nueva_soporta_up_down_up(): void
    {
        $this->assertTrue(Schema::hasColumn('suppliers', 'bank_clabe'));
        $this->assertTrue(Schema::hasTable('supplier_materials'));
        $this->assertTrue(Schema::hasColumn('payers', 'agreement_type'));

        $m = require database_path('migrations/2026_08_29_000400_create_supplier_business_and_agreements.php');

        $m->down();

        $this->assertFalse(Schema::hasColumn('suppliers', 'bank_clabe'));
        $this->assertFalse(Schema::hasColumn('suppliers', 'bank_updated_by'));
        $this->assertFalse(Schema::hasTable('supplier_materials'));
        $this->assertFalse(Schema::hasColumn('payers', 'agreement_type'));
        // ADITIVA: lo que ya existía sigue en pie.
        $this->assertTrue(Schema::hasTable('suppliers'));
        $this->assertTrue(Schema::hasColumn('suppliers', 'name'));
        $this->assertTrue(Schema::hasColumn('suppliers', 'rfc'));
        $this->assertTrue(Schema::hasColumn('payers', 'category'));
        $this->assertTrue(Schema::hasColumn('payers', 'name'));

        $m->up();

        $this->assertTrue(Schema::hasColumn('suppliers', 'bank_clabe'));
        $this->assertTrue(Schema::hasColumn('suppliers', 'bank_updated_by'));
        $this->assertTrue(Schema::hasTable('supplier_materials'));
        $this->assertTrue(Schema::hasColumn('payers', 'entity_type'));

        // Y la estructura reconstruida SIRVE (no solo existe).
        $s = $this->proveedor();
        $material = $this->material();
        $s->productos()->attach($material->id, ['active' => true]);
        $this->assertSame(1, $s->fresh()->productos->count());

        // Reejecutar `up()` sobre lo ya migrado no truena: varias ventanas trabajan
        // sobre este árbol y una migración a medias deja la base rota.
        $m->up();
        $this->assertTrue(Schema::hasColumn('suppliers', 'bank_clabe'));
    }

    /**
     * Parte un SFC en [todo, script, template]. No se corta por posición: en este
     * árbol conviven `<script setup>` arriba (Suppliers.vue) y `<template>` arriba
     * (Catalogs.vue), y cortar «desde el primer <template>» dejaba el script VACÍO —
     * con lo que las aserciones pasaban sin mirar nada.
     *
     * @return array{0: string, 1: string, 2: string}
     */
    private function partesVue(string $vue): array
    {
        $ok = preg_match('/<script[^>]*>(.*)<\/script>/s', $vue, $m);
        $this->assertSame(1, $ok, 'El componente no tiene <script>.');

        $script = $m[1];
        $template = str_replace($script, '', $vue);
        $this->assertNotSame('', trim($script), 'El <script> del componente salió vacío.');

        return [$vue, $script, $template];
    }
}
