<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Material;
use App\Models\Patient;
use App\Models\Quote;
use App\Models\StudyType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * LOS TRES ÚLTIMOS DEL BLOQUE C: datos que existían y no llegaban a donde hacían falta.
 *
 *  · El ASA se captura al programar la cirugía y se vuelve a pedir en la hoja de
 *    anestesia, que abría en «—». Quien llena la hoja no veía lo decidido al programar, y podían
 *    quedar dos ASA distintos para la misma cirugía.
 *  · La cotización no quedaba ligada al expediente aunque el nombre fuera el de una
 *    paciente registrada. La cotización aceptada se recapturaba a mano y el expediente no sabía
 *    que existía: dos mundos.
 *  · La receta de insumos de un servicio sólo se veía abriendo la edición. No había
 *    forma de auditar de un vistazo qué consume cada servicio, que es justo lo que COFEPRIS
 *    pregunta.
 */
class BlockCRemainderTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->branch = Branch::factory()->create();
        $this->admin = User::factory()->create(['role' => UserRole::ADMIN, 'branch_id' => $this->branch->id]);
    }

    // ────────────────────────────────────────────────────────────────

    /** Los conceptos de la cotización por conceptos (servicio + honorarios). */
    private function conceptos(): array
    {
        return [
            'study_type_id' => StudyType::factory()->create()->id,
            'doctor_fee' => 45000,
            'anesthesia_fee' => 0,
        ];
    }

    public function test_la_cotizacion_se_liga_al_expediente_cuando_el_nombre_coincide(): void
    {
        $paciente = Patient::factory()->create(['first_name' => 'Ana', 'paternal_last_name' => 'Beta', 'maternal_last_name' => 'Uno']);

        $this->actingAs($this->admin)->post('/cotizaciones', [
            'client_name' => $paciente->fullName,
            ...$this->conceptos(),
        ])->assertSessionHasNoErrors();

        $this->assertSame($paciente->id, Quote::latest('id')->first()->patient_id,
            'La cotización quedó suelta aunque el nombre es el de una paciente del padrón.');
    }

    public function test_con_dos_pacientes_del_mismo_nombre_no_adivina(): void
    {
        // Adivinar de cuál se trata es peor que no ligar: la cotización acabaría en el
        // expediente de otra persona.
        Patient::factory()->create(['first_name' => 'Ana', 'paternal_last_name' => 'Beta', 'maternal_last_name' => 'Uno']);
        Patient::factory()->create(['first_name' => 'Ana', 'paternal_last_name' => 'Beta', 'maternal_last_name' => 'Uno']);

        $this->actingAs($this->admin)->post('/cotizaciones', [
            'client_name' => 'Ana Beta Uno',
            ...$this->conceptos(),
        ]);

        $this->assertNull(Quote::latest('id')->first()->patient_id);
    }

    public function test_una_cotizacion_a_un_prospecto_sigue_siendo_posible(): void
    {
        // El uso más frecuente: alguien que todavía no es paciente.
        $this->actingAs($this->admin)->post('/cotizaciones', [
            'client_name' => 'Valeria Prospecto',
            ...$this->conceptos(),
        ])->assertSessionHasNoErrors();

        $quote = Quote::latest('id')->first();
        $this->assertNull($quote->patient_id);
        $this->assertSame('Valeria Prospecto', $quote->client_name);
    }

    // ────────────────────────────────────────────────────────────────

    public function test_la_receta_de_insumos_viaja_a_la_pantalla_de_catalogos(): void
    {
        $servicio = StudyType::factory()->create(['name' => 'Rinoplastia funcional']);
        $gasa = Material::create(['name' => 'Gasa estéril 10x10', 'active' => true]);

        DB::table('study_type_materials')->insert([
            'study_type_id' => $servicio->id, 'material_id' => $gasa->id,
            'quantity' => 4, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($this->admin)->get('/catalogs')
            ->assertOk()
            ->assertInertia(function ($page) use ($servicio, $gasa) {
                $tipos = collect($page->toArray()['props']['studyTypes']);
                $mio = $tipos->firstWhere('id', $servicio->id);

                // El nombre y la CANTIDAD: sin la cantidad, la receta no dice lo que consume.
                $this->assertSame('Gasa estéril 10x10', $mio['materials'][0]['name']);
                $this->assertEquals(4, $mio['materials'][0]['pivot']['quantity'],
                    'La cantidad del pivote no llega: el panel mostraría «× 1» para todo.');
            });
    }

    public function test_la_pantalla_pinta_la_receta_en_el_panel_desplegable(): void
    {
        $vista = file_get_contents(resource_path('js/Pages/Catalogs.vue'));

        $this->assertStringContainsString('Receta de insumos', $vista,
            'El panel sigue mostrando sólo el tarifario.');
        $this->assertStringContainsString('m.pivot?.quantity', $vista);
    }

    // ────────────────────────────────────────────────────────────────

    public function test_la_hoja_de_anestesia_precarga_lo_planeado_y_avisa_si_difiere(): void
    {
        $vista = file_get_contents(resource_path('js/Pages/Interpretations.vue'));

        $this->assertStringContainsString('asaPlaneado', $vista);
        $this->assertStringContainsString('asaDifiere', $vista,
            'Si el ASA registrado difiere del planeado, la hoja no lo dice.');
        $this->assertStringContainsString('asa: r.asa ?? planeadoAsa', $vista,
            'La hoja sigue abriendo en «—» aunque el ASA se capturó al programar.');
    }
}
