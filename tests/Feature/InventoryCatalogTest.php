<?php

namespace Tests\Feature;

use App\Enums\CofeprisFraction;
use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Material;
use App\Models\MaterialEntry;
use App\Models\MaterialLot;
use App\Models\MaterialStock;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\ProductCategory;
use App\Models\ProductSubcategory;
use App\Models\Setting;
use App\Models\Study;
use App\Models\StudyMaterialConsumption;
use App\Models\User;
use App\Services\DashboardWidgetService;
use App\Services\MaterialConsumptionService;
use App\Services\MaterialLotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Catálogo de productos: clasificación de dos niveles, medicamentos COFEPRIS,
 * lotes con caducidad y consumo que SÍ descuenta.
 *
 * El módulo de inventario de la clínica llegó a este paquete con CERO pruebas, y
 * eso se notaba: el consumo de un procedimiento se registraba en el expediente
 * sin tocar el inventario, los lotes solo crecían con las entradas (ninguna
 * salida los descontaba) y el KPI de bajo stock consultaba una tabla que no
 * existe con un `try/catch` que se tragaba el error. Nada de eso mostraba un
 * mensaje en pantalla: simplemente las cifras estaban mal, que es la forma más
 * cara de estar roto.
 *
 * Lo que se ancla aquí es exactamente eso: que las cifras cuadren.
 *
 * Nota de contexto: hoy este árbol es un borrador con datos dummy. Las reglas se
 * amarran ANTES de que entren los datos reales, no después.
 */
class InventoryCatalogTest extends TestCase
{
    use RefreshDatabase;

    private static int $seq = 0;

    private User $admin;

    private Branch $principal;

    private Branch $sucursal;

    private ProductCategory $medicamento;

    private ProductCategory $curacion;

    private ProductSubcategory $anestesia;

    protected function setUp(): void
    {
        parent::setUp();

        // Setting memoiza la tabla por PROCESO (propiedad static): con RefreshDatabase
        // la BD se revierte pero el cache no. Mismo saneamiento que ProcedureDocumentPrintTest.
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setAccessible(true);
        $prop->setValue(null, null);

        $this->principal = Branch::create(['name' => 'Unidad Principal']);
        $this->sucursal = Branch::create(['name' => 'Unidad Norte']);

        $this->admin = $this->user(UserRole::ADMIN, $this->principal->id);

        $this->medicamento = ProductCategory::create([
            'name' => 'Medicamento', 'slug' => 'medicamento',
            'is_medication' => true, 'sort' => 10, 'active' => true,
        ]);
        $this->curacion = ProductCategory::create([
            'name' => 'Material de curación', 'slug' => 'material-de-curacion',
            'is_medication' => false, 'sort' => 20, 'active' => true,
        ]);
        $this->anestesia = ProductSubcategory::create([
            'product_category_id' => $this->medicamento->id,
            'name' => 'Anestesia y sedación', 'slug' => 'anestesia-y-sedacion',
            'sort' => 10, 'active' => true,
        ]);
    }

    /** Usuario directo (sin factory): `users` no tiene `email_verified_at`. */
    private function user(UserRole $role, ?int $branchId = null): User
    {
        return User::forceCreate([
            'name' => 'Test ' . $role->name,
            'email' => 'inv' . (++self::$seq) . '@test.local',
            'password' => bcrypt('secret'),
            'role' => $role->value,
            'branch_id' => $branchId,
            'active' => true,
        ]);
    }

    private function materialPayload(array $extra = []): array
    {
        return array_merge([
            'name' => 'Gasa estéril 10x10',
            'provider' => 'Distribuidora Norte',
            'measure_unit' => 'Paquete',
            'presentation' => 'Paquete c/10',
            'cost' => 0,
            'min_quantity' => 0,
            'active' => true,
            'is_high_risk' => false,
        ], $extra);
    }

