<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\ClinicalFile;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Study;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * M2(c) — ADJUNTOS DE LA ORDEN DE SOLICITUD (tab Solicitud de la Lista de Trabajo).
 *
 * La hoja con la que el paciente llega (el IMSS lo manda con una orden, la aseguradora
 * con un pase, otro médico con un envío) tenía que quedar archivada. NO se inventó tabla:
 * reusa `clinical_files` con `kind = 'solicitud'` — la columna es `string(20)` en
 * `2026_06_11_000030_create_expediente_tables.php`, no un enum, así que admite el valor
 * SIN migración nueva.
 *
 * Alta, consulta y baja dejan `audit_log`; la baja va bajo `can:eliminar`; el archivo se
 * borra del disco y el registro de auditoría se queda (append-only: son cosas distintas).
 */
class StudyRequestFileTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private Study $study;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(config('filesystems.uploads_disk'));

        $this->branch = Branch::create(['name' => 'Unidad Central']);
        $payer = Payer::create(['name' => 'IMSS']);
        $patient = Patient::create([
            'first_name' => 'Aurora',
            'paternal_last_name' => 'Lozano',
            'birth_date' => '1972-01-30',
            'gender' => 'F',
            'municipality' => 'MIGUEL HIDALGO',
            'state' => 'CIUDAD DE MÉXICO',
            'phone_primary' => '5559998877',
        ]);
        $this->study = Study::create([
            'patient_id' => $patient->id,
            'branch_id' => $this->branch->id,
            'payer_id' => $payer->id,
            'study_date' => now(),
        ]);
    }

    private function user(UserRole $role, ?int $branchId = null): User
    {
        return User::factory()->create([
            'role' => $role,
            'active' => true,
            'branch_id' => $branchId ?? $this->branch->id,
        ]);
    }

    private function adjuntar(User $actor, ?string $title = 'Orden IMSS 2026-0042'): ClinicalFile
    {
        $payload = ['file' => UploadedFile::fake()->create('orden-imss.pdf', 40, 'application/pdf')];
        if ($title !== null) {
            $payload['title'] = $title;
        }

        $this->actingAs($actor)
            ->post("/studies/{$this->study->id}/request-files", $payload)
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        return ClinicalFile::latest('id')->firstOrFail();
    }

    public function test_el_kind_solicitud_no_necesito_migracion(): void
    {
        // Trampa ya pagada: `clinical_files.kind` es string(20), no un enum.
        $this->assertArrayHasKey(ClinicalFile::KIND_SOLICITUD, ClinicalFile::KINDS);

        $file = ClinicalFile::create([
            'patient_id' => $this->study->patient_id,
            'study_id' => $this->study->id,
            'kind' => ClinicalFile::KIND_SOLICITUD,
            'title' => 'Pase de aseguradora',
            'file_path' => 'expedientes/x/solicitudes/pase.pdf',
        ]);

        $this->assertSame('solicitud', $file->fresh()->kind);
        $this->assertSame('Orden de solicitud', $file->kindLabel());
    }

    public function test_sube_la_orden_al_expediente_y_deja_bitacora(): void
    {
        $file = $this->adjuntar($this->user(UserRole::ADMIN));

        // Queda en el EXPEDIENTE del paciente, ligada al procedimiento.
        $this->assertSame(ClinicalFile::KIND_SOLICITUD, $file->kind);
        $this->assertSame($this->study->id, $file->study_id);
        $this->assertSame($this->study->patient_id, $file->patient_id);
        $this->assertSame('Orden IMSS 2026-0042', $file->title);
        Storage::disk(config('filesystems.uploads_disk'))->assertExists($file->file_path);

        // Y la relación acotada del estudio la ve.
        $this->assertTrue($this->study->requestFiles()->where('id', $file->id)->exists());

        $this->assertDatabaseHas('audit_log', [
            'action' => 'STUDY_REQUEST_FILE_UPLOAD',
            'study_id' => $this->study->id,
            'patient_id' => $this->study->patient_id,
        ]);
    }

    public function test_sin_titulo_toma_el_nombre_del_archivo(): void
    {
        $file = $this->adjuntar($this->user(UserRole::ADMIN), null);

        $this->assertSame('orden-imss.pdf', $file->title);
    }

    public function test_la_descarga_sirve_el_archivo_y_deja_bitacora(): void
    {
        $file = $this->adjuntar($this->user(UserRole::ADMIN));

        $this->actingAs($this->user(UserRole::ADMIN))
            ->get("/request-files/{$file->id}")
            ->assertOk();

        $this->assertDatabaseHas('audit_log', [
            'action' => 'STUDY_REQUEST_FILE_VIEW',
            'study_id' => $this->study->id,
        ]);
    }

    public function test_la_baja_borra_el_archivo_pero_la_bitacora_se_queda(): void
    {
        $admin = $this->user(UserRole::ADMIN);
        $file = $this->adjuntar($admin);
        $path = $file->file_path;

        $this->actingAs($admin)->get("/request-files/{$file->id}")->assertOk();
        $this->actingAs($admin)->delete("/request-files/{$file->id}")->assertSessionHasNoErrors();

        // El archivo se va del disco y el registro de la tabla también…
        Storage::disk(config('filesystems.uploads_disk'))->assertMissing($path);
        $this->assertDatabaseMissing('clinical_files', ['id' => $file->id]);

        // …pero los TRES eventos de la bitácora sobreviven: audit_log es append-only.
        foreach (['STUDY_REQUEST_FILE_UPLOAD', 'STUDY_REQUEST_FILE_VIEW', 'STUDY_REQUEST_FILE_DELETE'] as $action) {
            $this->assertDatabaseHas('audit_log', ['action' => $action, 'study_id' => $this->study->id]);
        }
        $this->assertSame(3, AuditLog::where('study_id', $this->study->id)
            ->where('action', 'like', 'STUDY_REQUEST_FILE_%')->count());
    }

    public function test_la_baja_esta_bajo_el_candado_de_eliminar(): void
    {
        $file = $this->adjuntar($this->user(UserRole::ADMIN));

        // Recepción sí puede adjuntar, pero `eliminar` es solo de admin/administrativo.
        $this->actingAs($this->user(UserRole::RECEPCION))
            ->delete("/request-files/{$file->id}")
            ->assertForbidden();

        $this->assertDatabaseHas('clinical_files', ['id' => $file->id]);
    }

    public function test_recepcion_si_puede_adjuntar_la_orden(): void
    {
        // La recepcionista es quien recibe la hoja del paciente: si no puede subirla,
        // la orden se queda en el escritorio y el expediente sigue incompleto.
        $file = $this->adjuntar($this->user(UserRole::RECEPCION));

        $this->assertSame(ClinicalFile::KIND_SOLICITUD, $file->kind);
    }

    public function test_un_usuario_de_otra_unidad_no_alcanza_la_orden(): void
    {
        $file = $this->adjuntar($this->user(UserRole::ADMIN));
        $otra = Branch::create(['name' => 'Otra Unidad']);

        $ajeno = $this->user(UserRole::RECEPCION, $otra->id);
        $this->actingAs($ajeno)->get("/request-files/{$file->id}")->assertForbidden();
        $this->actingAs($ajeno)
            ->post("/studies/{$this->study->id}/request-files", [
                'file' => UploadedFile::fake()->create('otra.pdf', 10, 'application/pdf'),
            ])
            ->assertForbidden();
    }

    public function test_estas_rutas_solo_sirven_ordenes_de_solicitud(): void
    {
        // Un adjunto de laboratorio del mismo expediente responde 404 por esta puerta:
        // no confirma por ID qué más hay en el expediente.
        $lab = ClinicalFile::create([
            'patient_id' => $this->study->patient_id,
            'study_id' => $this->study->id,
            'kind' => 'laboratorio',
            'title' => 'Biometría hemática',
            'file_path' => 'expedientes/x/bh.pdf',
        ]);

        $this->actingAs($this->user(UserRole::ADMIN))
            ->get("/request-files/{$lab->id}")
            ->assertNotFound();
    }

    public function test_rechaza_lo_que_no_es_pdf_ni_imagen(): void
    {
        $this->actingAs($this->user(UserRole::ADMIN))
            ->post("/studies/{$this->study->id}/request-files", [
                'file' => UploadedFile::fake()->create('macro.exe', 10, 'application/x-msdownload'),
            ])
            ->assertSessionHasErrors('file');

        $this->assertSame(0, ClinicalFile::count());
    }
}
