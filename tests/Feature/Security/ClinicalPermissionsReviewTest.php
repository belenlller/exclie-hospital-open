<?php

namespace Tests\Feature\Security;

use App\Domain\Ai\Services\AiCreditService;
use App\Domain\Ai\Services\FormDictationService;
use App\Enums\UserRole;
use App\Models\AccessProfile;
use App\Models\Branch;
use App\Models\ClinicalNote;
use App\Models\Patient;
use App\Models\Setting;
use App\Models\Study;
use App\Models\Surgery;
use App\Models\User;
use Database\Seeders\AccessProfileSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Revisión de seguridad 2026-11-23 (segunda tanda): permisos clínicos de esta variante.
 *
 *  · A1  escrituras clínicas del procedimiento sin `can:editar` ni capacidad de pestaña.
 *  · A2  la DEPENDENCIA alcanzaba fotos, impresos y la bandeja completa de su unidad.
 *  · M3  un médico reescribía, versionaba o finalizaba la nota de otro (NOM-004).
 *  · M7  `POST /patients` con un `id` editaba un expediente con solo poder dar de alta.
 *  · B3  Configuración miraba el rol legado y no el permiso `es-admin` del perfil.
 *  · B6  alta rápida, escaneo de identificación y dictado abiertos a cualquier autenticado.
 *  · B8  `POST /studies/{id}/nursing` vacío respondía 500.
 *
 * Cada caso de bloqueo responde 403 (o 422 en B8) con este cambio, y sin él llegaba al
 * controlador. Los casos «sigue trabajando» son los puestos de fábrica que hacen ese trabajo
 * en la demo (`AccessProfileSeeder`) más el técnico, que sigue por rol. Datos ficticios.
 */
class ClinicalPermissionsReviewTest extends TestCase
{
    use RefreshDatabase;

    private Branch $unidad;

    private Study $study;

    /** @var array<string,int> */
    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(config('filesystems.uploads_disk'));
        Setting::set('expediente_qx_enabled', true);
        Setting::set('quirofano_enabled', true);
        $this->seed(AccessProfileSeeder::class);

        $this->unidad = Branch::factory()->create();
        $this->study = Study::factory()->create(['branch_id' => $this->unidad->id]);
        $s = $this->study;
        $now = now();
        $ordena = $this->legado(UserRole::ADMIN);

