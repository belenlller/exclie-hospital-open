<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\ControlledSubstanceEntry;
use App\Models\Doctor;
use App\Models\Material;
use App\Models\MaterialStock;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Prescription;
use App\Models\ProductCategory;
use App\Models\Setting;
use App\Models\Study;
use App\Models\User;
use App\Support\CantidadEnLetra;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * LIBRO DE CONTROL de medicamentos controlados (COFEPRIS) + receta controlada imprimible.
 *
 * decisión de producto del 29-ago-2026: «se deben de imprimir las recetas controladas para
 * registro». Lo que se ancla aquí es lo que hace auditable a un libro de control, que es
 * exactamente lo que ninguna prueba cubría antes:
 *
 *  1. El asiento nace de la FRACCIÓN del catálogo, no del nombre del medicamento: una
 *     fracción I–III deja renglón y una fracción VI no. Si esto se rompe, o el libro se llena
 *     de material de curación (y nadie lo revisa), o se queda sin el estupefaciente (y la
 *     revisión levanta el hallazgo).
 *  2. El SALDO del libro cuadra con el movimiento de inventario. Un libro con su propia
 *     aritmética es peor que no tener libro: se contradice con el almacén y ninguno de los
 *     dos prueba nada.
 *  3. El impreso sale MEMBRETADO (fuente única `ClinicIdentity`), con saldo corriente, y deja
 *     bitácora — es un documento que SALE del sistema, mismo criterio que el registro de
 *     jornada del art. 132 LFT.
 *  4. La receta controlada imprime la cantidad CON LETRA. No es formalismo: un «2» al que se
 *     le agrega un cero se vuelve «20».
 *  5. Los permisos: la pantalla y el impreso del libro llevan nombre de paciente junto al
 *     psicotrópico, y no los alcanza quien no tiene la vista.
 *
 * Nota de contexto: este árbol trabaja con datos dummy. Las reglas se amarran ANTES de que
 * entren los reales.
 */
class ControlledSubstanceBookTest extends TestCase
{
    use RefreshDatabase;

    private static int $seq = 0;

    private User $admin;

    private Branch $principal;

    private ProductCategory $medicamento;

    private Doctor $medico;

    protected function setUp(): void
    {
        parent::setUp();

        // Setting memoiza la tabla por PROCESO (propiedad static): con RefreshDatabase la BD
        // se revierte pero el cache no. Mismo saneamiento que InventoryCatalogTest.
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setAccessible(true);
        $prop->setValue(null, null);

        $this->principal = Branch::create(['name' => 'Unidad Prueba']);
        $this->admin = $this->user(UserRole::ADMIN, $this->principal->id);

        $this->medicamento = ProductCategory::create([
            'name' => 'Medicamento', 'slug' => 'medicamento-ctrl',
            'is_medication' => true, 'sort' => 10, 'active' => true,
        ]);

        // La CÉDULA vive en el módulo de médicos credencializados: de ahí la toma la receta.
        $this->medico = Doctor::create([
            'name' => 'Dra. Ana Solís', 'professional_id' => '1234567',
            'doctor_type' => 'especialista', 'active' => true,
        ]);
    }

    /** Usuario directo (sin factory): `users` no tiene `email_verified_at`. */
    private function user(UserRole $role, ?int $branchId = null): User
    {
        return User::forceCreate([
            'name' => 'Test '.$role->name,
            'email' => 'ctrl'.(++self::$seq).'@test.local',
            'password' => bcrypt('secret'),
            'role' => $role->value,
            'branch_id' => $branchId,
            'active' => true,
        ]);
    }

    /** Producto del catálogo con su fracción del art. 226 (o sin ella). */
    private function producto(string $nombre, ?int $fraccion, float $existencia = 0): Material
    {
        $material = Material::create([
            'name' => $nombre,
            'product_category_id' => $this->medicamento->id,
            'measure_unit' => 'Ampolleta',
            'presentation' => 'Caja c/5 ampolletas',
            'cofepris_fraction' => $fraccion,
            'cost' => 100,
            'min_quantity' => 0,
            'active' => true,
        ]);

        if ($existencia > 0) {
            MaterialStock::create([
                'material_id' => $material->id,
                'branch_id' => $this->principal->id,
                'quantity' => $existencia,
            ]);
        }

        return $material;
    }

