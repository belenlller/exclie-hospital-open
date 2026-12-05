<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Patient;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * LA CURP IDENTIFICA A UNA PERSONA, Y A UNA SOLA.
 *
 * ── DE DÓNDE SALE ────────────────────────────────────────────────────────────────────
 * Beta test del 03-sep-2026. Se dieron de alta dos pacientes seguidas: la
 * primera con CURP, la segunda SIN TOCAR ese campo. La segunda quedó guardada con la CURP de
 * la primera — el «Nuevo paciente» reiniciaba campo por campo y se le había olvidado `curp`,
 * y el servidor aceptaba cualquier texto («PRUEBA123») sin comprobar formato ni unicidad.
 *
 * La CURP es la llave de identidad de persona para SIRES/NOM-024 y para el CFDI. Dos
 * expedientes con la misma es de lo primero que encuentra una revisión, y aquí se producía
 * sin que recepción hiciera nada raro.
 *
 * La pantalla ya se corrigió (fábrica `expedienteEnBlanco()` en `Patients.vue`); esto es la
 * regla del servidor, que es la que impide que vuelva por otro camino: importación, API o un
 * formulario viejo en caché.
 */
class PatientCurpIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private function recepcion(): User
    {
        return User::factory()->create(['role' => UserRole::RECEPCION]);
    }

    /** @return array<string, mixed> */
    private function alta(array $extra = []): array
    {
        return array_merge([
            'first_name' => 'Ana',
            'paternal_last_name' => 'Beta',
            'maternal_last_name' => 'Uno',
            'gender' => 'F',
            'birth_date' => '1990-05-14',
            'state' => 'CHIHUAHUA',
            'municipality' => 'CHIHUAHUA',
            'phone_primary' => '6141110001',
        ], $extra);
    }

    public function test_una_curp_no_puede_repetirse_en_dos_expedientes(): void
    {
        $recepcion = $this->recepcion();
        $curp = 'BEUA900514MCHTNN08';

        $this->actingAs($recepcion)->post('/patients', $this->alta(['curp' => $curp]))
            ->assertSessionHasNoErrors();

        $this->actingAs($recepcion)->post('/patients', $this->alta([
            'first_name' => 'Beatriz', 'paternal_last_name' => 'Gamma', 'curp' => $curp,
        ]))->assertSessionHasErrors('curp');

        $this->assertSame(
            1,
            Patient::where('curp', $curp)->count(),
            'Se guardaron dos expedientes con la misma CURP.'
        );
    }

    public function test_editar_a_la_misma_paciente_no_choca_con_su_propia_curp(): void
    {
        $recepcion = $this->recepcion();
        $curp = 'BEUA900514MCHTNN08';

        $this->actingAs($recepcion)->post('/patients', $this->alta(['curp' => $curp]));
        $paciente = Patient::where('curp', $curp)->firstOrFail();

        $this->actingAs($recepcion)
            ->post('/patients', $this->alta(['id' => $paciente->id, 'curp' => $curp, 'occupation' => 'Contadora']))
            ->assertSessionHasNoErrors();

        $this->assertSame('Contadora', $paciente->fresh()->occupation);
    }

    public function test_la_curp_debe_tener_forma_de_curp(): void
    {
        $this->actingAs($this->recepcion())
            ->post('/patients', $this->alta(['curp' => 'PRUEBA123']))
            ->assertSessionHasErrors('curp');

        $this->assertSame(0, Patient::count(), 'Se guardó un expediente con una CURP inventada.');
    }

    /**
     * Sin CURP se puede dar de alta: el sistema no puede exigir lo que la paciente no traiga.
     * Y dos pacientes sin CURP no «chocan» entre sí.
     */
    public function test_se_puede_dar_de_alta_sin_curp_y_dos_veces(): void
    {
        $recepcion = $this->recepcion();

        $this->actingAs($recepcion)->post('/patients', $this->alta(['curp' => '']))
            ->assertSessionHasNoErrors();
        $this->actingAs($recepcion)->post('/patients', $this->alta([
            'first_name' => 'Beatriz', 'paternal_last_name' => 'Gamma', 'curp' => '',
        ]))->assertSessionHasNoErrors();

        $this->assertSame(2, Patient::count());
    }
}