        $this->ids['consent'] = DB::table('consent_forms')->insertGetId([
            'study_id' => $s->id, 'patient_id' => $s->patient_id, 'type' => 'general',
            'content' => 'Texto ficticio', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->ids['bed'] = DB::table('beds')->insertGetId([
            'branch_id' => $this->unidad->id, 'name' => 'REC-FICTICIA', 'area' => 'recuperacion',
            'status' => 'disponible', 'active' => true, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->ids['order'] = DB::table('medical_orders')->insertGetId([
            'study_id' => $s->id, 'patient_id' => $s->patient_id, 'ordered_at' => $now,
            'body' => 'Indicación ficticia', 'ordered_by' => $ordena->id, 'doctor_name' => 'Dr. Ficticio',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->ids['lab_order'] = DB::table('lab_orders')->insertGetId([
            'study_id' => $s->id, 'patient_id' => $s->patient_id, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->ids['lab_item'] = DB::table('lab_order_items')->insertGetId([
            'lab_order_id' => $this->ids['lab_order'], 'test_key' => 'otro', 'test_name' => 'Prueba ficticia',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        Storage::disk(config('filesystems.uploads_disk'))->put('photos/ficticia.jpg', 'x');
        $this->ids['photo'] = DB::table('clinical_photos')->insertGetId([
            'study_id' => $s->id, 'patient_id' => $s->patient_id,
            'category' => array_key_first(\App\Models\ClinicalPhoto::CATEGORIES),
            'path' => 'photos/ficticia.jpg', 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    private function perfil(string $slug): int
    {
        return (int) AccessProfile::where('slug', $slug)->value('id');
    }

    /** Usuario con PERFIL de fábrica (como los de la demo). */
    private function puesto(string $slug, UserRole $role, ?int $branchId = null): User
    {
        return User::factory()->create([
            'role' => $role, 'active' => true, 'branch_id' => $branchId ?? $this->unidad->id,
            'access_profile_id' => $this->perfil($slug),
        ]);
    }

    /** Usuario SIN perfil: se resuelve por rol (camino legado). */
    private function legado(UserRole $role, ?int $branchId = null): User
    {
        return User::factory()->create([
            'role' => $role, 'active' => true, 'branch_id' => $branchId ?? $this->unidad->id,
            'access_profile_id' => null,
        ]);
    }

    private function uri(string $template): string
    {
        $map = ['{s}' => $this->study->id, '{p}' => $this->study->patient_id];
        foreach ($this->ids as $k => $v) {
            $map['{'.$k.'}'] = $v;
        }

        return strtr($template, $map);
    }

    // ── A1 · escrituras clínicas ─────────────────────────────────────────────────────────

    /** Escrituras del expediente del procedimiento que el «solo agregar» ya no hace. */
    public static function escriturasClinicas(): array
    {
        return [
            'diagnóstico' => ['POST', '/studies/{s}/diagnoses', self::diagnostico('Diagnóstico ficticio')],
            'consentimiento: alta' => ['POST', '/studies/{s}/consents', ['type' => array_key_first(\App\Models\ConsentForm::TYPES), 'content' => 'Texto ficticio']],
            'consentimiento: firma' => ['POST', '/consents/{consent}/sign', []],
            'hoja de enfermería' => ['POST', '/studies/{s}/nursing', ['shift' => 'matutino']],
            'cama: asignar' => ['POST', '/studies/{s}/bed', ['bed_id' => '{bed}']],
            'kárdex: medicamento' => ['POST', '/studies/{s}/kardex/med', ['medication' => 'Paracetamol']],
            'registro de enfermería: signos' => ['POST', '/studies/{s}/nursing-vitals', ['taken_at' => '2026-11-23 08:00', 'fc' => 80]],
            'indicación: enterado' => ['POST', '/medical-orders/{order}/acknowledge', []],
            'indicación: aplicada' => ['POST', '/medical-orders/{order}/apply', []],
            'laboratorio: resultado' => ['POST', '/lab-items/{lab_item}/result', ['values' => ['valor' => '1']]],
        ];
    }

    #[DataProvider('escriturasClinicas')]
    public function test_capturista_sin_perfil_ya_no_escribe_en_el_expediente(string $method, string $uri, array $payload): void
    {
        $payload = array_map(fn ($v) => is_string($v) ? $this->uri($v) : $v, $payload);

        $this->actingAs($this->legado(UserRole::CAPTURISTA))
            ->json($method, $this->uri($uri), $payload)
            ->assertForbidden();
    }

    public function test_la_dependencia_ya_no_crea_un_diagnostico(): void
    {
        // Es la sonda de la revisión: DEPENDENCIA (solo lectura) dio de alta un diagnóstico.
        $this->actingAs($this->legado(UserRole::DEPENDENCIA))
            ->postJson("/studies/{$this->study->id}/diagnoses", self::diagnostico('Diagnóstico de la sonda'))
            ->assertForbidden();
        $this->assertDatabaseMissing('study_diagnoses', ['cie_title' => 'Diagnóstico de la sonda']);
    }

    public function test_admision_ya_no_captura_en_la_hoja_de_enfermeria_ni_horas_del_quirofano(): void
    {
        // Admisión tiene el permiso transversal de editar, pero no la pestaña de Enfermería:
        // estas dos rutas no pedían la capacidad de la pestaña.
        $this->crearCirugia();
        $admision = $this->puesto('admision', UserRole::RECEPCION);

        $this->actingAs($admision)
            ->postJson("/studies/{$this->study->id}/nursing-vitals", ['taken_at' => '2026-11-23 08:00', 'fc' => 80])
            ->assertForbidden();
        $this->actingAs($admision)
            ->postJson("/studies/{$this->study->id}/surgery-times", ['mark' => 'entered_room'])
            ->assertForbidden();
        $this->assertDatabaseMissing('nursing_vital_signs', ['study_id' => $this->study->id]);
    }

    public function test_enfermeria_de_la_unidad_sigue_documentando(): void
    {
        $enfermera = $this->puesto('enfermeria', UserRole::ENFERMERIA);

        $this->actingAs($enfermera)->post("/studies/{$this->study->id}/nursing", ['shift' => 'vespertino'])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('nursing_records', ['study_id' => $this->study->id, 'shift' => 'vespertino']);

        $this->actingAs($enfermera)->post("/studies/{$this->study->id}/kardex/med", ['medication' => 'Ketorolaco'])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('nursing_kardex_meds', ['medication' => 'Ketorolaco']);

        $this->actingAs($enfermera)->post("/studies/{$this->study->id}/nursing-vitals", ['taken_at' => '2026-11-23 08:00', 'fc' => 88])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('nursing_vital_signs', ['study_id' => $this->study->id, 'fc' => 88]);

        $this->actingAs($enfermera)->post("/medical-orders/{$this->ids['order']}/acknowledge")
            ->assertSessionHasNoErrors();
        $this->assertNotNull(DB::table('medical_orders')->where('id', $this->ids['order'])->value('acknowledged_at'));

        // Consentimientos: la matriz le da «ver», pero su manual le enseña a generarlos (mismo
        // criterio que la clínica §B-7): se queda con `can:editar` sin capacidad de pestaña.
        $this->actingAs($enfermera)->post("/studies/{$this->study->id}/consents", ['type' => array_key_first(\App\Models\ConsentForm::TYPES), 'content' => 'Texto ficticio 2'])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('consent_forms', ['content' => 'Texto ficticio 2']);
    }

    public function test_enfermera_quirurgica_sigue_marcando_horas_desde_su_hoja(): void
    {
        $cirugia = $this->crearCirugia();

        $this->actingAs($this->puesto('enfermera-quirurgica', UserRole::ENFERMERIA))
            ->post("/studies/{$this->study->id}/surgery-times", ['mark' => 'entered_room'])
            ->assertSessionHasNoErrors();
        $this->assertNotNull($cirugia->fresh()->entered_room_at);
    }

    public function test_medico_asignado_y_tecnico_siguen_capturando_diagnosticos_y_resultados(): void
    {
        $medico = $this->puesto('medico', UserRole::MEDICO);
        $this->study->update(['radiologist_id' => $medico->id]);

        $this->actingAs($medico)->post("/studies/{$this->study->id}/diagnoses", self::diagnostico('Dx del médico'))
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('study_diagnoses', ['cie_title' => 'Dx del médico']);

        $tecnico = $this->legado(UserRole::TECNICO);
        $this->actingAs($tecnico)->post("/studies/{$this->study->id}/diagnoses", self::diagnostico('Dx del técnico'))
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('study_diagnoses', ['cie_title' => 'Dx del técnico']);

        // Resultado externo de laboratorio: lo carga admisión desde la Lista de Trabajo.
        $respuesta = $this->actingAs($this->puesto('admision', UserRole::RECEPCION))
            ->post("/lab-items/{$this->ids['lab_item']}/result", [
                'file' => UploadedFile::fake()->create('resultado.pdf', 10, 'application/pdf'),
            ]);
        $this->assertNotSame(403, $respuesta->status());
    }

    // ── A2 · dependencia fuera del procedimiento ─────────────────────────────────────────

    public function test_la_dependencia_no_ve_fotos_ni_impresos_de_su_unidad(): void
    {
        $dependencia = $this->legado(UserRole::DEPENDENCIA);

        $this->actingAs($dependencia)->getJson("/studies/{$this->study->id}/photos")->assertForbidden();
        $this->actingAs($dependencia)->get("/photos/{$this->ids['photo']}/file")->assertForbidden();
        $this->actingAs($dependencia)->get("/studies/{$this->study->id}/print/ficha-identificacion")->assertForbidden();
        $this->actingAs($dependencia)->get("/studies/{$this->study->id}/print/notas-clinicas")->assertForbidden();
    }

    public function test_la_bandeja_de_la_dependencia_no_trae_procedimientos(): void
    {
        $this->study->update(['status' => \App\Enums\StudyStatus::EN_PROCESO, 'study_date' => now()]);

        $this->actingAs($this->legado(UserRole::DEPENDENCIA))
            ->get('/procedimientos')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('studies', 0));

        // Y el mismo procedimiento sí llega a quien opera la unidad.
        $this->actingAs($this->puesto('enfermeria', UserRole::ENFERMERIA))
            ->get('/procedimientos')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('studies', 1));
    }

    public function test_la_dependencia_no_busca_pacientes_por_nombre(): void
    {
        $paciente = Patient::findOrFail($this->study->patient_id);
        $q = substr($paciente->paternal_last_name, 0, 4);

        $this->actingAs($this->legado(UserRole::DEPENDENCIA))
            ->getJson('/interpretations/patients/search?q='.urlencode($q))
            ->assertOk()->assertExactJson([]);

        $this->actingAs($this->puesto('admision', UserRole::RECEPCION))
            ->getJson('/patients/autocomplete?q='.urlencode($q))
            ->assertOk()->assertJsonFragment(['id' => $paciente->id]);
    }

    public function test_quien_opera_la_unidad_sigue_viendo_fotos_e_impresos(): void
    {
        $medico = $this->puesto('medico', UserRole::MEDICO);
        $this->study->update(['radiologist_id' => $medico->id]);

        $this->actingAs($medico)->getJson("/studies/{$this->study->id}/photos")->assertOk();
        $this->actingAs($this->puesto('enfermeria', UserRole::ENFERMERIA))
            ->get("/studies/{$this->study->id}/print/ficha-identificacion")->assertOk();
    }

    // ── M3 · autoría de las notas (NOM-004) ──────────────────────────────────────────────

    private function nota(User $autor, bool $finalizada = false, string $type = 'ingreso'): ClinicalNote
    {
        return ClinicalNote::create([
            'patient_id' => $this->study->patient_id, 'study_id' => $this->study->id, 'user_id' => $autor->id,
            'type' => $type, 'content' => 'Texto original del autor', 'note_group' => (string) Str::uuid(),
            'is_current' => true, 'version' => 1,
            'finalized_at' => $finalizada ? now() : null, 'approved_by' => $finalizada ? $autor->id : null,
        ]);
    }

    /** Dos médicos de la misma unidad que alcanzan el mismo procedimiento. */
    private function dosMedicos(): array
    {
        return [$this->puesto('medico', UserRole::CIRUJANO), $this->puesto('medico', UserRole::ANESTESIOLOGO)];
    }

    public function test_un_medico_no_reescribe_el_borrador_de_otro_desde_el_expediente(): void
    {
        [$autor, $otro] = $this->dosMedicos();
        $nota = $this->nota($autor);

        $this->actingAs($otro)
            ->postJson("/patients/{$this->study->patient_id}/notes", ['type' => 'ingreso', 'content' => 'Reescrita por otro', 'note_id' => $nota->id])
            ->assertForbidden();

        $nota->refresh();
        $this->assertSame('Texto original del autor', $nota->content);
        $this->assertSame($autor->id, (int) $nota->user_id);
    }

    public function test_un_medico_no_reescribe_ni_versiona_la_nota_de_otro_desde_procedimientos(): void
    {
        [$autor, $otro] = $this->dosMedicos();
        $borrador = $this->nota($autor);
        $finalizada = $this->nota($autor, finalizada: true, type: 'egreso');

        $this->actingAs($otro)
            ->postJson("/studies/{$this->study->id}/clinical-note", ['type' => 'ingreso', 'content' => 'x', 'structured' => ['padecimiento_actual' => 'Reescrita'], 'note_id' => $borrador->id])
            ->assertForbidden();
        $this->actingAs($otro)
            ->postJson("/studies/{$this->study->id}/clinical-note", ['type' => 'egreso', 'structured' => ['resumen_evolucion' => 'Versión ajena'], 'note_id' => $finalizada->id])
            ->assertForbidden();

        $this->assertSame('Texto original del autor', $borrador->fresh()->content);
        $this->assertTrue((bool) $finalizada->fresh()->is_current);
        $this->assertSame(2, ClinicalNote::count());
    }

    public function test_un_medico_no_finaliza_el_borrador_de_otro(): void
    {
        [$autor, $otro] = $this->dosMedicos();
        $nota = $this->nota($autor);

        $this->actingAs($otro)->postJson("/clinical-notes/{$nota->id}/finalize")->assertForbidden();

        $this->assertNull($nota->fresh()->finalized_at);
        $this->assertNull($nota->fresh()->approved_by);
    }

    public function test_el_autor_sigue_editando_finalizando_y_versionando_lo_suyo_y_el_otro_agrega_su_nota(): void
    {
        [$autor, $otro] = $this->dosMedicos();
        $nota = $this->nota($autor, type: 'evolucion');

        $this->actingAs($autor)
            ->post("/patients/{$this->study->patient_id}/notes", ['type' => 'evolucion', 'content' => 'Corregida por su autor', 'note_id' => $nota->id])
            ->assertSessionHasNoErrors();
        $this->assertSame('Corregida por su autor', $nota->fresh()->content);

        $this->actingAs($autor)->post("/clinical-notes/{$nota->id}/finalize")->assertSessionHasNoErrors();
        $this->assertNotNull($nota->fresh()->finalized_at);

        $this->actingAs($autor)
            ->post("/studies/{$this->study->id}/clinical-note", ['type' => 'evolucion', 'structured' => ['evolucion' => 'Versión 2 del autor'], 'note_id' => $nota->id])
            ->assertSessionHasNoErrors();
        $this->assertSame(2, (int) ClinicalNote::where('note_group', $nota->note_group)->where('is_current', true)->value('version'));

        $this->actingAs($otro)
            ->post("/studies/{$this->study->id}/clinical-note", ['type' => 'evolucion', 'structured' => ['evolucion' => 'Evolución del otro médico']])
            ->assertSessionHasNoErrors();
        $this->assertSame(1, ClinicalNote::where('user_id', $otro->id)->count());
    }

    // ── M7 · dar de alta no es editar ────────────────────────────────────────────────────

    private function fichaPaciente(array $extra = []): array
    {
        return $extra + [
            'first_name' => 'Ficticia', 'paternal_last_name' => 'Prueba', 'gender' => 'F',
            'birth_date' => '1990-01-01', 'state' => 'CHIHUAHUA', 'municipality' => 'CHIHUAHUA',
            'phone_primary' => '6140000000',
        ];
    }

    public function test_quien_solo_da_de_alta_no_edita_un_expediente_existente(): void
    {
        $paciente = Patient::findOrFail($this->study->patient_id);
        $nombre = $paciente->first_name;

        // El capturista sin perfil tiene `crear` en Pacientes (solo agregar), no `editar`.
        $this->actingAs($this->legado(UserRole::CAPTURISTA))
            ->postJson('/patients', $this->fichaPaciente(['id' => $paciente->id, 'first_name' => 'Cambiado']))
            ->assertForbidden();
        $this->assertSame($nombre, $paciente->fresh()->first_name);
    }

    public function test_admision_sigue_editando_y_el_capturista_sigue_dando_de_alta(): void
    {
        $paciente = Patient::findOrFail($this->study->patient_id);

        $this->actingAs($this->puesto('admision', UserRole::RECEPCION))
            ->post('/patients', $this->fichaPaciente(['id' => $paciente->id, 'first_name' => 'Corregida']))
            ->assertSessionHasNoErrors();
        $this->assertSame('Corregida', $paciente->fresh()->first_name);

        $this->actingAs($this->legado(UserRole::CAPTURISTA))
            ->post('/patients', $this->fichaPaciente(['first_name' => 'Nueva', 'phone_primary' => '6141111111']))
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('patients', ['first_name' => 'Nueva', 'phone_primary' => '6141111111']);
    }

    // ── B6 · alta rápida, escaneo y dictado ──────────────────────────────────────────────

    private function altaRapida(): array
    {
        // `birth_date` va siempre: la columna es NOT NULL y sin ella el alta rápida da 500
        // (defecto previo, fuera de este encargo; ver informe).
        return ['first_name' => 'Rápida', 'paternal_last_name' => 'Ficticia', 'phone_primary' => '6142222222', 'birth_date' => '1985-05-05'];
    }

    public function test_alta_rapida_cerrada_a_quien_no_registra_pacientes(): void
    {
        foreach ([$this->legado(UserRole::DEPENDENCIA), $this->puesto('enfermeria', UserRole::ENFERMERIA)] as $u) {
            $this->actingAs($u)->postJson('/patients/quick', $this->altaRapida())->assertForbidden();
        }
        $this->assertDatabaseMissing('patients', ['first_name' => 'Rápida']);
    }

    public function test_alta_rapida_sigue_abierta_a_quien_agenda_o_recibe(): void
    {
        $puestos = [
            'admisión' => $this->puesto('admision', UserRole::RECEPCION),
            'enfermera quirúrgica (agenda)' => $this->puesto('enfermera-quirurgica', UserRole::ENFERMERIA),
            'médico (consulta externa)' => $this->puesto('medico', UserRole::MEDICO),
            'almacén (pacientes)' => $this->puesto('almacen', UserRole::TECNICO),
            'técnico por rol' => $this->legado(UserRole::TECNICO),
            'administrador' => $this->puesto('admin', UserRole::ADMIN),
        ];
        foreach ($puestos as $quien => $u) {
            $this->actingAs($u)->postJson('/patients/quick', $this->altaRapida())
                ->assertCreated();
        }
        $this->assertSame(count($puestos), Patient::where('first_name', 'Rápida')->count());
    }

    public function test_escaneo_de_identificacion_solo_para_quien_registra_pacientes(): void
    {
        $this->mock(AiCreditService::class, fn ($m) => $m->shouldReceive('hasBalance')->andReturn(true));
        $this->mock(\App\Domain\Ai\Services\PatientIdExtractorService::class,
            fn ($m) => $m->shouldReceive('extract')->andReturn(['first_name' => 'Ficticia']));
        $foto = fn () => ['image' => UploadedFile::fake()->image('ine.jpg')];

        $this->actingAs($this->legado(UserRole::DEPENDENCIA))->post('/patients/scan-id', $foto())->assertForbidden();
        $this->actingAs($this->puesto('enfermeria', UserRole::ENFERMERIA))->post('/patients/scan-id', $foto())->assertForbidden();
        $this->actingAs($this->puesto('admision', UserRole::RECEPCION))->post('/patients/scan-id', $foto())->assertOk();
    }

    public function test_dictado_solo_para_quien_captura_en_una_pantalla_con_dictado(): void
    {
        $this->mock(AiCreditService::class, fn ($m) => $m->shouldReceive('hasBalance')->andReturn(true));
        $this->mock(FormDictationService::class, fn ($m) => $m->shouldReceive('dictateForm')->andReturn(['transcript' => 'x', 'fields' => []]));
        $dictado = fn () => [
            'audio' => UploadedFile::fake()->create('dictado.webm', 10, 'audio/webm'),
            'fields' => [['key' => 'nota', 'label' => 'Nota']],
        ];

        $this->actingAs($this->legado(UserRole::DEPENDENCIA))->post('/ai/dictate-form', $dictado())->assertForbidden();

        foreach ([
            $this->puesto('medico', UserRole::MEDICO),
            $this->puesto('enfermeria', UserRole::ENFERMERIA),
            $this->puesto('admision', UserRole::RECEPCION),
            $this->legado(UserRole::TECNICO),
            $this->legado(UserRole::CAPTURISTA), // captura resultados y llegadas a Urgencias
        ] as $u) {
            $this->actingAs($u)->post('/ai/dictate-form', $dictado())->assertOk();
        }
    }

    // ── B8 · hoja de enfermería vacía ────────────────────────────────────────────────────

    public function test_hoja_de_enfermeria_vacia_es_un_422_y_no_un_500(): void
    {
        $this->actingAs($this->puesto('enfermeria', UserRole::ENFERMERIA))
            ->post("/studies/{$this->study->id}/nursing", [])
            ->assertSessionHasErrors('shift');
        $this->assertDatabaseMissing('nursing_records', ['study_id' => $this->study->id]);
    }

    // ── B3 · Configuración con el permiso del perfil ─────────────────────────────────────

    public function test_configuracion_obedece_el_perfil_y_no_el_rol(): void
    {
        // Sembrada como administrador y movida a Admisión: ya no administra.
        $movida = $this->puesto('admision', UserRole::ADMIN);
        $this->actingAs($movida)->putJson('/configuracion/procedimientos', [])->assertForbidden();
        $this->actingAs($movida)->postJson('/configuracion/cumplimiento', [])->assertForbidden();
        $this->actingAs($movida)->postJson('/configuracion/dashboard-defaults', ['role' => 1, 'widgets' => []])->assertForbidden();

        // Rol de recepción con perfil Administrador: administra.
        $admin = $this->puesto('admin', UserRole::RECEPCION);
        $this->assertNotSame(403, $this->actingAs($admin)->putJson('/configuracion/procedimientos', [])->status());

        // Un perfil administrador DESACTIVADO no administra.
        AccessProfile::whereKey($this->perfil('admin'))->update(['active' => false]);
        \App\Support\ViewAccess::flush();
        $this->assertFalse($admin->fresh()->can('es-admin'));
    }

    // ── auxiliares ───────────────────────────────────────────────────────────────────────

    private static function diagnostico(string $titulo): array
    {
        return ['cie_title' => $titulo, 'kind' => array_key_first(\App\Models\StudyDiagnosis::KINDS)];
    }

    private function crearCirugia(): Surgery
    {
        return Surgery::create([
            'study_id' => $this->study->id, 'branch_id' => $this->unidad->id, 'patient_id' => $this->study->patient_id,
            'scheduled_start' => now()->subHour(), 'status' => 'confirmada', 'priority' => 'electiva',
        ]);
    }
}