    private function estudio(): Study
    {
        $payer = Payer::firstOrCreate(['name' => 'Particular'], ['active' => true]);
        $patient = Patient::forceCreate([
            'first_name' => 'Mariana', 'paternal_last_name' => 'Prueba', 'maternal_last_name' => 'Controlados',
            'gender' => 'Femenino', 'birth_date' => '1990-05-05', 'municipality' => 'Chihuahua',
            'address' => 'Calle Falsa 123', 'phone_primary' => '6141112233',
        ]);

        return Study::forceCreate([
            'patient_id' => $patient->id,
            'branch_id' => $this->principal->id,
            'payer_id' => $payer->id,
            'doctor_id' => $this->medico->id,
            'study_date' => now(),
            'status' => 1,
        ]);
    }

    /** Cuerpo de una receta con un renglón. */
    private function receta(Material $material, array $extra = []): array
    {
        return array_merge([
            'diagnosis' => 'Dolor postoperatorio',
            'items' => [array_merge([
                'medication' => $material->name,
                'presentation' => $material->presentation,
                'dose' => '1 ampolleta',
                'route' => 'IV',
                'frequency' => 'cada 8 horas',
                'duration' => '3 días',
                'quantity' => '1 caja',
                'material_id' => $material->id,
                'quantity_num' => 2,
            ], $extra['item'] ?? [])],
            'doctor_id' => $this->medico->id,
            'finalize' => true,
        ], array_diff_key($extra, ['item' => null]));
    }

    /** El Expediente Quirúrgico tiene flag propio: sin él la ruta de recetas no existe. */
    private function conExpedienteQx(): void
    {
        Setting::set('expediente_qx_enabled', true);
    }

    // ── 1. El asiento nace de la FRACCIÓN, no del nombre ─────────────────

    public function test_prescribir_una_fraccion_i_a_iii_deja_asiento_en_el_libro(): void
    {
        $this->conExpedienteQx();
        $study = $this->estudio();
        $fentanilo = $this->producto('Fentanilo 0.05 mg', 1, existencia: 30);

        $this->actingAs($this->admin)
            ->put("/studies/{$study->id}/prescription", $this->receta($fentanilo))
            ->assertSessionHasNoErrors();

        $asiento = ControlledSubstanceEntry::where('material_id', $fentanilo->id)->first();
        $this->assertNotNull($asiento, 'Prescribir un fracción I debe dejar asiento en el libro');
        $this->assertSame(ControlledSubstanceEntry::MOV_PRESCRIPCION, $asiento->movement);
        $this->assertSame('2.00', (string) $asiento->quantity);
        $this->assertSame(1, $asiento->cofepris_fraction);

        // Los datos que la autoridad espera ver en el renglón.
        $this->assertSame('Dra. Ana Solís', $asiento->prescriber_name);
        $this->assertSame('1234567', $asiento->prescriber_license, 'La cédula sale del médico credencializado');
        $this->assertStringContainsString('Mariana', (string) $asiento->patient_name);
        $this->assertSame('Calle Falsa 123', $asiento->patient_address);
        $this->assertNotEmpty($asiento->folio, 'El asiento cita el folio de la receta');

        // Prescribir NO mueve el almacén: el saldo es la existencia del momento.
        $this->assertSame('30.00', (string) $asiento->balance_after);
        $this->assertSame('30.00', (string) MaterialStock::where('material_id', $fentanilo->id)->value('quantity'));

        // Y la receta se quedó con su folio, que es lo que se imprime y lo que el libro cita.
        $rx = Prescription::where('study_id', $study->id)->first();
        $this->assertSame($rx->folio, $asiento->folio);
        $this->assertMatchesRegularExpression('/^RX-\d{4}-\d{6}$/', $rx->folio);
    }

    public function test_prescribir_una_fraccion_vi_no_deja_asiento(): void
    {
        $this->conExpedienteQx();
        $study = $this->estudio();
        // Libre venta: no exige libro. Si apareciera aquí, el libro se volvería un listado
        // de todo lo recetado y dejaría de servir para lo que existe.
        $paracetamol = $this->producto('Paracetamol 500 mg', 6, existencia: 50);

        $this->actingAs($this->admin)
            ->put("/studies/{$study->id}/prescription", $this->receta($paracetamol))
            ->assertSessionHasNoErrors();

        $this->assertSame(0, ControlledSubstanceEntry::count(),
            'Una fracción VI no genera asiento en el libro de control');
    }

