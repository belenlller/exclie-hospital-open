<?php

namespace Tests\Feature;

use App\Models\Anesthesiologist;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Study;
use App\Models\Surgeon;
use App\Models\Surgery;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * QUIÉN APARECE COMO «MÉDICO TRATANTE» EN LOS IMPRESOS.
 *
 * Origen (02-sep-2026): los 27 impresos del expediente decían
 * «MÉDICO TRATANTE: A QUIEN CORRESPONDA» aunque la cirugía tuviera cirujano asignado en
 * AgendaQX. Leían `$study->doctor`, que es el médico **que refiere**, no quien opera. Son dos
 * datos distintos y los dos importan; lo que estaba mal era llamar «tratante» al que refiere.
 */
class AttendingPhysicianOnPrintsTest extends TestCase
{
    use RefreshDatabase;

    private function estudioConCirugia(?Doctor $refiere = null): Study
    {
        $study = Study::factory()->create(['doctor_id' => $refiere?->id]);

        $cirujano = Surgeon::create([
            'name' => 'Dr. Emiliano Vargas Sotelo',
            'specialty' => 'Cirugía plástica estética',
            'professional_id' => '0000001',
            'branch_id' => $study->branch_id,
            'active' => true,
        ]);

        Surgery::create([
            'study_id' => $study->id,
            'patient_id' => $study->patient_id,
            'branch_id' => $study->branch_id,
            'surgeon_id' => $cirujano->id,
            'scheduled_start' => now(),
        ]);

        return $study->fresh();
    }

    public function test_el_tratante_es_el_cirujano_que_opera_no_el_que_refiere(): void
    {
        $refiere = Doctor::factory()->create(['name' => 'Dra. Ximena Robledo Nava']);
        $study = $this->estudioConCirugia($refiere);

        $this->assertSame('Dr. Emiliano Vargas Sotelo', $study->attendingPhysician()->name);
        $this->assertSame('Dra. Ximena Robledo Nava', $study->referringPhysician()->name);
    }

    public function test_sin_cirugia_el_tratante_es_el_medico_del_estudio(): void
    {
        // Una consulta o una curación no pasan por quirófano: ahí el tratante es el del estudio,
        // y no hay a quién señalar como «refiere».
        $doctor = Doctor::factory()->create(['name' => 'Dra. Ximena Robledo Nava']);
        $study = Study::factory()->create(['doctor_id' => $doctor->id]);

        $this->assertSame('Dra. Ximena Robledo Nava', $study->attendingPhysician()->name);
        $this->assertNull($study->referringPhysician(), 'No se debe repetir a la misma persona como quien refiere');
    }

    public function test_sin_nadie_asignado_no_revienta(): void
    {
        $study = Study::factory()->create(['doctor_id' => null]);

        $this->assertNull($study->attendingPhysician());
        $this->assertNull($study->referringPhysician());
    }

    public function test_el_impreso_nombra_al_cirujano_y_no_dice_a_quien_corresponda(): void
    {
        $refiere = Doctor::factory()->create(['name' => 'Dra. Ximena Robledo Nava']);
        $study = $this->estudioConCirugia($refiere);

        $admin = User::forceCreate([
            'name' => 'Admin', 'email' => 'attending@test.local', 'password' => bcrypt('x'),
            'role' => \App\Enums\UserRole::ADMIN, 'branch_id' => $study->branch_id, 'active' => true,
        ]);

        // La solicitud usa el parcial de datos del paciente, que es donde vive el encabezado.
        // (La ficha de identificación tiene formato propio y no lleva ese bloque.)
        $html = (string) $this->actingAs($admin)->get("/studies/{$study->id}/print/solicitud")
            ->assertStatus(200)->getContent();

        // Sólo el bloque del encabezado: si falla, el mensaje debe caber en una pantalla.
        preg_match('/<table class="patient-card">.*?<\/table>/s', $html, $m);
        $encabezado = $m[0] ?? '(no se encontró el bloque de datos del paciente)';

        $this->assertStringContainsString('Dr. Emiliano Vargas Sotelo', $encabezado);
        $this->assertStringContainsString('Refiere: Dra. Ximena Robledo Nava', $encabezado);
        $this->assertStringNotContainsString('A QUIEN CORRESPONDA', $encabezado);
    }

    public function test_el_equipo_quirurgico_puede_apuntar_a_su_expediente_credencializado(): void
    {
        // La liga es opcional: el catálogo quirúrgico funciona solo. Cuando existe, es de donde
        // salen la cédula de especialidad y la vigencia de la certificación.
        $doctor = Doctor::factory()->create(['name' => 'Dr. Emiliano Vargas Sotelo']);

        $cirujano = Surgeon::create([
            'name' => 'Dr. Emiliano Vargas Sotelo', 'doctor_id' => $doctor->id, 'active' => true,
        ]);
        $anestesiologa = Anesthesiologist::create([
            'name' => 'Dra. Renata Ibarra Quintana', 'active' => true,
        ]);

        $this->assertTrue($cirujano->doctor->is($doctor));
        $this->assertNull($anestesiologa->doctor, 'La liga no debe ser obligatoria');
    }
}
