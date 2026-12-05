<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Setting;
use App\Models\StudyType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * LA CAPTURA NO PUEDE EMPUJAR A DUPLICAR.
 *
 * ── DE DÓNDE SALE ────────────────────────────────────────────────────────────────────
 * Beta test del 03-sep-2026. Tres hallazgos distintos que llevan al mismo daño —dos filas
 * donde debería haber una— y que por eso se prueban juntos:
 *
 *  · Tras dar de alta a una paciente, el diálogo se cerraba sin decir nada y la
 *    lista seguía igual. Buscarla por nombre TAMPOCO la encontraba, porque el histórico
 *    excluye a quien no tiene procedimientos y una recién dada de alta nunca tiene. La
 *    reacción natural de recepción es volver a capturarla.
 *  · La fecha de nacimiento aceptaba fechas FUTURAS al dar de alta (no al
 *    editar: había dos reglas para el mismo dato y la de entrada era la floja). Se capturó una
 *    paciente nacida en 2030 y la lista la mostró con «-3 años».
 *  · El «Médico solicitante» en texto libre creaba un médico nuevo sin mirar si
 *    ya existía. «Dr. Vargas» y «dr vargas» se volvían dos, y el reporte de productividad por
 *    médico se partía entre ellos.
 */
class PatientIntakeDoesNotCreateDuplicatesTest extends TestCase
{
    use RefreshDatabase;

    private User $recepcion;

    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::factory()->create(['name' => 'Unidad Principal']);
        $this->recepcion = User::factory()->create(['role' => UserRole::ADMIN, 'branch_id' => $this->branch->id]);
    }

    /** @return array<string, mixed> */
    private function alta(array $extra = []): array
    {
        return array_merge([
            'first_name' => 'Ana', 'paternal_last_name' => 'Beta', 'maternal_last_name' => 'Uno',
            'gender' => 'F', 'birth_date' => '1990-05-10',
            'state' => 'Chihuahua', 'municipality' => 'Chihuahua',
            'phone_primary' => '6141110001',
        ], $extra);
    }

    // ────────────────────────────────────────────────────────────────

    public function test_no_se_puede_dar_de_alta_con_fecha_de_nacimiento_futura(): void
    {
        $this->actingAs($this->recepcion)
            ->post('/patients', $this->alta(['birth_date' => '2030-01-01']))
            ->assertSessionHasErrors('birth_date');

        $this->assertSame(0, Patient::count(), 'Se guardó una paciente que nace dentro de cuatro años.');
    }

    public function test_la_fecha_de_hoy_si_se_acepta(): void
    {
        // Una recién nacida es un alta legítima: el candado es contra el FUTURO, no contra hoy.
        $this->actingAs($this->recepcion)
            ->post('/patients', $this->alta(['birth_date' => now()->toDateString()]))
            ->assertSessionHasNoErrors();

        $this->assertSame(1, Patient::count());
    }

    // ────────────────────────────────────────────────────────────────

    public function test_el_alta_confirma_diciendo_a_quien_se_guardo(): void
    {
        $this->actingAs($this->recepcion)
            ->post('/patients', $this->alta())
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'Ana'));
    }

    public function test_el_alta_de_una_menor_de_edad_avisa_sin_bloquear(): void
    {
        $this->actingAs($this->recepcion)
            ->post('/patients', $this->alta(['birth_date' => now()->subYears(16)->toDateString()]))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'menor de edad'));

        $this->assertSame(1, Patient::count(), 'El aviso no debe impedir el alta: hay tutores y hay procedimientos legítimos.');
    }

    public function test_buscar_por_nombre_encuentra_a_quien_no_tiene_procedimientos(): void
    {
        $recienDadaDeAlta = Patient::factory()->create([
            'first_name' => 'Ana', 'paternal_last_name' => 'Beta',
        ]);

        $this->actingAs($this->recepcion)
            ->get('/patients?search=Beta')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('patients.total', 1));

        $this->assertSame(0, $recienDadaDeAlta->studies()->count(),
            'Punto de la prueba: se encontró aunque no tiene ni un procedimiento.');
    }

    public function test_sin_busqueda_la_lista_sigue_siendo_el_historico(): void
    {
        // El recorte por defecto es deliberado: la pantalla es de segmentación, y sin
        // procedimientos no hay historia que segmentar. Lo que cambió es la BÚSQUEDA.
        Patient::factory()->create(['first_name' => 'Ana', 'paternal_last_name' => 'Beta']);

        $this->actingAs($this->recepcion)
            ->get('/patients')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('patients.total', 0));
    }

    // ────────────────────────────────────────────────────────────────

    public function test_el_medico_en_texto_libre_no_duplica_uno_ya_registrado(): void
    {
        Setting::set('worklist_enabled', true);
        $existente = Doctor::create(['name' => 'Dr. Emiliano Vargas Sotelo', 'specialty' => 'Cirugía', 'active' => true]);

        $paciente = Patient::factory()->create();
        $servicio = StudyType::factory()->create();
        $payer = Payer::factory()->create();

        foreach (['dr emiliano vargas sotelo', 'EMILIANO VARGAS SOTELO', 'Dra. Emiliano  Vargas   Sotelo'] as $variante) {
            $this->actingAs($this->recepcion)->post('/studies', [
                'patient_id' => $paciente->id,
                'branch_id' => $this->branch->id,
                'payer_id' => $payer->id,
                'study_type_ids' => [$servicio->id],
                'doctor_name' => $variante,
            ]);
        }

        $this->assertSame(1, Doctor::count(),
            'Cada forma de escribir el mismo nombre creó un médico nuevo; el reporte por médico se parte.');
        $this->assertSame($existente->id, Doctor::first()->id);
    }

    public function test_un_medico_que_no_existe_si_se_crea(): void
    {
        Setting::set('worklist_enabled', true);
        $paciente = Patient::factory()->create();
        $servicio = StudyType::factory()->create();
        $payer = Payer::factory()->create();

        $this->actingAs($this->recepcion)->post('/studies', [
            'patient_id' => $paciente->id,
            'branch_id' => $this->branch->id,
            'payer_id' => $payer->id,
            'study_type_ids' => [$servicio->id],
            'doctor_name' => 'Dra. Ximena Robledo',
        ]);

        $this->assertSame(1, Doctor::count());
        $this->assertSame('Dra. Ximena Robledo', Doctor::first()->name);
    }
}