    public function test_un_renglon_sin_producto_del_catalogo_no_inventa_fraccion(): void
    {
        $this->conExpedienteQx();
        $study = $this->estudio();

        // Receta de texto libre, como las de antes de este módulo: no hay forma de saber la
        // fracción, así que NO se asienta nada. Adivinarla por el nombre sería peor.
        $this->actingAs($this->admin)->put("/studies/{$study->id}/prescription", [
            'items' => [['medication' => 'Tramadol 100 mg', 'quantity' => '10 tabletas']],
            'finalize' => true,
        ])->assertSessionHasNoErrors();

        $this->assertSame(0, ControlledSubstanceEntry::count());
    }

    // ── 2. Lo que la receta controlada EXIGE de más ──────────────────────

    public function test_un_controlado_sin_cantidad_numerica_se_rechaza(): void
    {
        $this->conExpedienteQx();
        $study = $this->estudio();
        $morfina = $this->producto('Morfina 10 mg', 1, existencia: 10);

        $this->actingAs($this->admin)->put("/studies/{$study->id}/prescription",
            $this->receta($morfina, ['item' => ['quantity_num' => null]]),
        )->assertSessionHasErrors('items.0.quantity_num');

        // Y no quedó media receta guardada: el rechazo ocurre ANTES de escribir.
        $this->assertSame(0, Prescription::count());
        $this->assertSame(0, ControlledSubstanceEntry::count());
    }

    public function test_un_controlado_sin_medico_o_sin_cedula_se_rechaza(): void
    {
        $this->conExpedienteQx();
        $study = $this->estudio();
        $morfina = $this->producto('Morfina 10 mg', 1, existencia: 10);

        // Sin médico.
        $this->actingAs($this->admin)->put("/studies/{$study->id}/prescription",
            $this->receta($morfina, ['doctor_id' => null]),
        )->assertSessionHasErrors('doctor_id');

        // Con médico SIN cédula capturada: el mensaje dice a dónde ir a capturarla.
        $sinCedula = Doctor::create(['name' => 'Dr. Sin Cédula', 'professional_id' => null, 'active' => true]);
        $this->actingAs($this->admin)->put("/studies/{$study->id}/prescription",
            $this->receta($morfina, ['doctor_id' => $sinCedula->id]),
        )->assertSessionHasErrors('doctor_id');

        $this->assertSame(0, ControlledSubstanceEntry::count());
    }

    public function test_una_receta_normal_sigue_guardandose_sin_medico_ni_cantidad_numerica(): void
    {
        // La regla nueva NO puede endurecer la receta de siempre: el 95% de las recetas de la
        // clínica no llevan controlados y deben seguir guardándose como hasta ayer.
        $this->conExpedienteQx();
        $study = $this->estudio();

        $this->actingAs($this->admin)->put("/studies/{$study->id}/prescription", [
            'items' => [['medication' => 'Amoxicilina 500 mg', 'quantity' => '1 caja']],
            'finalize' => true,
        ])->assertSessionHasNoErrors();

        $this->assertSame(1, Prescription::count());
    }

    public function test_el_asiento_no_se_duplica_al_reescribir_la_misma_receta(): void
    {
        $this->conExpedienteQx();
        $study = $this->estudio();
        $morfina = $this->producto('Morfina 10 mg', 2, existencia: 12);

        $this->actingAs($this->admin)
            ->put("/studies/{$study->id}/prescription", $this->receta($morfina))
            ->assertSessionHasNoErrors();
        $rx = Prescription::where('study_id', $study->id)->first();

        // Se corrige la receta finalizada → NOM-004 crea una versión nueva. La versión nueva
        // es otro papel y le corresponde su propio renglón; lo que no puede pasar es que la
        // MISMA receta se asiente dos veces.
        $this->actingAs($this->admin)->put("/studies/{$study->id}/prescription",
            $this->receta($morfina, ['prescription_id' => $rx->id]),
        )->assertSessionHasNoErrors();

        $this->assertSame(1, ControlledSubstanceEntry::where('prescription_id', $rx->id)->count(),
            'La misma receta no puede tener dos renglones del mismo producto');
    }

