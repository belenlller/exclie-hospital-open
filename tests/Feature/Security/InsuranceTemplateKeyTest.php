<?php

namespace Tests\Feature\Security;

use App\Domain\Ai\Exceptions\AiProviderException;
use App\Domain\Ai\Services\InsuranceReportService;
use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Setting;
use App\Models\Study;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/**
 * Clave de aseguradora en los informes (revisión de seguridad 2026-11-25).
 *
 * La clave llegaba del cliente validada solo como `string` y se pegaba en rutas de archivo:
 * `{clave}.pdf` y `{clave}_fields.json` bajo la carpeta de plantillas (lectura) y
 * `generados/{clave}_...pdf` (escritura de python3). Con `../` se salía de la carpeta de
 * plantillas. Ahora la clave tiene que ser una de las plantillas que existen y, si no lo es,
 * no corre ningún proceso ni se guarda nada.
 */
class InsuranceTemplateKeyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setAccessible(true);
        $prop->setValue(null, null);
        // Plantillas ficticias: el repositorio no trae formatos de aseguradoras.
        config(['informes.templates_path' => base_path('tests/fixtures/insurance-templates')]);
    }

    public function test_una_clave_que_no_es_plantilla_no_llega_a_python(): void
    {
        Process::fake();
        $branch = Branch::factory()->create();
        $study = Study::factory()->create(['branch_id' => $branch->id]);
        $admin = User::factory()->create(['role' => UserRole::ADMIN, 'active' => true, 'branch_id' => $branch->id, 'access_profile_id' => null]);

        foreach (['../insurance-templates/AXA', '../../storage/app/private/informes/generados/x', 'NoExiste'] as $clave) {
            $this->actingAs($admin)->postJson("/interpretations/{$study->id}/aseguradoras/generate", [
                'aseguradora_key' => $clave, 'fields' => ['Nombres' => 'Ficticia'],
            ])->assertStatus(422);
        }

        Process::assertNothingRan();
        $this->assertDatabaseCount('study_insurance_reports', 0);
    }

    public function test_el_servicio_tambien_rechaza_la_clave_y_conoce_las_reales(): void
    {
        $service = app(InsuranceReportService::class);
        $claves = array_column($service->availableTemplates(), 'key');
        $this->assertContains('DEMO-ACROFORM', $claves);

        $service->assertTemplateKey('DEMO-ACROFORM'); // no lanza

        $this->expectException(AiProviderException::class);
        $service->fillPdf('../insurance-templates/DEMO-ACROFORM', [], 1);
    }
}