    /** Estudio con sus dependencias duras, en la unidad indicada. */
    private function estudio(?Branch $branch = null): Study
    {
        $branch ??= $this->principal;
        $payer = Payer::firstOrCreate(['name' => 'Particular'], ['active' => true]);
        $patient = Patient::forceCreate([
            'first_name' => 'Mariana', 'paternal_last_name' => 'Prueba', 'maternal_last_name' => 'Insumos',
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

    // ── 1. COFEPRIS: la fracción decide el libro de control ──────────────

    public function test_fracciones_i_a_iii_exigen_libro_de_control_y_las_demas_no(): void
    {
        // Es la regla que hace una revisión COFEPRIS y la razón de que la fracción
        // viva en el PRODUCTO: la receta se escribe una vez, el producto se surte mil.
        foreach ([1, 2, 3] as $fraccion) {
            $this->assertTrue(
                CofeprisFraction::from($fraccion)->requiresControlBook(),
                "La fracción {$fraccion} debe exigir libro de control",
            );
            $this->assertTrue(CofeprisFraction::from($fraccion)->isControlled());
        }
        foreach ([4, 5, 6] as $fraccion) {
            $this->assertFalse(
                CofeprisFraction::from($fraccion)->requiresControlBook(),
                "La fracción {$fraccion} NO exige libro de control",
            );
            $this->assertFalse(CofeprisFraction::from($fraccion)->isControlled());
        }

        // El catálogo que viaja a la interfaz dice lo mismo (si se separan, la
        // pantalla pinta una cosa y la ley dice otra).
        $catalogo = collect(CofeprisFraction::catalog())->keyBy('value');
        $this->assertCount(6, $catalogo);
        $this->assertTrue($catalogo[1]['control_book']);
        $this->assertTrue($catalogo[3]['control_book']);
        $this->assertFalse($catalogo[4]['control_book']);
        $this->assertFalse($catalogo[6]['control_book']);
        // Cada fracción explica su consecuencia en el mostrador (si no, el select
        // es una lista de romanos que nadie sabe elegir).
        $this->assertNotSame('', $catalogo[1]['requirement']);
        $this->assertStringContainsString('Libro de control', $catalogo[2]['requirement']);
    }

    public function test_medicamento_controlado_capturado_desde_la_pantalla_exige_libro_de_control(): void
    {
        $this->actingAs($this->admin)->post('/inventory/materials', $this->materialPayload([
            'name' => 'Fentanilo 0.5 mg',
            'product_category_id' => $this->medicamento->id,
            'product_subcategory_id' => $this->anestesia->id,
            'generic_name' => 'Fentanilo',
            'pharmaceutical_form' => 'Solución inyectable',
            'concentration' => '0.05 mg/ml',
            'administration_route' => 'Intravenosa',
            'cofepris_fraction' => CofeprisFraction::I->value,
            'is_high_risk' => true,
        ]))->assertSessionHasNoErrors()->assertRedirect();

        $material = Material::where('name', 'Fentanilo 0.5 mg')->firstOrFail();

        $this->assertTrue($material->isMedication(), 'La categoría lo declara medicamento');
        $this->assertSame(CofeprisFraction::I, $material->fraction());
        $this->assertTrue($material->requiresControlBook(), 'Fracción I exige libro de control');
        $this->assertTrue($material->is_high_risk);
        $this->assertSame('Fentanilo', $material->generic_name);
        $this->assertSame($this->anestesia->id, $material->product_subcategory_id);

        // Un material de curación de la misma alta NO arrastra la obligación.
        $this->actingAs($this->admin)->post('/inventory/materials', $this->materialPayload([
            'name' => 'Gasa simple', 'product_category_id' => $this->curacion->id,
        ]))->assertSessionHasNoErrors();

        $gasa = Material::where('name', 'Gasa simple')->firstOrFail();
        $this->assertFalse($gasa->isMedication());
        $this->assertFalse($gasa->requiresControlBook());
    }

    public function test_medicamento_sin_fraccion_no_bloquea_el_alta(): void
    {
        // No inventar datos: si el empaque no dice la fracción, queda nula.
        $this->actingAs($this->admin)->post('/inventory/materials', $this->materialPayload([
            'name' => 'Butilhioscina 20 mg',
            'product_category_id' => $this->medicamento->id,
            'product_subcategory_id' => $this->anestesia->id,
            'generic_name' => 'Butilhioscina',
            'cofepris_fraction' => null,
        ]))->assertSessionHasNoErrors();

        $material = Material::where('name', 'Butilhioscina 20 mg')->firstOrFail();
        $this->assertNull($material->cofepris_fraction);
        $this->assertNull($material->fraction());
        $this->assertFalse($material->requiresControlBook());
        $this->assertTrue($material->isMedication());

        // El alta inicializa existencia en cero para TODAS las unidades.
        $this->assertSame(2, MaterialStock::where('material_id', $material->id)->count());
    }

    public function test_una_fraccion_fuera_del_articulo_226_se_rechaza(): void
    {
        // Las fracciones son I–VI y punto. Un 7 en la columna deja un producto que
        // ninguna regla sabe clasificar y que `fraction()` devolvería como null
        // silenciosamente: mejor que el alta falle en la puerta.
        $this->actingAs($this->admin)->post('/inventory/materials', $this->materialPayload([
            'name' => 'Fracción inventada',
            'product_category_id' => $this->medicamento->id,
            'cofepris_fraction' => 7,
        ]))->assertSessionHasErrors('cofepris_fraction');

        $this->assertDatabaseMissing('materials', ['name' => 'Fracción inventada']);
    }

    public function test_subcategoria_de_otra_categoria_se_descarta_al_guardar(): void
    {
        // "Anestesia" cuelga de Medicamento; si el alta llega con categoría
        // "Material de curación", la subcategoría miente y el servidor la anula.
        $this->actingAs($this->admin)->post('/inventory/materials', $this->materialPayload([
            'product_category_id' => $this->curacion->id,
            'product_subcategory_id' => $this->anestesia->id,
        ]))->assertSessionHasNoErrors();

        $material = Material::where('name', 'Gasa estéril 10x10')->firstOrFail();
        $this->assertSame($this->curacion->id, $material->product_category_id);
        $this->assertNull($material->product_subcategory_id);

        // Y sin categoría de nivel 1, una subcategoría suelta tampoco pasa.
        $this->actingAs($this->admin)->post('/inventory/materials', $this->materialPayload([
            'name' => 'Sin categoría madre',
            'product_subcategory_id' => $this->anestesia->id,
        ]))->assertSessionHasNoErrors();

        $huerfano = Material::where('name', 'Sin categoría madre')->firstOrFail();
        $this->assertNull($huerfano->product_subcategory_id);
    }

    // ── 2. Edición del catálogo (sin esto no se puede clasificar lo viejo) ──

    public function test_admin_clasifica_y_corrige_un_material_existente_con_bitacora(): void
    {
        $material = Material::create($this->materialPayload(['name' => 'Propofol 200 mg']));

        $this->actingAs($this->admin)->put("/inventory/materials/{$material->id}", $this->materialPayload([
            'name' => 'Propofol 200 mg',
            'product_category_id' => $this->medicamento->id,
            'product_subcategory_id' => $this->anestesia->id,
            'cofepris_fraction' => CofeprisFraction::III->value,
            'barcode' => '7501234567890',
            'cost' => 148.50,
            'min_quantity' => 20,
        ]))->assertSessionHasNoErrors()->assertRedirect();

        $material->refresh();
        $this->assertSame($this->medicamento->id, $material->product_category_id);
        $this->assertSame($this->anestesia->id, $material->product_subcategory_id);
        $this->assertTrue($material->requiresControlBook());
        $this->assertSame('7501234567890', $material->barcode);
        $this->assertSame('148.50', (string) $material->cost);
        $this->assertSame('20.00', (string) $material->min_quantity);
        $this->assertDatabaseHas('audit_log', [
            'action' => 'INVENTORY_MATERIAL_UPDATE', 'user_id' => $this->admin->id,
        ]);
    }

    public function test_medico_no_puede_editar_el_catalogo_de_materiales(): void
    {
        // El médico ni siquiera pasa el gate `gestionar-inventario`: el catálogo de
        // insumos no es suyo. 403 en la puerta y el costo intacto.
        $medico = $this->user(UserRole::MEDICO, $this->principal->id);
        $material = Material::create($this->materialPayload());

        $this->actingAs($medico)
            ->put("/inventory/materials/{$material->id}", $this->materialPayload(['cost' => 999]))
            ->assertStatus(403);

        $this->actingAs($medico)
            ->post('/inventory/materials', $this->materialPayload(['name' => 'Alta clandestina']))
            ->assertStatus(403);

        $this->assertSame('0.00', (string) $material->fresh()->cost);
        $this->assertDatabaseMissing('materials', ['name' => 'Alta clandestina']);
    }

    public function test_el_capturista_agrega_pero_no_edita_el_catalogo(): void
    {
        // El capturista es perfil de "solo agregar": ve Inventarios y da de alta,
        // pero la capacidad `editar` no la tiene (gate `editar` lo excluye). Si esto
        // se relaja, un perfil de captura puede reescribir costos del catálogo.
        $capturista = $this->user(UserRole::CAPTURISTA, $this->principal->id);
        $material = Material::create($this->materialPayload(['name' => 'Venda elástica']));

        $this->actingAs($capturista)
            ->post('/inventory/materials', $this->materialPayload(['name' => 'Alta de capturista']))
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('materials', ['name' => 'Alta de capturista']);

        $this->actingAs($capturista)
            ->put("/inventory/materials/{$material->id}", $this->materialPayload([
                'name' => 'Venda elástica', 'cost' => 500,
            ]))->assertStatus(403);

        $this->assertSame('0.00', (string) $material->fresh()->cost);
    }

    // ── 3. Buscador con lector de códigos de barras ──────────────────────

    public function test_el_codigo_de_barras_se_guarda_y_viaja_a_la_pantalla(): void
    {
        // El buscador compara contra `barcode` en el cliente; lo que el servidor
        // tiene que garantizar es que el código se guarde y llegue a la pantalla.
        // Sin columna que comparar, la pistola es un teclado que no encuentra nada.
        $this->actingAs($this->admin)->post('/inventory/materials', $this->materialPayload([
            'name' => 'Sutura nylon 4-0', 'barcode' => '7501098765432',
        ]))->assertSessionHasNoErrors();

        $this->assertDatabaseHas('materials', [
            'name' => 'Sutura nylon 4-0', 'barcode' => '7501098765432',
        ]);

        $this->actingAs($this->admin)->get('/inventory')
            ->assertOk()
            ->assertInertia(function (AssertableInertia $page) {
                $codigos = collect($page->toArray()['props']['materials'])->pluck('barcode');
                $this->assertContains('7501098765432', $codigos->all());
            });
    }

    // ── 4. Lotes: FEFO y alerta de caducidad ─────────────────────────────

    public function test_lote_proximo_a_caducar_alerta_y_el_lejano_no(): void
    {
        $material = Material::create($this->materialPayload(['name' => 'Midazolam 5 mg', 'cost' => 40]));

        $porCaducar = MaterialLot::create([
            'material_id' => $material->id, 'branch_id' => $this->principal->id,
            'lot_number' => 'A1', 'expiry_date' => now()->addDays(12), 'quantity' => 6,
        ]);
        MaterialLot::create([
            'material_id' => $material->id, 'branch_id' => $this->principal->id,
            'lot_number' => 'B2', 'expiry_date' => now()->addDays(200), 'quantity' => 10,
        ]);
        // AGOTADO: caduca mañana pero no queda nada. No hay pérdida posible y
        // contarlo convierte el aviso en ruido que se aprende a ignorar.
        MaterialLot::create([
            'material_id' => $material->id, 'branch_id' => $this->principal->id,
            'lot_number' => 'C3', 'expiry_date' => now()->addDay(), 'quantity' => 0,
        ]);
        // Sin caducidad capturada: no se puede avisar de lo que no consta.
        MaterialLot::create([
            'material_id' => $material->id, 'branch_id' => $this->principal->id,
            'lot_number' => 'S/F', 'expiry_date' => null, 'quantity' => 30,
        ]);

        $alertas = app(MaterialLotService::class)->expiringSoon(30);

        $this->assertCount(1, $alertas);
        $this->assertSame($porCaducar->id, $alertas->first()->id);

        // Un lote YA vencido también alerta: es el caso que más urge.
        MaterialLot::create([
            'material_id' => $material->id, 'branch_id' => $this->principal->id,
            'lot_number' => 'D4', 'expiry_date' => now()->subDays(3), 'quantity' => 2,
        ]);
        $alertas = app(MaterialLotService::class)->expiringSoon(30);
        $this->assertCount(2, $alertas);
        // El vencido va PRIMERO (orden por caducidad ascendente).
        $this->assertSame('D4', $alertas->first()->lot_number);

        // El filtro por unidad no arrastra lotes de otra sucursal.
        MaterialLot::create([
            'material_id' => $material->id, 'branch_id' => $this->sucursal->id,
            'lot_number' => 'N1', 'expiry_date' => now()->addDays(5), 'quantity' => 4,
        ]);
        $this->assertCount(1, app(MaterialLotService::class)->expiringSoon(30, $this->sucursal->id));
    }

    public function test_consumo_fefo_descuenta_primero_el_lote_que_caduca_antes(): void
    {
        $material = Material::create($this->materialPayload(['name' => 'Lidocaína 2%']));
        $viejo = MaterialLot::create([
            'material_id' => $material->id, 'branch_id' => $this->principal->id,
            'lot_number' => 'A1', 'expiry_date' => now()->addDays(15), 'quantity' => 4,
        ]);
        $nuevo = MaterialLot::create([
            'material_id' => $material->id, 'branch_id' => $this->principal->id,
            'lot_number' => 'B2', 'expiry_date' => now()->addDays(200), 'quantity' => 10,
        ]);
        $sinFecha = MaterialLot::create([
            'material_id' => $material->id, 'branch_id' => $this->principal->id,
            'lot_number' => 'S/F', 'expiry_date' => null, 'quantity' => 8,
        ]);
        // Lote de OTRA unidad: el consumo de la principal no lo puede tocar.
        $otraUnidad = MaterialLot::create([
            'material_id' => $material->id, 'branch_id' => $this->sucursal->id,
            'lot_number' => 'Z9', 'expiry_date' => now()->addDay(), 'quantity' => 50,
        ]);

        app(MaterialLotService::class)->consumeFefo($material->id, $this->principal->id, 6);

        $this->assertSame('0.00', (string) $viejo->fresh()->quantity, 'El que caduca antes se agota primero');
        $this->assertSame('8.00', (string) $nuevo->fresh()->quantity, 'Tomó los 2 restantes del siguiente');
        $this->assertSame('8.00', (string) $sinFecha->fresh()->quantity, 'Sin caducidad, al final');
        $this->assertSame('50.00', (string) $otraUnidad->fresh()->quantity, 'Otra unidad no se toca');
    }

    public function test_el_consumo_que_excede_lo_loteado_no_inventa_lotes_ni_deja_negativos(): void
    {
        $material = Material::create($this->materialPayload(['name' => 'Solución fisiológica']));
        $lote = MaterialLot::create([
            'material_id' => $material->id, 'branch_id' => $this->principal->id,
            'lot_number' => 'U-1', 'expiry_date' => now()->addDays(20), 'quantity' => 3,
        ]);

        app(MaterialLotService::class)->consumeFefo($material->id, $this->principal->id, 10);

        $this->assertSame('0.00', (string) $lote->fresh()->quantity);
        $this->assertSame(1, MaterialLot::where('material_id', $material->id)->count(), 'No se inventa un lote para la diferencia');
        $this->assertSame(0, MaterialLot::where('quantity', '<', 0)->count(), 'Un lote nunca queda negativo');
    }

    public function test_la_entrada_de_lote_es_idempotente_y_no_pisa_la_caducidad(): void
    {
        // Recibir dos veces el MISMO lote suma, no duplica el renglón. Y una
        // caducidad que llega después COMPLETA el dato; nunca lo sobrescribe.
        $material = Material::create($this->materialPayload(['name' => 'Ketorolaco 30 mg']));
        $servicio = app(MaterialLotService::class);

        $servicio->registerLot($material->id, $this->principal->id, null, 'K-9', null, 10);
        $servicio->registerLot($material->id, $this->principal->id, null, 'K-9', '2027-01-31', 5);
        $servicio->registerLot($material->id, $this->principal->id, null, 'K-9', '2030-12-31', 5);

        $lotes = MaterialLot::where('material_id', $material->id)->get();
        $this->assertCount(1, $lotes, 'El mismo lote suma, no duplica');
        $this->assertSame('20.00', (string) $lotes->first()->quantity);
        $this->assertSame('2027-01-31', $lotes->first()->expiry_date->toDateString(), 'La caducidad no se pisa');

        // Sin número de lote NI caducidad no hay nada que rastrear: no se crea fila.
        $this->assertNull($servicio->registerLot($material->id, $this->principal->id, null, null, null, 8));
        $this->assertCount(1, MaterialLot::where('material_id', $material->id)->get());
    }

    public function test_traspaso_conserva_lote_y_caducidad_en_la_unidad_destino(): void
    {
        $material = Material::create($this->materialPayload(['name' => 'Ceftriaxona 1 g']));
        MaterialStock::create(['material_id' => $material->id, 'branch_id' => $this->principal->id, 'quantity' => 10]);
        MaterialLot::create([
            'material_id' => $material->id, 'branch_id' => $this->principal->id,
            'lot_number' => 'F-77', 'expiry_date' => now()->addDays(30), 'quantity' => 10,
        ]);

        $this->actingAs($this->admin)->post('/inventory/transfer', [
            'material_id' => $material->id,
            'from_branch_id' => $this->principal->id,
            'to_branch_id' => $this->sucursal->id,
            'quantity' => 4,
        ])->assertSessionHasNoErrors();

        $destino = MaterialLot::where('material_id', $material->id)
            ->where('branch_id', $this->sucursal->id)->firstOrFail();

        $this->assertSame('F-77', $destino->lot_number, 'El lote viaja con las piezas');
        $this->assertSame(now()->addDays(30)->toDateString(), $destino->expiry_date->toDateString());
        $this->assertSame('4.00', (string) $destino->quantity);
        $this->assertSame('6.00', (string) MaterialLot::where('material_id', $material->id)
            ->where('branch_id', $this->principal->id)->value('quantity'));

        // Y el total por unidad (material_stock) cuadra con el lote.
        $this->assertSame('6.00', (string) MaterialStock::where('material_id', $material->id)
            ->where('branch_id', $this->principal->id)->value('quantity'));
        $this->assertSame('4.00', (string) MaterialStock::where('material_id', $material->id)
            ->where('branch_id', $this->sucursal->id)->value('quantity'));
    }

    public function test_widget_por_caducar_cuenta_solo_lo_que_tiene_existencia(): void
    {
        $conExistencia = Material::create($this->materialPayload([
            'name' => 'Propofol 200 mg', 'product_category_id' => $this->medicamento->id,
            'expiry_date' => now()->addDays(10)->toDateString(),
        ]));
        MaterialStock::create(['material_id' => $conExistencia->id, 'branch_id' => $this->principal->id, 'quantity' => 5]);

        // Caduca pronto pero SIN existencia: no cuenta (no hay nada que perder).
        Material::create($this->materialPayload([
            'name' => 'Ketorolaco 30 mg', 'product_category_id' => $this->medicamento->id,
            'expiry_date' => now()->addDays(5)->toDateString(),
        ]));

        // Caduca lejos: fuera del umbral ámbar (30 días por defecto).
        $lejano = Material::create($this->materialPayload([
            'name' => 'Metamizol 1 g', 'product_category_id' => $this->medicamento->id,
            'expiry_date' => now()->addDays(120)->toDateString(),
        ]));
        MaterialStock::create(['material_id' => $lejano->id, 'branch_id' => $this->principal->id, 'quantity' => 3]);

        $out = (new DashboardWidgetService)->compute(['medicamentos_por_caducar']);
        $this->assertArrayNotHasKey('error', $out['medicamentos_por_caducar'], 'El widget no puede estar reventando en silencio');
        $this->assertSame(1, $out['medicamentos_por_caducar']['value']);

        // Ya vencido y con piezas: es el caso que más urge, también cuenta.
        $vencido = Material::create($this->materialPayload([
            'name' => 'Heparina vencida', 'product_category_id' => $this->medicamento->id,
            'expiry_date' => now()->subDays(4)->toDateString(),
        ]));
        MaterialStock::create(['material_id' => $vencido->id, 'branch_id' => $this->principal->id, 'quantity' => 2]);

        $out = (new DashboardWidgetService)->compute(['medicamentos_por_caducar']);
        $this->assertSame(2, $out['medicamentos_por_caducar']['value']);
    }

    public function test_widget_de_bajo_stock_consulta_la_tabla_que_si_existe(): void
    {
        // El KPI apuntaba a `material_stocks` (plural), tabla inexistente: el guard
        // `try/catch` se tragaba el error y el indicador devolvía SIEMPRE cero. Un
        // tablero apagado que parece sano es peor que uno roto, porque nadie lo revisa.
        $bajo = Material::create($this->materialPayload(['name' => 'Guantes 7.5', 'min_quantity' => 50]));
        MaterialStock::create(['material_id' => $bajo->id, 'branch_id' => $this->principal->id, 'quantity' => 10]);

        $suficiente = Material::create($this->materialPayload(['name' => 'Cubrebocas', 'min_quantity' => 10]));
        MaterialStock::create(['material_id' => $suficiente->id, 'branch_id' => $this->principal->id, 'quantity' => 80]);

        $out = (new DashboardWidgetService)->compute(['materiales_bajo_stock']);
        $this->assertSame(1, $out['materiales_bajo_stock']['value']);

        // Suma TODAS las unidades: repartido entre dos sucursales sigue alcanzando
        // el mínimo y deja de ser una alarma.
        MaterialStock::create(['material_id' => $bajo->id, 'branch_id' => $this->sucursal->id, 'quantity' => 45]);
        $out = (new DashboardWidgetService)->compute(['materiales_bajo_stock']);
        $this->assertSame(0, $out['materiales_bajo_stock']['value']);
    }

    // ── 5. El consumo de un procedimiento SÍ descuenta ───────────────────

    public function test_el_consumo_de_un_procedimiento_descuenta_stock_lote_y_deja_movimiento(): void
    {
        $study = $this->estudio();
        $material = Material::create($this->materialPayload(['name' => 'Gasas 10x10', 'cost' => 12.5]));
        MaterialStock::create(['material_id' => $material->id, 'branch_id' => $this->principal->id, 'quantity' => 40]);
        $lote = MaterialLot::create([
            'material_id' => $material->id, 'branch_id' => $this->principal->id,
            'lot_number' => 'G-1', 'expiry_date' => now()->addDays(60), 'quantity' => 40,
        ]);

        $this->actingAs($this->admin)->put("/studies/{$study->id}/materials", [
            'items' => [['material_id' => $material->id, 'quantity' => 20]],
        ])->assertSessionHasNoErrors();

        // Las cuatro cifras que tienen que cuadrar o el inventario miente.
        $this->assertSame('20.00', (string) MaterialStock::where('material_id', $material->id)
            ->where('branch_id', $this->principal->id)->value('quantity'), 'Baja el stock de la unidad');
        $this->assertSame('20.00', (string) $lote->fresh()->quantity, 'Baja el lote (FEFO)');
        $this->assertDatabaseHas('material_entries', [
            'material_id' => $material->id,
            'branch_id' => $this->principal->id,
            'notes' => "Consumo en procedimiento #{$study->id}",
        ]);
        $this->assertSame(-20.0, (float) MaterialEntry::where('material_id', $material->id)->value('quantity'));
        $this->assertSame(20.0, (float) StudyMaterialConsumption::where('study_id', $study->id)
            ->where('material_id', $material->id)->value('quantity'));
    }

    public function test_el_consumo_sale_de_la_unidad_del_estudio_no_de_otra(): void
    {
        $study = $this->estudio($this->sucursal);
        $material = Material::create($this->materialPayload(['name' => 'Sutura 3-0']));
        MaterialStock::create(['material_id' => $material->id, 'branch_id' => $this->principal->id, 'quantity' => 30]);
        MaterialStock::create(['material_id' => $material->id, 'branch_id' => $this->sucursal->id, 'quantity' => 30]);

        $this->actingAs($this->admin)->put("/studies/{$study->id}/materials", [
            'items' => [['material_id' => $material->id, 'quantity' => 5]],
        ])->assertSessionHasNoErrors();

        $this->assertSame('30.00', (string) MaterialStock::where('material_id', $material->id)
            ->where('branch_id', $this->principal->id)->value('quantity'));
        $this->assertSame('25.00', (string) MaterialStock::where('material_id', $material->id)
            ->where('branch_id', $this->sucursal->id)->value('quantity'));
        // El movimiento en bitácora también queda en la unidad del estudio.
        $this->assertSame($this->sucursal->id, (int) MaterialEntry::where('material_id', $material->id)->value('branch_id'));
    }

    public function test_corregir_a_la_baja_devuelve_piezas_y_guardar_igual_no_descuenta_dos_veces(): void
    {
        $study = $this->estudio();
        $material = Material::create($this->materialPayload(['name' => 'Guantes de cirujano']));
        MaterialStock::create(['material_id' => $material->id, 'branch_id' => $this->principal->id, 'quantity' => 20]);
        $lote = MaterialLot::create([
            'material_id' => $material->id, 'branch_id' => $this->principal->id,
            'lot_number' => 'GC-1', 'expiry_date' => now()->addDays(90), 'quantity' => 20,
        ]);
        $servicio = app(MaterialConsumptionService::class);

        $servicio->sync($study, [['material_id' => $material->id, 'quantity' => 8]], $this->admin->id);
        $this->assertSame('12.00', (string) MaterialStock::where('material_id', $material->id)->value('quantity'));
        $this->assertSame('12.00', (string) $lote->fresh()->quantity);

        // Guardar lo MISMO no vuelve a descontar: el guardado trabaja por delta.
        $servicio->sync($study, [['material_id' => $material->id, 'quantity' => 8]], $this->admin->id);
        $this->assertSame('12.00', (string) MaterialStock::where('material_id', $material->id)->value('quantity'));
        $this->assertSame('12.00', (string) $lote->fresh()->quantity);
        $this->assertSame(1, MaterialEntry::where('material_id', $material->id)->count(), 'Sin delta no hay movimiento');

        // Corregir 8 → 5 devuelve 3 piezas al almacén Y al lote.
        $servicio->sync($study, [['material_id' => $material->id, 'quantity' => 5]], $this->admin->id);
        $this->assertSame('15.00', (string) MaterialStock::where('material_id', $material->id)->value('quantity'));
        $this->assertSame('15.00', (string) $lote->fresh()->quantity);

        // Quitar la línea devuelve las 5 restantes y borra el consumo.
        $servicio->sync($study, [], $this->admin->id);
        $this->assertSame('20.00', (string) MaterialStock::where('material_id', $material->id)->value('quantity'));
        $this->assertSame('20.00', (string) $lote->fresh()->quantity);
        $this->assertSame(0, StudyMaterialConsumption::where('study_id', $study->id)->count());
    }

    public function test_la_reparacion_de_consumos_sin_movimiento_es_idempotente(): void
    {
        // El caso del seeder viejo: la línea de consumo existe, el inventario no
        // se movió y la bitácora está vacía. Y «Guardar» no lo arreglaba, porque
        // con lo mismo registrado que enviado el delta daba cero.
        $study = $this->estudio();
        $material = Material::create($this->materialPayload(['name' => 'Gasas huérfanas']));
        MaterialStock::create(['material_id' => $material->id, 'branch_id' => $this->principal->id, 'quantity' => 40]);
        StudyMaterialConsumption::create([
            'study_id' => $study->id, 'material_id' => $material->id,
            'quantity' => 20, 'recorded_by' => $this->admin->id,
        ]);

        $servicio = app(MaterialConsumptionService::class);

        $this->assertSame(1, $servicio->backfillMissingMovements($study));
        $this->assertSame('20.00', (string) MaterialStock::where('material_id', $material->id)->value('quantity'));

        // Segunda corrida: no hay nada pendiente, no descuenta de nuevo.
        $this->assertSame(0, $servicio->backfillMissingMovements($study));
        $this->assertSame('20.00', (string) MaterialStock::where('material_id', $material->id)->value('quantity'));
        $this->assertSame(1, MaterialEntry::where('material_id', $material->id)->count());

        // Sin consumos registrados no hay nada que reparar (y no truena).
        $this->assertSame(0, $servicio->backfillMissingMovements($this->estudio()));
    }

    public function test_consumir_producto_caducado_avisa_y_queda_en_bitacora_sin_bloquear(): void
    {
        $study = $this->estudio();
        $material = Material::create($this->materialPayload([
            'name' => 'Heparina vencida',
            'product_category_id' => $this->medicamento->id,
            'expiry_date' => now()->subDays(20)->toDateString(),
        ]));
        MaterialStock::create(['material_id' => $material->id, 'branch_id' => $this->principal->id, 'quantity' => 10]);

        $this->actingAs($this->admin)->put("/studies/{$study->id}/materials", [
            'items' => [['material_id' => $material->id, 'quantity' => 2]],
        ])->assertSessionHasNoErrors();

        // NO bloquea: el consumo se registró y el stock bajó.
        $this->assertSame('8.00', (string) MaterialStock::where('material_id', $material->id)->value('quantity'));
        // Pero queda constancia.
        $this->assertDatabaseHas('audit_log', [
            'action' => 'STUDY_MATERIALS_EXPIRED_USE', 'study_id' => $study->id,
        ]);
    }

    // ── 6. Catálogo de categorías: CRUD, integridad y sembrado ───────────

    public function test_crud_de_categorias_y_subcategorias_actualiza_sin_duplicar(): void
    {
        $this->actingAs($this->admin)->post('/catalogs/product-categories', [
            'id' => $this->curacion->id,
            'name' => 'Material de curación y sondas',
            'is_medication' => false,
            'active' => true,
        ])->assertSessionHasNoErrors();

        $this->assertSame('Material de curación y sondas', $this->curacion->fresh()->name);
        $this->assertSame(2, ProductCategory::count(), 'Editó, no creó otra');

        $this->actingAs($this->admin)->post('/catalogs/product-subcategories', [
            'product_category_id' => $this->curacion->id,
            'name' => 'Sondas y drenajes',
            'active' => true,
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('product_subcategories', [
            'product_category_id' => $this->curacion->id, 'slug' => 'sondas-y-drenajes',
        ]);

        // El catálogo no se borra: se DESACTIVA (el consumo histórico lo referencia).
        $this->actingAs($this->admin)->post('/catalogs/product-categories', [
            'id' => $this->curacion->id,
            'name' => 'Material de curación y sondas',
            'is_medication' => false,
            'active' => false,
        ])->assertSessionHasNoErrors();

        $this->assertFalse($this->curacion->fresh()->active);
        $this->assertSame(2, ProductCategory::count());
        $this->assertSame(1, ProductCategory::active()->count());
    }

    public function test_quien_no_gestiona_catalogos_no_toca_el_arbol_de_categorias(): void
    {
        $recepcion = $this->user(UserRole::RECEPCION, $this->principal->id);

        $this->actingAs($recepcion)->post('/catalogs/product-categories', [
            'name' => 'Categoría intrusa', 'is_medication' => false, 'active' => true,
        ])->assertStatus(403);

        $this->actingAs($recepcion)->post('/catalogs/product-subcategories', [
            'product_category_id' => $this->medicamento->id,
            'name' => 'Subcategoría intrusa', 'active' => true,
        ])->assertStatus(403);

        $this->assertDatabaseMissing('product_categories', ['name' => 'Categoría intrusa']);
        $this->assertDatabaseMissing('product_subcategories', ['name' => 'Subcategoría intrusa']);
    }

    public function test_la_pantalla_de_catalogos_sirve_el_arbol_de_categorias(): void
    {
        // La pestaña vive dentro de Catálogos: si el controlador deja de mandar
        // `productCategories`, la pestaña queda vacía sin que nada truene.
        $this->actingAs($this->admin)->get('/catalogs')
            ->assertOk()
            ->assertInertia(function (AssertableInertia $page) {
                $cats = $page->toArray()['props']['productCategories'];
                $this->assertCount(2, $cats);
                $this->assertSame('Medicamento', $cats[0]['name']);
                $this->assertTrue($cats[0]['is_medication']);
                $this->assertCount(1, $cats[0]['subcategories']);
            });
    }

    public function test_la_pantalla_de_inventarios_sirve_la_clasificacion_y_las_fracciones(): void
    {
        // Una categoría dada de baja NO se ofrece en el alta (pero sigue viéndose
        // en los productos que ya la usan).
        ProductCategory::create([
            'name' => 'Descontinuada', 'slug' => 'descontinuada',
            'is_medication' => false, 'sort' => 99, 'active' => false,
        ]);

        $this->actingAs($this->admin)->get('/inventory')
            ->assertOk()
            ->assertInertia(function (AssertableInertia $page) {
                $props = $page->toArray()['props'];
                // Solo lo ACTIVO llega al formulario de alta.
                $this->assertCount(2, $props['productCategories']);
                // Las 6 fracciones del art. 226, cada una con su consecuencia.
                $this->assertCount(6, $props['cofeprisFractions']);
                $this->assertTrue($props['cofeprisFractions'][0]['control_book']);
                $this->assertFalse($props['cofeprisFractions'][5]['control_book']);
                $this->assertSame(30, $props['caducidadUmbrales']['ambar']);
                $this->assertSame(90, $props['caducidadUmbrales']['amarillo']);
                $this->assertArrayHasKey('expiringMaterials', $props);
            });
    }

    public function test_la_pantalla_lista_lo_por_caducar_con_su_valor_en_riesgo(): void
    {
        // Lo que se tira si nadie lo usa a tiempo. Sin existencia no hay pérdida
        // posible, así que ese renglón no debe aparecer.
        $conPiezas = Material::create($this->materialPayload([
            'name' => 'Rocuronio 50 mg', 'cost' => 250,
            'product_category_id' => $this->medicamento->id,
            'expiry_date' => now()->addDays(20)->toDateString(),
        ]));
        MaterialStock::create(['material_id' => $conPiezas->id, 'branch_id' => $this->principal->id, 'quantity' => 4]);

        Material::create($this->materialPayload([
            'name' => 'Sin piezas', 'cost' => 900,
            'expiry_date' => now()->addDays(3)->toDateString(),
        ]));

        $this->actingAs($this->admin)->get('/inventory')
            ->assertOk()
            ->assertInertia(function (AssertableInertia $page) use ($conPiezas) {
                $lista = collect($page->toArray()['props']['expiringMaterials']);
                $this->assertCount(1, $lista);
                $renglon = $lista->first();
                $this->assertSame($conPiezas->id, $renglon['id']);
                $this->assertSame(1000.0, (float) $renglon['value_at_risk'], '4 piezas × $250');
                $this->assertFalse($renglon['expired']);
            });
    }

    public function test_una_categoria_referenciada_no_se_puede_borrar(): void
    {
        // FK restrict: el consumo histórico apunta al producto y el producto a su
        // categoría. Borrarla dejaría el histórico sin poder explicarse.
        Material::create($this->materialPayload(['product_category_id' => $this->curacion->id]));

        $this->expectException(\Illuminate\Database\QueryException::class);
        $this->curacion->delete();
    }

    public function test_el_sembrado_canonico_es_idempotente_y_no_trae_productos(): void
    {
        $this->seed(\Database\Seeders\ProductCategorySeeder::class);

        $categorias = ProductCategory::count();
        $subcategorias = ProductSubcategory::count();
        $this->assertGreaterThanOrEqual(10, $categorias);
        $this->assertGreaterThan(0, $subcategorias);

        // Es ESTRUCTURA: el sembrado no mete ni un producto de nadie. Los insumos
        // del otro cliente NO se copian a la clínica.
        $this->assertSame(0, Material::count(), 'El seeder de categorías no siembra productos');

        // Un renombre de la unidad NO se pisa en la segunda corrida.
        $medicamento = ProductCategory::where('slug', 'medicamento')->firstOrFail();
        $medicamento->update(['name' => 'Medicamentos (farmacia)']);

        $this->seed(\Database\Seeders\ProductCategorySeeder::class);

        $this->assertSame($categorias, ProductCategory::count(), 'La segunda corrida duplicó categorías');
        $this->assertSame($subcategorias, ProductSubcategory::count(), 'La segunda corrida duplicó subcategorías');
        $this->assertSame('Medicamentos (farmacia)', $medicamento->fresh()->name);
        $this->assertSame(0, Material::count());

        // La bandera de medicamento vive en la categoría, no en el nombre.
        $this->assertTrue((bool) ProductCategory::where('slug', 'medicamento')->value('is_medication'));
        $this->assertFalse((bool) ProductCategory::where('slug', 'material-de-curacion')->value('is_medication'));
    }

    // ── 7. La migración se puede revertir (up → down → up) ───────────────

    public function test_la_migracion_de_clasificacion_soporta_up_down_up(): void
    {
        // Una migración que no se puede revertir es una migración que nadie se
        // atreve a desplegar. Se prueba el ciclo completo sobre la BD de pruebas.
        $this->assertTrue(Schema::hasColumn('materials', 'cofepris_fraction'));
        $this->assertTrue(Schema::hasTable('product_subcategories'));

        // Sin filas que referencien: el down suelta FK e índice, no datos.
        Material::query()->delete();
        ProductSubcategory::query()->delete();
        ProductCategory::query()->delete();

        $mMateriales = require database_path('migrations/2026_08_28_210100_add_classification_and_medication_fields_to_materials.php');
        $mCategorias = require database_path('migrations/2026_08_28_210000_create_product_categories_tables.php');

        $mMateriales->down();
        $mCategorias->down();

        $this->assertFalse(Schema::hasColumn('materials', 'cofepris_fraction'));
        $this->assertFalse(Schema::hasColumn('materials', 'product_category_id'));
        $this->assertFalse(Schema::hasColumn('materials', 'product_subcategory_id'));
        $this->assertFalse(Schema::hasColumn('materials', 'barcode'));
        $this->assertFalse(Schema::hasColumn('materials', 'expiry_date'));
        $this->assertFalse(Schema::hasTable('product_categories'));
        $this->assertFalse(Schema::hasTable('product_subcategories'));
        // Lo que ya existía sigue en pie: la migración es ADITIVA.
        $this->assertTrue(Schema::hasColumn('materials', 'name'));
        $this->assertTrue(Schema::hasColumn('materials', 'cost'));
        $this->assertTrue(Schema::hasColumn('materials', 'min_quantity'));
        $this->assertTrue(Schema::hasTable('material_stock'));
        $this->assertTrue(Schema::hasTable('material_lots'));

        $mCategorias->up();
        $mMateriales->up();

        $this->assertTrue(Schema::hasTable('product_categories'));
        $this->assertTrue(Schema::hasTable('product_subcategories'));
        $this->assertTrue(Schema::hasColumn('materials', 'product_category_id'));
        $this->assertTrue(Schema::hasColumn('materials', 'product_subcategory_id'));
        $this->assertTrue(Schema::hasColumn('materials', 'cofepris_fraction'));
        $this->assertTrue(Schema::hasColumn('materials', 'barcode'));
        $this->assertTrue(Schema::hasColumn('materials', 'expiry_date'));

        // Y la estructura reconstruida SIRVE (no solo existe).
        $categoria = ProductCategory::create([
            'name' => 'Reconstruida', 'slug' => 'reconstruida', 'is_medication' => true, 'active' => true,
        ]);
        $material = Material::create($this->materialPayload([
            'name' => 'Post-migración', 'product_category_id' => $categoria->id,
            'cofepris_fraction' => CofeprisFraction::II->value,
        ]));
        $this->assertTrue($material->fresh()->requiresControlBook());
        $this->assertTrue($material->fresh()->isMedication());
    }

    // ── 8. La pantalla y el backend no se separan ────────────────────────
    //
    // El paquete llegó con la PLANTILLA de Inventory.vue reescrita y el <script>
    // sin tocar (el agente que lo escribió se quedó sin cuota a medio archivo).
    // Resultado: la plantilla llamaba a `isControlled()`, `fractionLabel()`,
    // `expiryClass()`, `onCategoryChange()`, `subcategoryOptions` y
    // `expiringMaterials` — nada de eso existía. La pestaña de catálogo reventaba
    // al pintar el primer producto y el botón «Guardar cambios» hacía POST, o sea
    // DUPLICABA el producto en vez de corregirlo. Ninguna prueba de backend podía
    // verlo: el servidor respondía perfecto. Estos dos casos leen el .vue.

    /** El bloque `<script>` del archivo (donde viven props, computed y métodos). */
    private function inventoryVue(): array
    {
        $path = resource_path('js/Pages/Inventory.vue');
        $this->assertFileExists($path);
        $vue = file_get_contents($path);

        $corte = strpos($vue, "\n<script>");
        $this->assertNotFalse($corte, 'Inventory.vue perdió su bloque <script>.');

        return ['template' => substr($vue, 0, $corte), 'script' => substr($vue, $corte), 'todo' => $vue];
    }

    public function test_la_pantalla_de_inventarios_tiene_cableado_lo_que_su_plantilla_usa(): void
    {
        ['template' => $template, 'script' => $script] = $this->inventoryVue();

        // 1. Lo que sirve InventoryController::index tiene que estar DECLARADO como
        //    prop, o Vue lo ignora y la plantilla lee `undefined`.
        foreach (['productCategories', 'cofeprisFractions', 'caducidadUmbrales', 'expiringMaterials'] as $prop) {
            $this->assertStringContainsString($prop, $template, "La plantilla dejó de usar `{$prop}`.");
            $this->assertMatchesRegularExpression(
                '/^\s{4}' . $prop . ':/m',
                $script,
                "Inventory.vue usa `{$prop}` en la plantilla pero no lo declara como prop: llega del backend y se tira.",
            );
        }

        // 2. Cada helper que la plantilla invoca tiene que estar DEFINIDO (computed
        //    o método). Un nombre suelto revienta el render de la pestaña completa.
        foreach ([
            'isControlled', 'fractionLabel', 'expiryClass', 'onCategoryChange',
            'subcategoryOptions', 'selectedCategoryIsMedication', 'selectedFraction',
            'totalValueAtRisk', 'openMaterialModal', 'saveMaterial',
        ] as $helper) {
            $this->assertStringContainsString($helper, $template, "La plantilla dejó de usar `{$helper}`.");
            $this->assertMatchesRegularExpression(
                '/^\s{4}' . $helper . '\s*\(/m',
                $script,
                "Inventory.vue llama a `{$helper}` en la plantilla y no lo define en el <script>.",
            );
        }

        // 3. El buscador del catálogo promete "escanear código de barras": si no lo
        //    compara, la pistola es un teclado que no encuentra nada.
        $this->assertStringContainsString('escanear código de barras', $template);
        preg_match('/filteredCatalogMaterials\(\)\s*\{.*?\n    \},/s', $script, $m);
        $this->assertNotEmpty($m, 'No se pudo leer filteredCatalogMaterials().');
        $this->assertStringContainsString('barcode', $m[0], 'El buscador del catálogo no compara el código de barras.');
    }

    public function test_guardar_un_material_existente_usa_la_ruta_de_edicion_y_no_duplica(): void
    {
        ['script' => $script] = $this->inventoryVue();

        // La ruta de edición existe en el backend…
        $this->assertTrue(\Illuminate\Support\Facades\Route::has('inventory.materials.update'));
        // …y la pantalla la USA. Con POST siempre, «Guardar cambios» daba de alta un
        // producto duplicado y el catálogo se llenaba de gemelos.
        $this->assertStringContainsString(
            'router.put(`/inventory/materials/',
            $script,
            'saveMaterial() no llama a la ruta de edición: guardar cambios duplicaría el producto.',
        );

        // El formulario declara TODOS los campos de entrada. Vue no hace reactivo lo
        // que nace fuera de `data`: un campo ausente se captura y no se envía nunca.
        preg_match('/function emptyMaterialForm\(\)\s*\{.*?\n\}/s', $script, $m);
        $this->assertNotEmpty($m, 'Desapareció el formulario base del material (emptyMaterialForm).');
        foreach ([
            'id', 'product_category_id', 'product_subcategory_id', 'barcode', 'sanitary_reg',
            'manufacturer_ref', 'is_sterile', 'generic_name', 'brand_name', 'pharmaceutical_form',
            'concentration', 'administration_route', 'cofepris_fraction', 'is_high_risk', 'expiry_date',
        ] as $campo) {
            $this->assertStringContainsString(
                $campo . ':',
                $m[0],
                "El formulario de material no declara `{$campo}`: se captura en pantalla y no se guarda.",
            );
        }
        // Y esos campos son exactamente los que el backend acepta.
        $reglas = new \ReflectionMethod(\App\Http\Controllers\InventoryController::class, 'materialRules');
        $reglas->setAccessible(true);
        $aceptados = array_keys($reglas->invoke(app(\App\Http\Controllers\InventoryController::class)));
        foreach (['product_category_id', 'cofepris_fraction', 'barcode', 'expiry_date', 'is_high_risk'] as $campo) {
            $this->assertContains($campo, $aceptados, "El backend dejó de aceptar `{$campo}`.");
        }
    }

    public function test_el_up_de_las_migraciones_es_reejecutable(): void
    {
        // Las guardas `hasTable` / `hasColumn` no son adorno: varias ventanas
        // trabajan sobre este árbol y una migración que revienta a medias deja la
        // base inservible. Correr `up()` sobre lo ya migrado no debe tronar.
        $mCategorias = require database_path('migrations/2026_08_28_210000_create_product_categories_tables.php');
        $mMateriales = require database_path('migrations/2026_08_28_210100_add_classification_and_medication_fields_to_materials.php');

        $mCategorias->up();
        $mMateriales->up();

        $this->assertTrue(Schema::hasTable('product_categories'));
        $this->assertTrue(Schema::hasColumn('materials', 'cofepris_fraction'));
        // Y lo sembrado en setUp sigue ahí (no se recrearon las tablas).
        $this->assertSame(2, ProductCategory::count());
    }
}