    // ── 3. El saldo del libro cuadra con el inventario ───────────────────

    public function test_surtir_un_controlado_asienta_la_salida_con_la_existencia_resultante(): void
    {
        $study = $this->estudio();
        $midazolam = $this->producto('Midazolam 5 mg', 3, existencia: 20);

        $this->actingAs($this->admin)->put("/studies/{$study->id}/materials", [
            'items' => [['material_id' => $midazolam->id, 'quantity' => 6]],
        ])->assertSessionHasNoErrors();

        $asiento = ControlledSubstanceEntry::where('material_id', $midazolam->id)->first();
        $this->assertNotNull($asiento);
        $this->assertSame(ControlledSubstanceEntry::MOV_SALIDA, $asiento->movement);
        $this->assertSame('6.00', (string) $asiento->quantity);

        // LA prueba del libro: su saldo es EL del almacén, no uno propio.
        $existencia = (float) MaterialStock::where('material_id', $midazolam->id)
            ->where('branch_id', $this->principal->id)->value('quantity');
        $this->assertSame(14.0, $existencia);
        $this->assertSame(14.0, (float) $asiento->balance_after, 'El saldo del libro cuadra con el inventario');

        // Y el asiento apunta al movimiento de almacén con el que hay que carearlo.
        $this->assertNotNull($asiento->material_entry_id);
        $this->assertSame(-6.0, (float) $asiento->materialEntry->quantity);
    }

    public function test_la_devolucion_tambien_se_asienta_y_el_saldo_sigue_cuadrando(): void
    {
        $study = $this->estudio();
        $midazolam = $this->producto('Midazolam 5 mg', 3, existencia: 20);

        $this->actingAs($this->admin)->put("/studies/{$study->id}/materials", [
            'items' => [['material_id' => $midazolam->id, 'quantity' => 6]],
        ])->assertSessionHasNoErrors();

        // Corrección a la baja: devuelve 2 piezas.
        $this->actingAs($this->admin)->put("/studies/{$study->id}/materials", [
            'items' => [['material_id' => $midazolam->id, 'quantity' => 4]],
        ])->assertSessionHasNoErrors();

        $asientos = ControlledSubstanceEntry::where('material_id', $midazolam->id)
            ->orderBy('id')->get();
        $this->assertCount(2, $asientos, 'La devolución deja su propio renglón');
        $this->assertSame(ControlledSubstanceEntry::MOV_ENTRADA, $asientos[1]->movement);
        $this->assertSame('2.00', (string) $asientos[1]->quantity);

        $existencia = (float) MaterialStock::where('material_id', $midazolam->id)
            ->where('branch_id', $this->principal->id)->value('quantity');
        $this->assertSame(16.0, $existencia);
        $this->assertSame(16.0, (float) $asientos->last()->balance_after,
            'Tras la devolución el último saldo del libro sigue siendo el del almacén');
    }

    public function test_surtir_un_producto_no_controlado_no_toca_el_libro(): void
    {
        $study = $this->estudio();
        $gasas = $this->producto('Gasas 10x10', 6, existencia: 40);

        $this->actingAs($this->admin)->put("/studies/{$study->id}/materials", [
            'items' => [['material_id' => $gasas->id, 'quantity' => 10]],
        ])->assertSessionHasNoErrors();

        $this->assertSame(0, ControlledSubstanceEntry::count());
    }

    // ── 4. El impreso del libro ──────────────────────────────────────────

