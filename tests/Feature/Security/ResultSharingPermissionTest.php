<?php

namespace Tests\Feature\Security;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\AccessProfile;
use App\Models\Branch;
use App\Models\Interpretation;
use App\Models\Patient;
use App\Models\Setting;
use App\Models\Study;
use App\Models\StudyType;
use App\Models\User;
use Database\Seeders\AccessProfileSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Revisión de seguridad 2026-11-25 (segunda mitad): envíos de resultados por correo y WhatsApp.
 *
 * Existía la acción «Entregar resultados» (`entregar-resultados`, Admisión) y ninguna ruta la
 * pedía: cualquiera que viera la Lista de Trabajo (enfermería, almacén) marcaba un estudio como
 * ENTREGADO, le mandaba el PDF al correo de la paciente o sacaba el enlace del portal para
 * WhatsApp. Ahora entregar pide esa acción; el correo y el enlace, entregarla o firmar el
 * diagnóstico (el médico que lo aprueba). Los enlaces siguen saliendo de APP_URL (PublicUrl).
 *
 * Datos ficticios; el correo de la paciente es de un dominio de prueba.
 */
class ResultSharingPermissionTest extends TestCase
{
    use RefreshDatabase;

    private Branch $unidad;

    private Study $study;

    private Interpretation $interpretacion;

    protected function setUp(): void
    {
        parent::setUp();
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setAccessible(true);
        $prop->setValue(null, null);

        $this->seed(AccessProfileSeeder::class);
        Mail::fake();
        config(['app.url' => 'https://his.ejemplo.test']);

        $this->unidad = Branch::factory()->create();
        $this->study = Study::factory()->create([
            'branch_id' => $this->unidad->id, 'status' => StudyStatus::APROBADO,
            'patient_id' => Patient::factory()->create(['email' => 'paciente@ejemplo.test'])->id,
        ]);
        $tipo = StudyType::factory()->create();
        $this->study->studyTypes()->attach($tipo->id);
        $this->interpretacion = Interpretation::create([
            'study_id' => $this->study->id, 'study_type_id' => $tipo->id,
            'user_id' => User::factory()->create()->id, 'findings' => 'Texto ficticio.', 'status' => 11, 'is_current' => true,
        ]);
    }

    private function puesto(string $slug, UserRole $role): User
    {
        return User::factory()->create([
            'role' => $role, 'active' => true, 'branch_id' => $this->unidad->id,
            'access_profile_id' => AccessProfile::where('slug', $slug)->value('id'),
        ]);
    }

    public function test_enfermeria_y_almacen_ya_no_entregan_ni_mandan_resultados(): void
    {
        foreach ([
            $this->puesto('enfermeria', UserRole::ENFERMERIA), $this->puesto('enfermera-quirurgica', UserRole::ENFERMERIA),
            $this->puesto('jefa-enfermeria', UserRole::ENFERMERIA), $this->puesto('almacen', UserRole::TECNICO),
        ] as $u) {
            $this->actingAs($u)->postJson("/studies/{$this->study->id}/deliver", ['delivered_to' => 'x', 'channel' => 'email'])->assertForbidden();
            $this->actingAs($u)->getJson("/studies/{$this->study->id}/result-link")->assertForbidden();
            $this->actingAs($u)->postJson("/interpretations/{$this->interpretacion->id}/email")->assertForbidden();
        }

        $this->assertSame(StudyStatus::APROBADO, $this->study->fresh()->status);
        $this->assertDatabaseCount('result_tokens', 0);
        Mail::assertNothingSent();
    }

    public function test_admision_entrega_y_el_medico_que_firma_manda_su_resultado(): void
    {
        $admision = $this->puesto('admision', UserRole::RECEPCION);
        $this->actingAs($admision)->getJson("/studies/{$this->study->id}/result-link")->assertOk()
            ->assertJsonPath('url', fn ($u) => str_starts_with($u, 'https://his.ejemplo.test/'));
        $this->actingAs($admision)->post("/studies/{$this->study->id}/deliver", ['delivered_to' => 'La paciente', 'channel' => 'persona'])
            ->assertSessionHasNoErrors();
        $this->assertSame(StudyStatus::ENTREGADO, $this->study->fresh()->status);

        $medico = $this->puesto('medico', UserRole::MEDICO);
        $this->study->update(['radiologist_id' => $medico->id]);
        $this->actingAs($medico)->getJson("/studies/{$this->study->id}/result-link")->assertOk();
        $this->actingAs($medico)->post("/interpretations/{$this->interpretacion->id}/email")->assertSessionHasNoErrors();

        $this->actingAs(User::factory()->create(['role' => UserRole::TECNICO, 'active' => true, 'branch_id' => $this->unidad->id, 'access_profile_id' => null]))
            ->getJson("/studies/{$this->study->id}/result-link")->assertOk();
    }
}
