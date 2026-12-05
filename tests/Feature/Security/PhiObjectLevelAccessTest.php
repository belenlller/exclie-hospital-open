<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Study;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

/**
 * Cierre de auditoría IDOR de PHI: impresos, PDFs, informes, expediente y FHIR
 * eran accesibles por ID con solo un gate de ROL. Las Policies por modelo (StudyPolicy /
 * PatientPolicy) imponen control a nivel de objeto: sucursal, médico asignado y
 * exclusión del expediente para roles externos (DEPENDENCIA).
 */
class PhiObjectLevelAccessTest extends TestCase
{
    use RefreshDatabase;

    private function user(UserRole $role, ?int $branchId = null): User
    {
        return User::factory()->create(['role' => $role, 'active' => true, 'branch_id' => $branchId]);
    }

    private function study(array $attrs = []): Study
    {
        $branch = Branch::create(['name' => 'Unidad '.fake()->unique()->numberBetween(1, 9999)]);
        $payer = Payer::create(['name' => 'Particular '.fake()->unique()->numberBetween(1, 9999)]);
        $patient = Patient::create([
            'first_name' => 'Pía',
            'paternal_last_name' => 'Hernández',
            'birth_date' => '1985-05-05',
            'gender' => 'F',
            'municipality' => 'CHIHUAHUA',
            'state' => 'CHIHUAHUA',
            'phone_primary' => '6250000000',
        ]);

        return Study::create(array_merge([
            'patient_id' => $patient->id,
            'branch_id' => $branch->id,
            'payer_id' => $payer->id,
            'study_date' => now(),
        ], $attrs));
    }

    public function test_medico_no_asignado_no_alcanza_impresos_de_otro_estudio(): void
    {
        $study = $this->study();
        $otroMedico = $this->user(UserRole::MEDICO, $study->branch_id);

        $this->actingAs($otroMedico)
            ->get("/studies/{$study->id}/print/consentimiento")
            ->assertForbidden();
    }

    public function test_medico_asignado_si_alcanza_su_estudio(): void
    {
        $medico = $this->user(UserRole::MEDICO);
        $study = $this->study(['radiologist_id' => $medico->id]);
        $medico->update(['branch_id' => $study->branch_id]);

        // La política lo deja pasar; el impreso puede fallar después por datos
        // incompletos del demo, pero NUNCA con 403.
        $response = $this->actingAs($medico)->get("/studies/{$study->id}/print/consentimiento");
        $this->assertNotSame(403, $response->status());
    }

    public function test_usuario_de_otra_sucursal_no_alcanza_el_estudio(): void
    {
        $study = $this->study();
        $otraSucursal = Branch::create(['name' => 'Otra Unidad']);
        $tecnico = $this->user(UserRole::TECNICO, $otraSucursal->id);

        $this->actingAs($tecnico)
            ->get("/studies/{$study->id}/print/consentimiento")
            ->assertForbidden();
    }

    public function test_admin_alcanza_estudios_de_cualquier_sucursal(): void
    {
        $study = $this->study();
        $this->assertTrue(
            Gate::forUser($this->user(UserRole::ADMIN))->allows('view', $study)
        );
    }

    public function test_dependencia_no_alcanza_el_expediente_del_paciente(): void
    {
        $study = $this->study();
        $dependencia = $this->user(UserRole::DEPENDENCIA, $study->branch_id);

        $this->assertFalse(
            Gate::forUser($dependencia)->allows('view', $study->patient)
        );
        // FHIR por ID: 403 aunque el rol pasara el gate de la ruta.
        $this->actingAs($dependencia)
            ->get("/fhir/Patient/{$study->patient_id}")
            ->assertForbidden();
    }

    public function test_recepcion_si_alcanza_el_expediente(): void
    {
        $study = $this->study();
        $recepcion = $this->user(UserRole::RECEPCION, $study->branch_id);

        $this->assertTrue(Gate::forUser($recepcion)->allows('view', $study->patient));
    }

    public function test_medico_sin_procedimiento_del_paciente_no_abre_su_expediente(): void
    {
        $study = $this->study();
        $medico = $this->user(UserRole::MEDICO, $study->branch_id);

        $this->assertFalse(Gate::forUser($medico)->allows('view', $study->patient));

        $asignado = $this->user(UserRole::MEDICO, $study->branch_id);
        $study->update(['radiologist_id' => $asignado->id]);
        $this->assertTrue(Gate::forUser($asignado)->allows('view', $study->patient));
    }

    public function test_export_arco_exige_alcanzar_al_paciente(): void
    {
        $study = $this->study();
        // Un médico sin procedimiento del paciente no alcanza su export ARCO
        // (la ruta además exige ver-pacientes; la Policy niega por objeto).
        $medicoAjeno = $this->user(UserRole::MEDICO, $study->branch_id);

        $this->assertFalse(Gate::forUser($medicoAjeno)->allows('view', $study->patient));
    }
}