    public function test_el_impreso_del_libro_sale_membretado_con_saldo_y_deja_bitacora(): void
    {
        // Identidad de la casa por la fuente única (Configuración → Datos de la empresa).
        Setting::set('company_name', 'Clínica de Prueba S.A. de C.V.');
        Setting::set('company_license', 'LS-0001');

        $study = $this->estudio();
        $midazolam = $this->producto('Midazolam 5 mg', 3, existencia: 20);

        $this->actingAs($this->admin)->put("/studies/{$study->id}/materials", [
            'items' => [['material_id' => $midazolam->id, 'quantity' => 6]],
        ])->assertSessionHasNoErrors();

        $respuesta = $this->actingAs($this->admin)->get('/libro-controlados/imprimir?'.http_build_query([
            'desde' => now()->subDay()->toDateString(),
            'hasta' => now()->addDay()->toDateString(),
        ]));

        $respuesta->assertOk();
        // Membrete de la casa (ClinicIdentity), no una constante escrita en la plantilla.
        $respuesta->assertSee('Clínica de Prueba S.A. de C.V.', false);
        $respuesta->assertSee('LS-0001', false);
        // Formato de LIBRO: la columna que lo vuelve auditable.
        $respuesta->assertSee('Existencia', false);
        $respuesta->assertSee('Midazolam 5 mg', false);
        $respuesta->assertSee('Totales del periodo', false);
        // Saldo corriente del renglón (20 − 6).
        $respuesta->assertSee('>14<', false);

        // Cada impresión deja rastro: es un documento que SALE del sistema.
        $this->assertDatabaseHas('audit_log', [
            'action' => 'CONTROLLED_BOOK_PRINTED',
            'user_id' => $this->admin->id,
        ]);
    }

    public function test_el_libro_no_ofrece_manera_de_capturar_ni_corregir_asientos(): void
    {
        // Un libro de control editable a mano no prueba nada. No existe la ruta, punto.
        $rutas = collect(\Illuminate\Support\Facades\Route::getRoutes())
            ->filter(fn ($r) => str_starts_with($r->uri(), 'libro-controlados'));

        $this->assertTrue($rutas->isNotEmpty(), 'El módulo debe tener sus rutas registradas');
        foreach ($rutas as $ruta) {
            $this->assertSame(['GET', 'HEAD'], array_values(array_diff($ruta->methods(), ['OPTIONS'])),
                "La ruta {$ruta->uri()} del libro de control solo puede ser de lectura");
        }
    }

    public function test_el_periodo_del_libro_incluye_el_ultimo_dia_completo(): void
    {
        // `occurred_at` es DATETIME: un `<=` contra la fecha pelada se comería el renglón de
        // las 14:00 del día de cierre. whereDate en LOS DOS extremos.
        $study = $this->estudio();
        $midazolam = $this->producto('Midazolam 5 mg', 3, existencia: 20);

        $this->actingAs($this->admin)->put("/studies/{$study->id}/materials", [
            'items' => [['material_id' => $midazolam->id, 'quantity' => 3]],
        ])->assertSessionHasNoErrors();

        ControlledSubstanceEntry::query()->update(['occurred_at' => now()->startOfDay()->addHours(14)]);

        $this->actingAs($this->admin)
            ->get('/libro-controlados?desde='.now()->toDateString().'&hasta='.now()->toDateString())
            ->assertOk()
            ->assertInertia(function (AssertableInertia $page) {
                $this->assertSame('ControlledBook', $page->toArray()['component']);
                $this->assertCount(1, $page->toArray()['props']['entries'],
                    'El renglón de las 14:00 del día de cierre tiene que estar en el libro');
            });
    }

    // ── 5. La receta controlada imprime la cantidad CON LETRA ────────────

    public function test_la_receta_controlada_imprime_la_cantidad_con_letra(): void
    {
        $this->conExpedienteQx();
        $study = $this->estudio();
        $fentanilo = $this->producto('Fentanilo 0.05 mg', 1, existencia: 30);

        $this->actingAs($this->admin)->put("/studies/{$study->id}/prescription",
            $this->receta($fentanilo, ['item' => ['quantity_num' => 21]]),
        )->assertSessionHasNoErrors();

        $respuesta = $this->actingAs($this->admin)->get("/studies/{$study->id}/print/receta-controlada");

        $respuesta->assertOk();
        // La defensa contra el renglón alterado: número Y letra.
        $respuesta->assertSee('veintiún', false);
        $respuesta->assertSee('(21)', false);
        // Y lo que hace controlada a la receta.
        $respuesta->assertSee('I — Estupefaciente', false);
        $respuesta->assertSee('1234567', false); // cédula, del médico credencializado
        $respuesta->assertSee('Dra. Ana Solís', false);
    }

