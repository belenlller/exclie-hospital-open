<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Study;
use App\Models\StudyInsuranceReport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * LA PHI NO SE ESCRIBE AL DISCO DEL CONTENEDOR.
 *
 * En Cloud Run el disco del contenedor es efímero: lo que cae en 'public' o en storage_path()
 * se pierde al reciclar la instancia. `UPLOADS_DISK=gcs` ya estaba efectivo en producción, pero
 * la firma autógrafa del usuario (Configuración y Catálogos) y los informes de aseguradora
 * (PDF con datos de la paciente) seguían escribiéndose fuera de ese disco.
 */
class UploadsDiskPersistenceTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::forceCreate([
            'name' => 'Admin M-002',
            'email' => 'admin@m002.test',
            'password' => bcrypt('x'),
            'role' => UserRole::ADMIN,
            'active' => true,
        ]);
    }

    private function altaConFirma(): array
    {
        return [
            'name' => 'Cirujana con firma',
            'email' => 'firma@m002.test',
            'password' => 'secreto123',
            'role' => UserRole::ADMIN->value,
            'show_kpis' => false,
            'active' => true,
            'signature' => UploadedFile::fake()->image('firma.png'),
        ];
    }

    public function test_la_firma_del_usuario_desde_configuracion_va_al_disco_de_uploads(): void
    {
        config(['filesystems.uploads_disk' => 'gcs-fake']);
        $uploads = Storage::fake('gcs-fake');
        $public = Storage::fake('public');

        $this->actingAs($this->admin())
            ->post('/configuracion/usuarios', $this->altaConFirma())
            ->assertRedirect();

        $path = User::where('email', 'firma@m002.test')->value('signature_path');
        $this->assertNotNull($path);
        $uploads->assertExists($path);
        $public->assertMissing($path);
    }

    public function test_la_firma_del_usuario_desde_catalogos_va_al_disco_de_uploads(): void
    {
        config(['filesystems.uploads_disk' => 'gcs-fake']);
        $uploads = Storage::fake('gcs-fake');
        $public = Storage::fake('public');

        $this->actingAs($this->admin())
            ->post('/catalogs/users', $this->altaConFirma())
            ->assertRedirect();

        $path = User::where('email', 'firma@m002.test')->value('signature_path');
        $this->assertNotNull($path);
        $uploads->assertExists($path);
        $public->assertMissing($path);
    }

    public function test_el_informe_de_aseguradora_se_descarga_del_disco_de_uploads(): void
    {
        config(['filesystems.uploads_disk' => 'gcs-fake']);
        $uploads = Storage::fake('gcs-fake');
        $admin = $this->admin();
        $study = Study::factory()->create();

        $uploads->put('informes/generados/gnp_1_1.pdf', '%PDF-1.4 m002');
        $report = StudyInsuranceReport::create([
            'study_id' => $study->id,
            'user_id' => $admin->id,
            'aseguradora_key' => 'gnp',
            'aseguradora_name' => 'gnp',
            'pdf_path' => 'generados/gnp_1_1.pdf',
            'pdf_filename' => 'gnp_1_1.pdf',
            'fields_total' => 0,
            'fields_filled' => 0,
            'mapped_fields' => [],
        ]);

        $this->actingAs($admin)
            ->get("/insurance-reports/{$report->id}/download")
            ->assertOk()
            ->assertDownload('gnp_1_1.pdf');
    }
}
