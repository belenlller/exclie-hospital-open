<?php

namespace Tests\Feature;

use App\Enums\ReuseType;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Material;
use App\Models\MaterialPiece;
use App\Models\Modality;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Setting;
use App\Models\SterilizationLoad;
use App\Models\Study;
use App\Models\StudyMaterialConsumption;
use App\Models\StudyType;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\SuppliesCostService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Tres tipos de producto (desechable / reutilizable con vida finita /
 * reutilizable), piezas individuales del instrumental y costo POR USO.
 *
 * Una prueba por invariante. Se porta la forma de otro sistema de la familia, no el diff.
 */
class MaterialReuseTest extends TestCase
{
    use RefreshDatabase;

    private static int $seq = 0;

    private User $admin;

    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();

        // Setting memoiza por proceso: con RefreshDatabase la BD se revierte pero el
        // cache no (mismo saneamiento que InventoryCatalogTest).
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setAccessible(true);
        $prop->setValue(null, null);

        $this->branch = Branch::create(['name' => 'Unidad Principal']);
        $this->admin = User::forceCreate([
            'name' => 'Admin', 'email' => 'reuse'.(++self::$seq).'@test.local', 'password' => bcrypt('secret'),
            'role' => UserRole::ADMIN->value, 'branch_id' => $this->branch->id, 'active' => true,
        ]);
    }

    private function material(array $extra = []): Material
    {
        return Material::create(array_merge([
            'name' => 'Producto de prueba '.(++self::$seq),
            'provider' => 'Proveedor', 'measure_unit' => 'pieza', 'presentation' => 'Pieza',
            'cost' => 0, 'min_quantity' => 0, 'active' => true,
        ], $extra));
    }

    private function pieza(Material $material, array $extra = []): MaterialPiece
    {
        return MaterialPiece::create(array_merge([
            'material_id' => $material->id, 'code' => 'PZ-'.(++self::$seq), 'branch_id' => $this->branch->id,
        ], $extra));
    }

    private function estudio(): Study
    {
        $payer = Payer::firstOrCreate(['name' => 'Particular'], ['active' => true]);
        $patient = Patient::forceCreate([
            'first_name' => 'Lucía', 'paternal_last_name' => 'Prueba', 'maternal_last_name' => 'Instrumental',
            'gender' => 'Femenino', 'birth_date' => '1988-03-03', 'municipality' => 'Chihuahua',
            'phone_primary' => '6141112233',
        ]);

        return Study::forceCreate([
            'patient_id' => $patient->id, 'branch_id' => $this->branch->id, 'payer_id' => $payer->id,
            'study_date' => now(), 'status' => 1,
        ]);
    }

    // ── 1. Costo por uso ─────────────────────────────────────────────────

    public function test_desechable_aporta_completo_vida_finita_proporcional_y_reutilizable_cero(): void
    {
        $gasa = $this->material(['cost' => 25, 'reuse_type' => ReuseType::DESECHABLE]);
        // Kit de $2,880 que aguanta 20 procedimientos: $144 por uso, no $2,880.
        $kit = $this->material(['cost' => 2880, 'reuse_type' => ReuseType::REUTILIZABLE_LIMITADO, 'max_uses' => 20]);
        // Activo fijo: no es insumo del procedimiento.
        $pinzas = $this->material(['cost' => 1620, 'reuse_type' => ReuseType::REUTILIZABLE]);

        $this->assertEqualsWithDelta(25.0, $gasa->costoPorUso(), 0.001);
        $this->assertEqualsWithDelta(144.0, $kit->costoPorUso(), 0.001);
        $this->assertEqualsWithDelta(0.0, $pinzas->costoPorUso(), 0.001);
    }

    public function test_sin_maximo_capturado_no_se_inventa_una_vida_util(): void
    {
        $sinMax = $this->material(['cost' => 500, 'reuse_type' => ReuseType::REUTILIZABLE_LIMITADO, 'max_uses' => null]);

        // Se cobra completo (comportamiento anterior) y el hueco se nota.
        $this->assertEqualsWithDelta(500.0, $sinMax->costoPorUso(), 0.001);
    }

    public function test_un_producto_existente_sin_clasificar_es_desechable_por_omision(): void
    {
        // La migración es aditiva con default `desechable`: el catálogo que ya existe
        // sigue costeando exactamente igual que antes hasta que alguien lo reclasifique.
        $viejo = $this->material(['cost' => 80]);

        $this->assertSame(ReuseType::DESECHABLE, $viejo->fresh()->reuseType());
        $this->assertEqualsWithDelta(80.0, $viejo->fresh()->costoPorUso(), 0.001);
    }

    public function test_la_receta_del_servicio_suma_costo_por_uso_no_de_compra(): void
    {
        $modalidad = Modality::create(['name' => 'Quirófano', 'code' => 'QX']);
        $servicio = StudyType::create(['modality_id' => $modalidad->id, 'name' => 'Intubación programada']);

        $desechable = $this->material(['cost' => 100, 'reuse_type' => ReuseType::DESECHABLE]);
        $limitado = $this->material(['cost' => 2000, 'reuse_type' => ReuseType::REUTILIZABLE_LIMITADO, 'max_uses' => 10]);
        $reutilizable = $this->material(['cost' => 5000, 'reuse_type' => ReuseType::REUTILIZABLE]);

        $servicio->materials()->attach([
            $desechable->id => ['quantity' => 2],   // 2 × 100 = 200
            $limitado->id => ['quantity' => 1],     // 1 × 2000/10 = 200
            $reutilizable->id => ['quantity' => 1], // activo fijo = 0
        ]);

        $costeo = app(SuppliesCostService::class);
        $this->assertEqualsWithDelta(400.0, $costeo->forStudyType($servicio), 0.001);
        // El criterio viejo habría dicho 200 + 2000 + 5000.
        $this->assertEqualsWithDelta(7200.0, $costeo->purchaseCostForStudyType($servicio), 0.001);
    }

    public function test_el_costeo_por_procedimiento_de_inventarios_suma_costo_por_uso(): void
    {
        Setting::set('inventario_avanzado_enabled', true);
        $estudio = $this->estudio();

        $guantes = $this->material(['cost' => 50, 'reuse_type' => ReuseType::DESECHABLE]);
        $kit = $this->material(['cost' => 3000, 'reuse_type' => ReuseType::REUTILIZABLE_LIMITADO, 'max_uses' => 30]);
        $laringoscopio = $this->material(['cost' => 4500, 'reuse_type' => ReuseType::REUTILIZABLE]);

        foreach ([[$guantes, 4], [$kit, 1], [$laringoscopio, 1]] as [$m, $q]) {
            StudyMaterialConsumption::create(['study_id' => $estudio->id, 'material_id' => $m->id, 'quantity' => $q]);
        }

        $this->actingAs($this->admin)->get('/inventory')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('costing.0.study_id', $estudio->id)
                // 4 × 50 + 3000/30 + 0 = 300 — antes 200 + 3000 + 4500 = 7,700.
                ->where('costing.0.total_cost', 300)
                ->where('costing.0.purchase_cost', 7700)
                ->etc());
    }

    // ── 2. Piezas ────────────────────────────────────────────────────────

    public function test_un_desechable_no_admite_piezas(): void
    {
        $gasa = $this->material(['reuse_type' => ReuseType::DESECHABLE]);

        $this->actingAs($this->admin)->post('/inventory/pieces', ['material_id' => $gasa->id, 'code' => 'GASA-1'])
            ->assertSessionHasErrors('material_id');

        $this->assertSame(0, MaterialPiece::count());
    }

    public function test_dos_piezas_no_comparten_codigo(): void
    {
        $pinzas = $this->material(['reuse_type' => ReuseType::REUTILIZABLE]);

        $this->actingAs($this->admin)->post('/inventory/pieces', ['material_id' => $pinzas->id, 'code' => 'PIN-001'])
            ->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post('/inventory/pieces', ['material_id' => $pinzas->id, 'code' => 'PIN-001'])
            ->assertSessionHasErrors('code');

        $this->assertSame(1, MaterialPiece::count());
        $this->assertSame('disponible', MaterialPiece::first()->status);
        $this->assertSame($this->branch->id, MaterialPiece::first()->branch_id, 'Sin unidad elegida, la pieza nace en la del usuario');
    }

    public function test_usos_y_ciclos_se_cuentan_por_separado_en_el_ciclo_por_ceye(): void
    {
        $kit = $this->material(['reuse_type' => ReuseType::REUTILIZABLE_LIMITADO, 'max_uses' => 3]);
        $pieza = $this->pieza($kit);

        $this->actingAs($this->admin)->post("/inventory/pieces/{$pieza->id}/uso")->assertSessionHasNoErrors();
        $this->assertSame('en_uso', $pieza->fresh()->status);

        $this->actingAs($this->admin)->post("/inventory/pieces/{$pieza->id}/mover", ['destino' => 'ceye']);
        $this->assertSame('en_ceye', $pieza->fresh()->status);

        $this->actingAs($this->admin)->post("/inventory/pieces/{$pieza->id}/mover", ['destino' => 'disponible']);
        // Una segunda pasada por autoclave SIN uso: sube el ciclo, no el uso.
        $this->actingAs($this->admin)->post("/inventory/pieces/{$pieza->id}/mover", ['destino' => 'ceye']);
        $this->actingAs($this->admin)->post("/inventory/pieces/{$pieza->id}/mover", ['destino' => 'disponible']);

        $pieza->refresh();
        $this->assertSame(1, $pieza->uses_count);
        $this->assertSame(2, $pieza->cycles_count);
        $this->assertSame('disponible', $pieza->status);
        $this->assertSame(2, $pieza->usosRestantes());
    }

    public function test_usar_una_pieza_agotada_avisa_y_queda_en_bitacora_pero_no_bloquea(): void
    {
        $kit = $this->material(['reuse_type' => ReuseType::REUTILIZABLE_LIMITADO, 'max_uses' => 1]);
        $pieza = $this->pieza($kit, ['uses_count' => 1]);

        $this->assertTrue($pieza->agotada());

        $this->actingAs($this->admin)->post("/inventory/pieces/{$pieza->id}/uso")
            ->assertSessionHasNoErrors()->assertRedirect()
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'ATENCIÓN'));

        $this->assertSame(2, $pieza->fresh()->uses_count, 'Debió registrar el uso de todos modos');
        $this->assertDatabaseHas('audit_log', ['action' => 'MATERIAL_PIECE_OVERUSE']);
    }

    public function test_retirar_exige_motivo_y_la_pieza_se_conserva(): void
    {
        $kit = $this->material(['reuse_type' => ReuseType::REUTILIZABLE_LIMITADO, 'max_uses' => 5]);
        $pieza = $this->pieza($kit, ['uses_count' => 5, 'cycles_count' => 4]);

        $this->actingAs($this->admin)->post("/inventory/pieces/{$pieza->id}/retirar", ['motivo' => ''])
            ->assertSessionHasErrors('motivo');
        $this->assertSame('disponible', $pieza->fresh()->status);

        $this->actingAs($this->admin)->post("/inventory/pieces/{$pieza->id}/retirar", ['motivo' => 'Agotada por usos.'])
            ->assertSessionHasNoErrors();

        $pieza->refresh();
        // No se borra: su historia es lo que dice cuánto duran de verdad.
        $this->assertSame('retirada', $pieza->status);
        $this->assertNotNull($pieza->retired_at);
        $this->assertSame('Agotada por usos.', $pieza->retired_reason);
        $this->assertSame(5, $pieza->uses_count);
        $this->assertSame(4, $pieza->cycles_count);
        $this->assertSame(1, MaterialPiece::count());
        $this->assertDatabaseHas('audit_log', ['action' => 'MATERIAL_PIECE_RETIRE']);
    }

    public function test_una_pieza_retirada_ya_no_se_usa_ni_se_mueve(): void
    {
        $pinzas = $this->material(['reuse_type' => ReuseType::REUTILIZABLE]);
        $pieza = $this->pieza($pinzas, ['status' => 'retirada', 'uses_count' => 7]);

        $this->actingAs($this->admin)->post("/inventory/pieces/{$pieza->id}/uso")->assertStatus(422);
        $this->actingAs($this->admin)->post("/inventory/pieces/{$pieza->id}/mover", ['destino' => 'ceye'])->assertStatus(422);
        $this->actingAs($this->admin)->post("/inventory/pieces/{$pieza->id}/retirar", ['motivo' => 'Otra vez'])->assertStatus(422);

        $this->assertSame(7, $pieza->fresh()->uses_count);
        $this->assertSame('retirada', $pieza->fresh()->status);
    }

    // ── 3. Coherencia del catálogo ───────────────────────────────────────

    public function test_el_maximo_de_usos_se_descarta_si_el_tipo_no_lo_admite(): void
    {
        $payload = [
            'provider' => 'X', 'measure_unit' => 'pieza', 'presentation' => 'Pieza',
            'cost' => 10, 'min_quantity' => 0, 'active' => true, 'is_high_risk' => false,
        ];

        // Una gasa no tiene 20 usos…
        $this->actingAs($this->admin)->post('/inventory/materials', $payload + [
            'name' => 'Gasa con tope absurdo', 'reuse_type' => 'desechable', 'max_uses' => 20,
        ])->assertSessionHasNoErrors();
        // …y unas pinzas no tienen tope.
        $this->actingAs($this->admin)->post('/inventory/materials', $payload + [
            'name' => 'Pinza Kelly', 'reuse_type' => 'reutilizable', 'max_uses' => 50,
        ])->assertSessionHasNoErrors();
        // El de vida finita SÍ lo conserva.
        $this->actingAs($this->admin)->post('/inventory/materials', $payload + [
            'name' => 'Kit de ligadura', 'reuse_type' => 'reutilizable_limitado', 'max_uses' => 20,
        ])->assertSessionHasNoErrors();

        $this->assertNull(Material::where('name', 'Gasa con tope absurdo')->first()->max_uses);
        $this->assertNull(Material::where('name', 'Pinza Kelly')->first()->max_uses);
        $this->assertSame(20, Material::where('name', 'Kit de ligadura')->first()->max_uses);

        // Y un tipo que no existe se rechaza, no se guarda a ciegas.
        $this->actingAs($this->admin)->post('/inventory/materials', $payload + [
            'name' => 'Inventado', 'reuse_type' => 'semidesechable',
        ])->assertSessionHasErrors('reuse_type');
    }

    public function test_editar_sin_mandar_el_tipo_no_reclasifica_el_producto(): void
    {
        // Un cliente viejo que no conoce el campo no debe volver desechable un kit.
        $kit = $this->material(['cost' => 900, 'reuse_type' => ReuseType::REUTILIZABLE_LIMITADO, 'max_uses' => 15]);

        $this->actingAs($this->admin)->put("/inventory/materials/{$kit->id}", [
            'name' => $kit->name, 'provider' => 'X', 'measure_unit' => 'pieza', 'presentation' => 'Pieza',
            'cost' => 950, 'min_quantity' => 0, 'active' => true,
        ])->assertSessionHasNoErrors();

        $kit->refresh();
        $this->assertSame(ReuseType::REUTILIZABLE_LIMITADO, $kit->reuse_type);
        $this->assertSame(15, $kit->max_uses);
        $this->assertEqualsWithDelta(950.0, (float) $kit->cost, 0.001);
    }

    // ── 4. CEYE: la carga sabe qué piezas llevaba ────────────────────────

    public function test_una_carga_no_conforme_dice_que_piezas_reprocesar(): void
    {
        $ceye = Warehouse::create(['branch_id' => $this->branch->id, 'name' => 'CEYE', 'type' => 'ceye', 'active' => true]);
        $load = SterilizationLoad::create(['warehouse_id' => $ceye->id, 'load_date' => now(), 'status' => 'pendiente']);

        $pinzas = $this->material(['reuse_type' => ReuseType::REUTILIZABLE]);
        $a = $this->pieza($pinzas, ['code' => 'A-007']);
        $b = $this->pieza($pinzas, ['code' => 'A-008']);
        $retirada = $this->pieza($pinzas, ['code' => 'A-009', 'status' => 'retirada']);

        $this->actingAs($this->admin)->post("/ceye/loads/{$load->id}/link-piece", ['code' => 'A-007'])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post("/ceye/loads/{$load->id}/link-piece", ['code' => 'A-008'])->assertSessionHasNoErrors();
        // Repetir no duplica; una retirada o un código inexistente no entran.
        $this->actingAs($this->admin)->post("/ceye/loads/{$load->id}/link-piece", ['code' => 'A-007'])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post("/ceye/loads/{$load->id}/link-piece", ['code' => 'A-009'])->assertSessionHasErrors('code');
        $this->actingAs($this->admin)->post("/ceye/loads/{$load->id}/link-piece", ['code' => 'NO-EXISTE'])->assertSessionHasErrors('code');

        $this->assertEqualsCanonicalizing([$a->id, $b->id], $load->pieces()->pluck('material_pieces.id')->all());
        $this->assertSame([$load->id], $a->sterilizationLoads()->pluck('sterilization_loads.id')->all());
        // Ligar a la carga NO cuenta el ciclo (se cuenta al regresar del CEYE).
        $this->assertSame(0, $a->fresh()->cycles_count);

        $this->actingAs($this->admin)->post("/ceye/loads/{$load->id}/status", [
            'chemical_indicator' => true, 'biological_indicator' => false,
        ]);

        $this->assertSame('no_conforme', $load->fresh()->status);
        $bitacora = AuditLog::where('action', 'CEYE_LOAD_STATUS')->latest('id')->value('description');
        $this->assertStringContainsString('REPROCESAR piezas', $bitacora);
        $this->assertStringContainsString('A-007', $bitacora);
        $this->assertStringContainsString('A-008', $bitacora);
        $this->assertStringNotContainsString('A-009', $bitacora);
        $this->assertNotNull($retirada->fresh());
    }

    // ── 5. Pantalla y migraciones ────────────────────────────────────────

    public function test_la_pantalla_sirve_tipos_piezas_y_solo_ofrece_reutilizables_para_alta(): void
    {
        $gasa = $this->material(['name' => 'Gasa', 'reuse_type' => ReuseType::DESECHABLE]);
        $kit = $this->material(['name' => 'Kit laringoscopio', 'reuse_type' => ReuseType::REUTILIZABLE_LIMITADO, 'max_uses' => 2]);
        $this->pieza($kit, ['code' => 'KL-1', 'uses_count' => 2]);

        $this->actingAs($this->admin)->get('/inventory')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('reuseTypes', 3)
                ->has('reusableMaterials', 1)
                ->where('reusableMaterials.0.id', $kit->id)
                ->where('pieces.0.code', 'KL-1')
                ->where('pieces.0.agotada', true)
                ->where('pieces.0.usos_restantes', 0)
                ->etc());

        // Y la plantilla usa lo que el controlador manda (mismo guardia que
        // InventoryCatalogTest: un prop no declarado llega y se tira).
        $vue = file_get_contents(resource_path('js/Pages/Inventory.vue'));
        [$template, $script] = explode("\n<script>", $vue, 2);
        foreach (['reuseTypes', 'pieces', 'reusableMaterials'] as $prop) {
            $this->assertStringContainsString($prop, $template);
            $this->assertMatchesRegularExpression('/^\s{4}'.$prop.':/m', $script, "Inventory.vue no declara `{$prop}`.");
        }
        foreach (['openPieceModal', 'savePiece', 'usarPieza', 'moverPieza', 'openRetireModal', 'retirarPieza', 'linkLoadPiece', 'pieceLabel', 'pieceTone', 'reuseLabel'] as $helper) {
            $this->assertMatchesRegularExpression('/^\s{4}'.$helper.'\s*\(/m', $script, "Inventory.vue no define `{$helper}`.");
        }
        preg_match('/function emptyMaterialForm\(\)\s*\{.*?\n\}/s', $script, $m);
        $this->assertStringContainsString('reuse_type:', $m[0]);
        $this->assertStringContainsString('max_uses:', $m[0]);
        $this->assertNotNull($gasa);
    }

    public function test_las_migraciones_son_aditivas_reejecutables_y_reversibles(): void
    {
        $mTipo = require database_path('migrations/2026_09_23_100000_add_reuse_type_to_materials.php');
        $mPiezas = require database_path('migrations/2026_09_23_100100_create_material_pieces_table.php');
        $mPivote = require database_path('migrations/2026_09_23_100200_create_sterilization_load_piece_table.php');

        // Reejecutar up() sobre lo ya migrado no truena (varias ventanas, un árbol).
        $mTipo->up();
        $mPiezas->up();
        $mPivote->up();

        $mPivote->down();
        $mPiezas->down();
        $mTipo->down();
        $this->assertFalse(Schema::hasColumn('materials', 'reuse_type'));
        $this->assertFalse(Schema::hasColumn('materials', 'max_uses'));
        $this->assertFalse(Schema::hasTable('material_pieces'));
        $this->assertFalse(Schema::hasTable('sterilization_load_piece'));
        // Aditiva: lo que ya existía sigue en pie.
        $this->assertTrue(Schema::hasColumn('materials', 'cost'));
        $this->assertTrue(Schema::hasTable('sterilization_loads'));

        $mTipo->up();
        $mPiezas->up();
        $mPivote->up();
        $this->assertTrue(Schema::hasColumn('materials', 'reuse_type'));
        $this->assertTrue(Schema::hasTable('sterilization_load_piece'));
        $this->assertSame(ReuseType::DESECHABLE, $this->material()->fresh()->reuse_type);
    }
}