    public function test_la_receta_controlada_no_inventa_el_folio_del_recetario_especial(): void
    {
        // La fracción I se surte con recetario especial que emite la autoridad, no el sistema.
        // Si la clínica no capturó el folio, el impreso lo señala como pendiente en vez de
        // rellenarlo con algo plausible.
        $this->conExpedienteQx();
        $study = $this->estudio();
        $fentanilo = $this->producto('Fentanilo 0.05 mg', 1, existencia: 30);

        $this->actingAs($this->admin)
            ->put("/studies/{$study->id}/prescription", $this->receta($fentanilo))
            ->assertSessionHasNoErrors();

        $this->actingAs($this->admin)->get("/studies/{$study->id}/print/receta-controlada")
            ->assertOk()
            ->assertSee('Pendiente de confirmar con la clínica', false);

        // Capturado, sí se imprime.
        Prescription::query()->update(['special_recipe_folio' => 'REC-ESP-99887']);
        $this->actingAs($this->admin)->get("/studies/{$study->id}/print/receta-controlada")
            ->assertOk()
            ->assertSee('REC-ESP-99887', false);
    }

    public function test_la_cantidad_con_letra_dice_lo_que_debe_decir(): void
    {
        // Ortografía del español de México: es lo que revisa un inspector.
        $this->assertSame('un', CantidadEnLetra::de(1));
        $this->assertSame('uno', CantidadEnLetra::de(1, apocope: false));
        $this->assertSame('dos', CantidadEnLetra::de(2));
        $this->assertSame('veintiún', CantidadEnLetra::de(21));
        $this->assertSame('treinta y uno', CantidadEnLetra::de(31, apocope: false));
        $this->assertSame('cien', CantidadEnLetra::de(100));
        $this->assertSame('ciento un', CantidadEnLetra::de(101));
        $this->assertSame('mil', CantidadEnLetra::de(1000));
        $this->assertSame('dos mil quinientos', CantidadEnLetra::de(2500));
        // La media unidad es la única fracción que aparece de verdad en una receta.
        $this->assertSame('media', CantidadEnLetra::de(0.5));
        $this->assertSame('dos y media', CantidadEnLetra::de(2.5));
        // Fuera de rango NO se aproxima: se devuelve el número tal cual.
        $this->assertSame('1000001', CantidadEnLetra::de(1000001));
    }

    // ── 6. Permisos ──────────────────────────────────────────────────────

    public function test_quien_no_administra_el_inventario_no_alcanza_el_libro(): void
    {
        // El libro lleva nombre de paciente junto al psicotrópico: no es una pantalla abierta.
        $medico = $this->user(UserRole::MEDICO, $this->principal->id);

        $this->actingAs($medico)->get('/libro-controlados')->assertForbidden();
        $this->actingAs($medico)->get('/libro-controlados/imprimir')->assertForbidden();
    }

    public function test_el_administrador_entra_al_libro_y_recibe_solo_productos_controlados(): void
    {
        $this->producto('Fentanilo 0.05 mg', 1);
        $this->producto('Paracetamol 500 mg', 6);

        $this->actingAs($this->admin)->get('/libro-controlados')
            ->assertOk()
            ->assertInertia(function (AssertableInertia $page) {
                $props = $page->toArray()['props'];
                $this->assertSame('ControlledBook', $page->toArray()['component']);
                // El select de la pantalla ofrece SOLO lo que exige libro: ofrecer el catálogo
                // entero invitaría a buscar en el libro cosas que por definición no están.
                $this->assertCount(1, $props['materials']);
                $this->assertSame('Fentanilo 0.05 mg', $props['materials'][0]['name']);
                // Y las tres fracciones que tienen libro, ni una más.
                $this->assertCount(3, $props['fractions']);
            });
    }

    // ── 7. Estructura: migración y pantalla ──────────────────────────────

