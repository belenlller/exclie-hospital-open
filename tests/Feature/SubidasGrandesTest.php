<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\CredentialRequestUpload;
use App\Models\Patient;
use App\Models\User;
use App\Support\Subidas;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * ARCHIVOS GRANDES EN LOS REGISTROS (05-nov-2026).
 *
 * el responsable del producto: «no pongas límites pequeños, algunos archivos de registro podrían pesar más de
 * 100 MB». El tope de 10 MB venía de Cloud Run (cortaba a 32 MB); en el servidor nginx y PHP
 * ya aceptan 1 GB. Lo que aquí se cuida:
 *  · El tope por archivo sale de UNA fuente (config/subidas.php) y el aviso dice el real.
 *  · Las puertas públicas (registro de personal y portal del paciente) tienen cuota por
 *    solicitud y por IP: con 1 GB por archivo, contar subidas ya no protege el disco.
 *  · Con el disco de adjuntos casi lleno se rechaza y se avisa, en vez de llenar el volumen
 *    que comparten todos los sistemas del servidor.
 *  · Lo rechazado no deja fila ni archivo.
 */
class SubidasGrandesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['filesystems.uploads_disk' => 'local']);
    }

    private function pdf(string $nombre, int $mb): UploadedFile
    {
        return UploadedFile::fake()->create($nombre, $mb * 1024, 'application/pdf');
    }

    private function adjuntar(string $token, string $type, ?string $side, UploadedFile $file, string $ip = '10.0.0.1')
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->postJson('/registro/medico/adjunto', array_filter([
            'token' => $token, 'type' => $type, 'side' => $side, 'file' => $file,
        ], fn ($v) => $v !== null));
    }

    public function test_el_registro_acepta_archivos_de_mas_de_10_mb(): void
    {
        $this->adjuntar((string) Str::uuid(), 'curriculum', null, $this->pdf('cv.pdf', 150))
            ->assertCreated()->assertJsonPath('size_kb', 150 * 1024);

        Storage::disk('local')->assertExists(CredentialRequestUpload::first()->file_path);
    }

    public function test_el_tope_sale_de_la_configuracion_y_el_aviso_dice_el_real(): void
    {
        config(['subidas.max_mb' => 5]);

        $r = $this->adjuntar((string) Str::uuid(), 'curriculum', null, $this->pdf('cv.pdf', 6))->assertStatus(422);

        $this->assertStringContainsString('5 MB', $r->json('errors.file.0'));
        $this->assertSame(0, CredentialRequestUpload::count());
        config(['subidas.max_mb' => 1024]);
        $this->assertSame('1 GB', Subidas::maxTexto());
        config(['subidas.max_mb' => 500]);
        $this->assertSame('500 MB', Subidas::maxTexto());
    }

    public function test_el_formulario_recibe_el_tope_para_avisar_antes_de_subir(): void
    {
        $this->get('/registro/medico')->assertOk()
            ->assertInertia(fn ($p) => $p->where('maxMb', 1024)->where('maxTexto', '1 GB'));
    }

    public function test_una_solicitud_no_junta_mas_de_su_cuota_pero_reemplazar_no_suma(): void
    {
        config(['subidas.mb_por_solicitud' => 10]);
        $token = (string) Str::uuid();

        $this->adjuntar($token, 'identificacion', 'frente', $this->pdf('ine.pdf', 6))->assertCreated();
        // Elegir otra vez el mismo documento y lado REEMPLAZA: el anterior no cuenta.
        $this->adjuntar($token, 'identificacion', 'frente', $this->pdf('ine2.pdf', 6))->assertCreated();
        // Otro documento sí suma: 6 + 6 > 10.
        $r = $this->adjuntar($token, 'identificacion', 'reverso', $this->pdf('ine-reverso.pdf', 6))->assertStatus(422);

        $this->assertStringContainsString('máximo', $r->json('errors.file.0'));
        $this->assertSame(1, CredentialRequestUpload::count());
    }

    public function test_una_misma_ip_no_sube_mas_de_su_cuota_por_hora(): void
    {
        config(['subidas.mb_por_ip_hora' => 10]);

        $this->adjuntar((string) Str::uuid(), 'curriculum', null, $this->pdf('a.pdf', 6), '10.0.0.7')->assertCreated();
        $this->adjuntar((string) Str::uuid(), 'curriculum', null, $this->pdf('b.pdf', 6), '10.0.0.7')->assertStatus(422);
        // Otra conexión no comparte la cuota.
        $this->adjuntar((string) Str::uuid(), 'curriculum', null, $this->pdf('c.pdf', 6), '10.0.0.8')->assertCreated();

        $this->assertSame(2, CredentialRequestUpload::count());
    }

    public function test_con_el_disco_casi_lleno_se_rechaza_sin_dejar_nada(): void
    {
        config(['subidas.min_libre_gb' => 100_000_000]);

        $r = $this->adjuntar((string) Str::uuid(), 'curriculum', null, $this->pdf('cv.pdf', 1))->assertStatus(422);

        $this->assertStringContainsString('espacio', $r->json('errors.file.0'));
        $this->assertSame(0, CredentialRequestUpload::count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    /** El camino viejo (documentos[] en el envío final) también respeta el piso de disco y las cuotas. */
    public function test_el_envio_con_documentos_en_la_misma_peticion_respeta_disco_y_cuotas(): void
    {
        $solicitud = fn (array $docs) => [
            'name' => 'Dra. Beta Prueba', 'email' => 'beta@prueba.test', 'specialty' => 'Cirugía plástica',
            'cedula_federal' => 'BETA0001', 'acepta_aviso' => '1', 'documentos' => $docs,
        ];

        config(['subidas.min_libre_gb' => 100_000_000]);
        $this->post('/registro/medico', $solicitud([['type' => 'curriculum', 'file' => $this->pdf('cv.pdf', 1)]]))
            ->assertSessionHasErrors('documentos');
        $this->assertSame(0, \App\Models\CredentialRequest::count());

        config(['subidas.min_libre_gb' => 0, 'subidas.mb_por_solicitud' => 10]);
        $this->post('/registro/medico', $solicitud([
            ['type' => 'curriculum', 'file' => $this->pdf('cv.pdf', 6)],
            ['type' => 'fotografia', 'file' => UploadedFile::fake()->create('foto.jpg', 6 * 1024, 'image/jpeg')],
        ]))->assertSessionHasErrors('documentos');
        $this->assertSame(0, \App\Models\CredentialRequest::count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_el_portal_del_paciente_acepta_archivos_grandes_con_cuota_por_pre_registro(): void
    {
        config(['subidas.mb_por_solicitud' => 200]);
        $this->post('/portal/registro', [
            'first_name' => 'Paciente', 'paternal_last_name' => 'Prueba', 'maternal_last_name' => 'Portal',
            'birth_date' => '1990-05-10', 'phone_primary' => '6140000001', 'email' => 'paciente@example.com',
            'password' => 'secreta123', 'password_confirmation' => 'secreta123',
            'acepta_aviso' => true, 'acepta_datos_sensibles' => true,
        ])->assertRedirect(route('portal.home'));

        $this->get('/portal')->assertOk()->assertInertia(fn ($p) => $p->where('maxTexto', '1 GB'));

        $this->post('/portal/estudios', ['kind' => 'imagen', 'title' => 'Mastografía', 'file' => $this->pdf('masto.pdf', 120)],
            ['Accept' => 'application/json'])->assertCreated();
        $r = $this->post('/portal/estudios', ['kind' => 'imagen', 'title' => 'Ultrasonido', 'file' => $this->pdf('us.pdf', 120)],
            ['Accept' => 'application/json'])->assertStatus(422);

        $this->assertStringContainsString('máximo', $r->json('message'));
    }

    public function test_el_expediente_acepta_archivos_de_mas_de_25_mb_y_los_descarga_por_partes(): void
    {
        $branch = Branch::factory()->create();
        $admin = User::factory()->create(['role' => UserRole::ADMIN, 'branch_id' => $branch->id]);
        $patient = Patient::factory()->create();

        $this->actingAs($admin)->post("/patients/{$patient->id}/files", [
            'kind' => array_key_first(\App\Models\ClinicalFile::KINDS), 'title' => 'Estudio grande',
            'file' => $this->pdf('estudio.pdf', 40),
        ])->assertSessionHasNoErrors();

        $file = $patient->clinicalFiles()->firstOrFail();
        Storage::disk('local')->assertExists($file->file_path);

        $r = $this->actingAs($admin)->get("/clinical-files/{$file->id}")->assertOk();
        $this->assertInstanceOf(\Symfony\Component\HttpFoundation\StreamedResponse::class, $r->baseResponse);
    }
}
