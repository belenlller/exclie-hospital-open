<?php

namespace Tests\Feature\Security;

use App\Domain\Ai\Services\AiCreditService;
use App\Domain\Ai\Services\ResidentChatService;
use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Setting;
use App\Models\Study;
use App\Models\StudyType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Revisión de seguridad 2026-11-23: candado de OBJETO en la estación de Procedimientos.
 *
 * Los impresos, enfermería, indicaciones, recuperación y terapias ya pasaban por
 * `StudyPolicy::view` (unidad + médico asignado). Las escrituras y varias lecturas JSON del
 * mismo procedimiento, no: bastaba el gate de la pestaña y el número del procedimiento en la
 * URL. Es el mismo IDOR que la clínica cerró en §B-7(1) (`9feacce`) y que este clon no traía.
 *
 * Cada caso de abajo es una petición que ANTES respondía 200/302/422 (llegaba al controlador)
 * y AHORA responde 403. Los casos de «sigue trabajando» prueban que el candado no le quita
 * nada a quien sí alcanza el procedimiento.
 *
 * Datos ficticios.
 */
class ClinicalObjectAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private Study $study;

    private Branch $otraUnidad;

    /** @var array<string,int> ids de los registros hijos del procedimiento */
    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(config('filesystems.uploads_disk'));
        Setting::set('expediente_qx_enabled', true);
        Setting::set('quirofano_enabled', true);

        $this->study = Study::factory()->create();
        $this->otraUnidad = Branch::factory()->create();
        $s = $this->study;
        $now = now();

        $this->ids['consent'] = DB::table('consent_forms')->insertGetId([
            'study_id' => $s->id, 'patient_id' => $s->patient_id, 'type' => 'general',
            'content' => 'Texto ficticio', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->ids['diagnosis'] = DB::table('study_diagnoses')->insertGetId([
            'study_id' => $s->id, 'cie_title' => 'Diagnóstico ficticio', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $kardex = DB::table('nursing_kardexes')->insertGetId([
            'study_id' => $s->id, 'patient_id' => $s->patient_id, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->ids['kardex_med'] = DB::table('nursing_kardex_meds')->insertGetId([
            'nursing_kardex_id' => $kardex, 'medication' => 'Paracetamol', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->ids['lab_order'] = DB::table('lab_orders')->insertGetId([
            'study_id' => $s->id, 'patient_id' => $s->patient_id, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->ids['lab_item'] = DB::table('lab_order_items')->insertGetId([
            'lab_order_id' => $this->ids['lab_order'], 'test_key' => 'otro', 'test_name' => 'Prueba ficticia',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->ids['followup'] = DB::table('followups')->insertGetId([
            'study_id' => $s->id, 'patient_id' => $s->patient_id, 'label' => 'Control 7 días',
            'due_date' => $now->copy()->addWeek()->toDateString(), 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->ids['implant'] = DB::table('implants')->insertGetId([
            'study_id' => $s->id, 'patient_id' => $s->patient_id, 'description' => 'Implante ficticio',
            'quantity' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->ids['pathology'] = DB::table('pathology_studies')->insertGetId([
            'study_id' => $s->id, 'patient_id' => $s->patient_id,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        Storage::disk(config('filesystems.uploads_disk'))->put('photos/ficticia.jpg', 'x');
        $this->ids['photo'] = DB::table('clinical_photos')->insertGetId([
            'study_id' => $s->id, 'patient_id' => $s->patient_id, 'category' => array_key_first(\App\Models\ClinicalPhoto::CATEGORIES),
            'path' => 'photos/ficticia.jpg', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->ids['file'] = DB::table('clinical_files')->insertGetId([
            'patient_id' => $s->patient_id, 'study_id' => $s->id, 'kind' => 'otro', 'title' => 'Adjunto ficticio',
            'file_path' => 'expedientes/ficticio.pdf', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->ids['note'] = DB::table('clinical_notes')->insertGetId([
            'patient_id' => $s->patient_id, 'study_id' => $s->id, 'type' => array_key_first(\App\Models\ClinicalNote::TYPES),
            'content' => 'Nota ficticia', 'note_group' => (string) Str::uuid(), 'version' => 1, 'is_current' => true,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->ids['study_type'] = StudyType::factory()->create()->id;
        $this->ids['interpretation'] = DB::table('interpretations')->insertGetId([
            'study_id' => $s->id, 'study_type_id' => $this->ids['study_type'], 'text' => 'Reporte ficticio',
            'kind' => 'oficial', 'is_current' => true, 'version' => 1, 'status' => 9,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->ids['practice'] = DB::table('interpretations')->insertGetId([
            'study_id' => $s->id, 'study_type_id' => $this->ids['study_type'], 'text' => 'Práctica ficticia',
            'kind' => 'practica', 'is_current' => null, 'version' => 1, 'status' => 9, 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('surgeries')->insert([
            'study_id' => $s->id, 'branch_id' => $s->branch_id, 'patient_id' => $s->patient_id,
            'scheduled_start' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    private function user(UserRole $role, ?int $branchId): User
    {
        return User::factory()->create(['role' => $role, 'active' => true, 'branch_id' => $branchId]);
    }

    /** Médico de la MISMA unidad que no es el asignado del procedimiento. */
    private function medicoAjeno(): User
    {
        $asignado = $this->user(UserRole::MEDICO, $this->study->branch_id);
        $this->study->update(['radiologist_id' => $asignado->id]);

        return $this->user(UserRole::MEDICO, $this->study->branch_id);
    }

    private function uri(string $template): string
    {
        $map = ['{s}' => $this->study->id, '{p}' => $this->study->patient_id];
        foreach ($this->ids as $k => $v) {
            $map['{'.$k.'}'] = $v;
        }

        return strtr($template, $map);
    }

    /** Peticiones de la estación que un médico ajeno YA NO alcanza. */
    public static function rutasDelMedicoAjeno(): array
    {
        return [
            'anestesia' => ['PUT', '/studies/{s}/anesthesia'],
            'hoja de ingreso' => ['PUT', '/studies/{s}/admission'],
            'cirugía segura' => ['PUT', '/studies/{s}/checklist'],
            'consentimiento: alta' => ['POST', '/studies/{s}/consents'],
            'consentimiento: firma' => ['POST', '/consents/{consent}/sign'],
            'nota de enfermería' => ['POST', '/studies/{s}/nursing'],
            'insumos' => ['PUT', '/studies/{s}/materials'],
            'insumos: reabrir' => ['POST', '/studies/{s}/materials/reabrir'],
            'charolas: ligar' => ['POST', '/studies/{s}/charolas'],
            'nota quirúrgica' => ['PUT', '/studies/{s}/surgical-note'],
            'diagnóstico: alta' => ['POST', '/studies/{s}/diagnoses'],
            'cama: asignar' => ['POST', '/studies/{s}/bed'],
            'cama: liberar' => ['DELETE', '/studies/{s}/bed'],
            'nota clínica' => ['POST', '/studies/{s}/clinical-note'],
            'receta' => ['PUT', '/studies/{s}/prescription'],
            'kárdex' => ['PUT', '/studies/{s}/kardex'],
            'kárdex: medicamento' => ['POST', '/studies/{s}/kardex/med'],
            'kárdex: suspender' => ['POST', '/kardex-meds/{kardex_med}/toggle'],
            'laboratorio: solicitud' => ['POST', '/studies/{s}/lab-orders'],
            'laboratorio: resultado' => ['POST', '/lab-items/{lab_item}/result'],
            'seguimientos: lista' => ['GET', '/studies/{s}/followups'],
            'seguimientos: generar' => ['POST', '/studies/{s}/followups/generate'],
            'seguimientos: alta' => ['POST', '/studies/{s}/followups'],
            'seguimientos: hecho' => ['POST', '/followups/{followup}/done'],
            'implantes: lista' => ['GET', '/studies/{s}/implants'],
            'implantes: alta' => ['POST', '/studies/{s}/implants'],
            'implantes: tarjeta' => ['POST', '/implants/{implant}/card-delivered'],
            'histopatología: alta' => ['POST', '/studies/{s}/pathology'],
            'histopatología: estatus' => ['POST', '/pathology/{pathology}/status'],
            'fotos: lista' => ['GET', '/studies/{s}/photos'],
            'fotos: archivo' => ['GET', '/photos/{photo}/file'],
            'fotos: alta' => ['POST', '/studies/{s}/photos'],
            'archivos: lista' => ['GET', '/studies/{s}/files'],
            'archivos: alta' => ['POST', '/studies/{s}/files'],
            'expediente: nota' => ['POST', '/patients/{p}/notes'],
            'expediente: finalizar nota' => ['POST', '/clinical-notes/{note}/finalize'],
            'reporte: aprobar' => ['POST', '/interpretations/{interpretation}/approve'],
            'procedimiento: abrir' => ['POST', '/studies/{s}/open'],
            'aseguradora: generar' => ['POST', '/interpretations/{s}/aseguradoras/generate'],
            'horas del transoperatorio' => ['POST', '/studies/{s}/surgery-times'],
        ];
    }

    #[DataProvider('rutasDelMedicoAjeno')]
    public function test_medico_ajeno_no_alcanza_el_procedimiento(string $method, string $template): void
    {
        $this->actingAs($this->medicoAjeno())
            ->json($method, $this->uri($template))
            ->assertForbidden();
    }

    public function test_medico_ajeno_no_escribe_el_reporte_del_procedimiento(): void
    {
        $this->actingAs($this->medicoAjeno())
            ->postJson('/interpretations', [
                'study_id' => $this->study->id,
                'study_type_id' => $this->ids['study_type'],
                'text' => 'Texto ficticio',
            ])
            ->assertForbidden();
    }

    public function test_el_residente_ia_no_lee_el_historico_de_un_procedimiento_ajeno(): void
    {
        $this->mock(AiCreditService::class, fn ($m) => $m->shouldReceive('hasBalance')->andReturn(true));
        $this->mock(ResidentChatService::class, fn ($m) => $m->shouldReceive('reply')->andReturn(['reply' => 'x']));

        $this->actingAs($this->medicoAjeno())
            ->postJson('/interpretations/resident-chat', ['study_id' => $this->study->id, 'message' => 'Resumen'])
            ->assertForbidden();
    }

    /** Borrados: los hace administración, pero solo en su unidad. */
    public static function borradosDeOtraUnidad(): array
    {
        return [
            'diagnóstico' => ['/diagnoses/{diagnosis}'],
            'kárdex: renglón' => ['/kardex-meds/{kardex_med}'],
            'laboratorio: solicitud' => ['/lab-orders/{lab_order}'],
            'seguimiento' => ['/followups/{followup}'],
            'implante' => ['/implants/{implant}'],
            'histopatología' => ['/pathology/{pathology}'],
            'foto' => ['/photos/{photo}'],
            'archivo' => ['/clinical-files/{file}'],
        ];
    }

    #[DataProvider('borradosDeOtraUnidad')]
    public function test_administrativo_de_otra_unidad_no_borra(string $template): void
    {
        $this->actingAs($this->user(UserRole::ADMINISTRATIVO, $this->otraUnidad->id))
            ->deleteJson($this->uri($template))
            ->assertForbidden();
    }

    /** Recepción y técnico: su candado es la UNIDAD (no son médicos asignables). */
    public static function rutasDeOtraUnidad(): array
    {
        return [
            'recepción: cancelar' => [UserRole::RECEPCION, 'POST', '/studies/{s}/cancel'],
            'recepción: editar en la lista de trabajo' => [UserRole::RECEPCION, 'PUT', '/studies/{s}'],
            'técnico: resultados (JSON)' => [UserRole::TECNICO, 'GET', '/studies/{s}/results'],
            'técnico: captura de resultados' => [UserRole::TECNICO, 'GET', '/studies/{s}/capturar'],
            'técnico: impreso de resultados' => [UserRole::TECNICO, 'GET', '/studies/{s}/results/print'],
        ];
    }

    #[DataProvider('rutasDeOtraUnidad')]
    public function test_personal_de_otra_unidad_no_alcanza_el_procedimiento(UserRole $role, string $method, string $template): void
    {
        $this->actingAs($this->user($role, $this->otraUnidad->id))
            ->json($method, $this->uri($template), $method === 'POST' ? ['cancel_reason' => 'Motivo ficticio'] : [])
            ->assertForbidden();
    }

    public function test_tecnico_de_otra_unidad_no_captura_resultados(): void
    {
        $this->actingAs($this->user(UserRole::TECNICO, $this->otraUnidad->id))
            ->postJson('/results', [
                'study_id' => $this->study->id,
                'analyte_id' => DB::table('analytes')->insertGetId(['study_type_id' => $this->ids['study_type'], 'name' => 'Analito ficticio', 'created_at' => now(), 'updated_at' => now()]),
                'value_num' => 1,
            ])
            ->assertForbidden();
    }

    public function test_maestro_de_otra_unidad_no_califica_la_practica(): void
    {
        $this->actingAs($this->user(UserRole::RADIOLOGO_MAESTRO, $this->otraUnidad->id))
            ->postJson("/interpretations/{$this->ids['practice']}/grade", ['grade' => 90])
            ->assertForbidden();
    }

    /** AgendaQX: confirmar, marcar horas y cambiar estatus por número de cirugía. */
    public static function accionesDeCirugia(): array
    {
        return [
            'confirmar' => ['confirm', ['patient_arrived' => true]],
            'marcar hora' => ['times', ['mark' => 'entered_room']],
            'cancelar' => ['status', ['status' => 'cancelada', 'cancellation_reason' => 'Motivo ficticio']],
        ];
    }

    #[DataProvider('accionesDeCirugia')]
    public function test_recepcion_de_otra_unidad_no_toca_la_cirugia(string $accion, array $datos): void
    {
        $cirugia = DB::table('surgeries')->where('study_id', $this->study->id)->value('id');

        $this->actingAs($this->user(UserRole::RECEPCION, $this->otraUnidad->id))
            ->postJson("/agenda-qx/surgeries/{$cirugia}/{$accion}", $datos)
            ->assertForbidden();
        $this->assertNotSame('cancelada', DB::table('surgeries')->where('id', $cirugia)->value('status'));
    }

    public function test_recepcion_de_la_unidad_sigue_operando_la_agenda(): void
    {
        $cirugia = DB::table('surgeries')->where('study_id', $this->study->id)->value('id');

        $this->actingAs($this->user(UserRole::RECEPCION, $this->study->branch_id))
            ->post("/agenda-qx/surgeries/{$cirugia}/status", ['status' => 'cancelada', 'cancellation_reason' => 'Motivo ficticio'])
            ->assertRedirect();
        $this->assertSame('cancelada', DB::table('surgeries')->where('id', $cirugia)->value('status'));
    }

    // ── Sigue trabajando quien sí alcanza el procedimiento ─────────────────────────────

    public function test_medico_asignado_sigue_trabajando_en_su_procedimiento(): void
    {
        $medico = $this->user(UserRole::MEDICO, $this->study->branch_id);
        $this->study->update(['radiologist_id' => $medico->id]);

        $this->actingAs($medico)->getJson("/studies/{$this->study->id}/followups")->assertOk();
        $this->actingAs($medico)->getJson("/studies/{$this->study->id}/implants")->assertOk();
        $this->actingAs($medico)->getJson("/studies/{$this->study->id}/photos")->assertOk();
        $this->actingAs($medico)->getJson("/studies/{$this->study->id}/files")->assertOk();
        $this->actingAs($medico)->get("/photos/{$this->ids['photo']}/file")->assertOk();

        $this->actingAs($medico)
            ->post("/studies/{$this->study->id}/diagnoses", [
                'cie_title' => 'Diagnóstico ficticio 2',
                'kind' => array_key_first(\App\Models\StudyDiagnosis::KINDS),
            ])
            ->assertRedirect();
        $this->assertDatabaseHas('study_diagnoses', ['study_id' => $this->study->id, 'cie_title' => 'Diagnóstico ficticio 2']);

        $this->actingAs($medico)
            ->post("/patients/{$this->study->patient_id}/notes", [
                'type' => array_key_first(\App\Models\ClinicalNote::TYPES),
                'content' => 'Nota ficticia del médico asignado',
                'study_id' => $this->study->id,
            ])
            ->assertRedirect();
        $this->assertDatabaseHas('clinical_notes', ['content' => 'Nota ficticia del médico asignado']);
    }

    public function test_enfermeria_de_la_unidad_sigue_capturando_sin_ser_la_asignada(): void
    {
        $enfermera = $this->user(UserRole::ENFERMERIA, $this->study->branch_id);

        $respuesta = $this->actingAs($enfermera)->postJson("/studies/{$this->study->id}/nursing", []);
        $this->assertNotSame(403, $respuesta->status());

        $this->actingAs($enfermera)
            ->postJson("/studies/{$this->study->id}/files", [
                'kind' => 'otro', 'title' => 'Laboratorio externo ficticio',
                'file' => UploadedFile::fake()->create('lab.pdf', 10, 'application/pdf'),
            ])
            ->assertCreated();
    }

    public function test_la_nota_del_expediente_no_se_cuelga_del_procedimiento_de_otro_paciente(): void
    {
        $medico = $this->user(UserRole::MEDICO, $this->study->branch_id);
        $this->study->update(['radiologist_id' => $medico->id]);
        $ajeno = Study::factory()->create(['branch_id' => $this->study->branch_id, 'radiologist_id' => $medico->id]);

        // Esta app responde los errores de validación con redirección también a peticiones
        // JSON (bootstrap/app.php, `shouldRenderJsonWhen`), así que se mira la sesión.
        $this->actingAs($medico)
            ->post("/patients/{$this->study->patient_id}/notes", [
                'type' => array_key_first(\App\Models\ClinicalNote::TYPES),
                'content' => 'Nota ficticia cruzada',
                'study_id' => $ajeno->id,
            ])
            ->assertSessionHasErrors('study_id');
        $this->assertDatabaseMissing('clinical_notes', ['content' => 'Nota ficticia cruzada']);
    }
}