    public function test_la_migracion_del_libro_soporta_up_down_up(): void
    {
        $this->assertTrue(Schema::hasTable('controlled_substance_entries'));
        $this->assertTrue(Schema::hasColumn('controlled_substance_entries', 'balance_after'));
        $this->assertTrue(Schema::hasColumn('prescriptions', 'folio'));
        $this->assertTrue(Schema::hasColumn('prescriptions', 'doctor_id'));

        $libro = require database_path('migrations/2026_08_29_110000_create_controlled_substance_entries_table.php');
        $receta = require database_path('migrations/2026_08_29_110100_add_controlled_fields_to_prescriptions.php');

        // Orden inverso al de creación: la hija antes que la columna de la que cuelga.
        $libro->down();
        $receta->down();
        $this->assertFalse(Schema::hasTable('controlled_substance_entries'));
        $this->assertFalse(Schema::hasColumn('prescriptions', 'folio'));

        $receta->up();
        $libro->up();
        $this->assertTrue(Schema::hasTable('controlled_substance_entries'));
        $this->assertTrue(Schema::hasColumn('prescriptions', 'special_recipe_folio'));

        // Reejecutable: correr up() dos veces no debe reventar (varias ventanas, un repo).
        $receta->up();
        $libro->up();
        $this->assertTrue(Schema::hasTable('controlled_substance_entries'));
    }

    public function test_la_pantalla_del_libro_declara_los_props_que_el_servidor_manda(): void
    {
        // La lección cara: el backend responde perfecto y la pantalla está rota porque la
        // plantilla usa algo que el <script> no declara. Este caso LEE el .vue.
        $path = resource_path('js/Pages/ControlledBook.vue');
        $this->assertFileExists($path);
        $vue = file_get_contents($path);

        foreach (['entries', 'totals', 'filters', 'materials', 'fractions', 'branches', 'branchLocked', 'notice'] as $prop) {
            $this->assertMatchesRegularExpression("/\b{$prop}:\s*\{/", $vue,
                "ControlledBook.vue no declara el prop `{$prop}` que el controlador manda.");
        }

        // Todo helper que usa la plantilla tiene que existir en el <script>.
        foreach (['imprimir', 'buscar', 'cantidad', 'tonoMovimiento', 'hayAsientos'] as $helper) {
            $this->assertMatchesRegularExpression("/const\s+{$helper}\s*=/", $vue,
                "ControlledBook.vue llama a `{$helper}` en la plantilla y no lo define en el <script>.");
        }
    }

    public function test_la_pantalla_nueva_entra_al_menu_en_el_mismo_commit(): void
    {
        // Una pantalla sin puerta es una pantalla que nadie usa.
        $layout = file_get_contents(resource_path('js/Layouts/AppLayout.vue'));
        $this->assertStringContainsString("path: '/libro-controlados'", $layout);
        $this->assertStringContainsString("view: 'menu.libro_controlados'", $layout);
        // Y la llave existe en el registro de vistas (si no, el menú nunca la muestra).
        $this->assertTrue(\App\Support\ViewRegistry::exists('menu.libro_controlados'));
    }

    public function test_el_menu_imprimir_del_expediente_ofrece_la_receta_controlada(): void
    {
        // El menú vive en Interpretations.vue y la ruta en web.php: si se separan, el renglón
        // abre un 404 y nadie se entera hasta que lo necesita en el mostrador.
        $vue = file_get_contents(resource_path('js/Pages/Interpretations.vue'));
        $this->assertStringContainsString("slug: 'receta-controlada'", $vue);
        $this->assertTrue(\Illuminate\Support\Facades\Route::has('proc.print.receta-controlada'));

        // Y la pestaña de recetas sabe capturar lo que el controlado exige.
        foreach (['material_id', 'quantity_num', 'rxItemIsControlled', 'rxControlledFaltantes', 'rxPickMaterial'] as $pieza) {
            $this->assertStringContainsString($pieza, $vue,
                "La pestaña de recetas no tiene cableado `{$pieza}` para la receta controlada.");
        }
    }

    public function test_la_bitacora_de_asiento_queda_al_finalizar_la_receta(): void
    {
        $this->conExpedienteQx();
        $study = $this->estudio();
        $fentanilo = $this->producto('Fentanilo 0.05 mg', 1, existencia: 30);

        $this->actingAs($this->admin)
            ->put("/studies/{$study->id}/prescription", $this->receta($fentanilo))
            ->assertSessionHasNoErrors();

        $this->assertTrue(AuditLog::where('action', 'CONTROLLED_BOOK_ENTRY')->exists(),
            'El asiento del libro debe quedar en la bitácora de auditoría');
    }
}
