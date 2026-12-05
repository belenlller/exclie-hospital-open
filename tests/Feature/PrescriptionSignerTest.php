<?php

namespace Tests\Feature;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Prescription;
use App\Models\Setting;
use App\Models\Study;
use App\Models\StudyType;
use App\Models\Surgeon;
use App\Models\Surgery;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * LA RECETA LA FIRMA UN MÉDICO CON CÉDULA — O NADIE.
 *
 * ── DE DÓNDE SALE ────────────────────────────────────────────────────────────────────
 * Beta test del 03-sep-2026. La receta del postoperatorio —con Midazolam en el
 * renglón— se imprimió firmada por «Admin del Sistema · Cédula profesional: ____». El impreso
 * tomaba como firmante al USUARIO que guardó (`prescriptions.user_id`), que en la clínica es
 * casi siempre enfermería, el capturista o el administrador.
 *
 * Una receta sin nombre y cédula del médico prescriptor no es válida (Reglamento de Insumos
 * para la Salud, arts. 28-29), y con un medicamento de control es lo primero que revisa una
 * verificación de COFEPRIS.
 *
 * ── LA REGLA ─────────────────────────────────────────────────────────────────────────
 * Firma el médico que la receta declara; si no, el cirujano de la cirugía ligada; si tampoco,
 * NADIE: línea en blanco para firma autógrafa. Nunca la cuenta que capturó.
 */
class PrescriptionSignerTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Study $study;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::set('quirofano_enabled', true);

        $this->admin = User::factory()->create(['role' => UserRole::ADMIN, 'name' => 'Admin del Sistema']);
        $branch = Branch::factory()->create(['name' => 'Unidad Principal']);
        $payer = Payer::factory()->create(['name' => 'Público en General']);
        $patient = Patient::factory()->create();
        $servicio = StudyType::factory()->create(['name' => 'Lipoescultura de abdomen', 'is_qx' => true]);

        $this->study = Study::create([
            'patient_id' => $patient->id,
            'branch_id' => $branch->id,
            'payer_id' => $payer->id,
            'study_date' => now(),
            'status' => StudyStatus::APROBADO,
        ]);
        $this->study->studyTypes()->attach($servicio->id);
    }

    private function receta(array $extra = []): Prescription
    {
        return Prescription::create(array_merge([
            'patient_id' => $this->study->patient_id,
            'study_id' => $this->study->id,
            // Quien CAPTURÓ: el administrador. Es el dato que antes se imprimía como firma.
            'user_id' => $this->admin->id,
            'diagnosis' => 'Postoperatorio de lipoescultura',
            'items' => [['medication' => 'Paracetamol', 'dose' => '1 g']],
            'note_group' => 'rx-'.$this->study->id,
            'is_current' => true,
            'version' => 1,
            'finalized_at' => now(),
        ], $extra));
    }

    private function cirujano(?string $cedulaCredencial, string $cedulaCatalogo = '0000001'): Surgeon
    {
        $doctor = $cedulaCredencial
            ? Doctor::factory()->create(['name' => 'Dr. Emiliano Vargas Sotelo', 'professional_id' => $cedulaCredencial])
            : null;

        $cirujano = Surgeon::create([
            'name' => 'Dr. Emiliano Vargas Sotelo',
            'branch_id' => $this->study->branch_id,
            'professional_id' => $cedulaCatalogo,
            'active' => true,
            'doctor_id' => $doctor?->id,
        ]);

        Surgery::create([
            'study_id' => $this->study->id,
            'patient_id' => $this->study->patient_id,
            'branch_id' => $this->study->branch_id,
            'surgeon_id' => $cirujano->id,
            'payer_id' => $this->study->payer_id,
            'scheduled_start' => now(),
            'scheduled_end' => now()->addHours(2),
            'status' => 'confirmada',
        ]);

        return $cirujano;
    }

    public function test_no_imprime_a_la_cuenta_que_capturo_como_si_fuera_el_medico(): void
    {
        $this->receta();

        $html = $this->actingAs($this->admin)->get("/studies/{$this->study->id}/print/receta")->getContent();

        $this->assertStringNotContainsString(
            'Admin del Sistema',
            $html,
            'La receta volvió a salir firmada por la cuenta que capturó.'
        );
        $this->assertStringContainsString(
            'Nombre y firma del médico prescriptor',
            $html,
            'Sin médico identificable la receta debe imprimir la línea en blanco, no un nombre prestado.'
        );
    }

    public function test_firma_el_medico_credencializado_que_la_receta_declara(): void
    {
        $doctor = Doctor::factory()->create(['name' => 'Dra. Renata Ibarra Quintana', 'professional_id' => '0000002']);
        $this->receta(['doctor_id' => $doctor->id]);

        $html = $this->actingAs($this->admin)->get("/studies/{$this->study->id}/print/receta")->getContent();

        $this->assertStringContainsString('Dra. Renata Ibarra Quintana', $html);
        $this->assertStringContainsString('0000002', $html);
        $this->assertStringNotContainsString('Admin del Sistema', $html);
    }

    public function test_si_la_receta_no_declara_medico_firma_el_cirujano_de_la_cirugia(): void
    {
        $this->cirujano('5588793');
        $this->receta();

        $html = $this->actingAs($this->admin)->get("/studies/{$this->study->id}/print/receta")->getContent();

        $this->assertStringContainsString('Dr. Emiliano Vargas Sotelo', $html);
        $this->assertStringContainsString('5588793', $html, 'Debe salir la cédula del expediente credencializado.');
    }

    public function test_un_medico_sin_cedula_no_convierte_el_impreso_en_valido(): void
    {
        // Cirujano en el catálogo pero sin cédula por ningún lado: no hay a quién atribuir.
        $this->cirujano(null, '');
        $this->receta();

        $html = $this->actingAs($this->admin)->get("/studies/{$this->study->id}/print/receta")->getContent();

        $this->assertStringContainsString(
            'Nombre y firma del médico prescriptor',
            $html,
            'Sin cédula por ningún camino, la receta se firma a mano: no se presta un nombre.'
        );
    }
}
