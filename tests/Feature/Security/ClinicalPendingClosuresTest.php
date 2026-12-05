<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\AccessProfile;
use App\Models\Appointment;
use App\Models\AppointmentType;
use App\Models\Branch;
use App\Models\ConsultingRoom;
use App\Models\Patient;
use App\Models\PatientAllergy;
use App\Models\Prescription;
use App\Models\Setting;
use App\Models\Study;
use App\Models\SurgicalNote;
use App\Models\User;
use Database\Seeders\AccessProfileSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Revisión de seguridad 2026-11-25: pendientes que dejó la revisión de permisos clínicos.
 *
 *  · Recetas y nota quirúrgica: un médico reescribía o finalizaba el borrador de otro
 *    (misma regla de autoría que las notas, `ClinicalNote::isAuthoredBy`).
 *  · Alergias, antecedentes y archivos del expediente se escribían sin `can:editar`, y el
 *    archivo aceptaba el procedimiento de OTRO paciente.
 *  · El estatus de una cita de Agendas lo cambiaba (cancelaba) cualquiera que viera la agenda.
 *  · Consultorios y tipos de cita los editaba cualquiera con acceso a Consulta Externa.
 *  · El alta rápida sin fecha de nacimiento daba 500.
 *  · Pasar una cita a consulta creaba el episodio sin médico responsable: el médico no lo veía.
 *  · `/resultados/pdf/{id}` preguntaba `viewResults` y StudyPolicy no lo tenía (403 siempre).
 *
 * Bloqueo: 403/422 y nada cambia. «Sigue trabajando»: perfiles de fábrica y Técnico por rol.
 * Datos ficticios.
 */
class ClinicalPendingClosuresTest extends TestCase
{
    use RefreshDatabase;

    private Branch $unidad;

    private Branch $otraUnidad;

    private Study $study;

    protected function setUp(): void
    {
        parent::setUp();
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setAccessible(true);
        $prop->setValue(null, null);

        Setting::set('expediente_qx_enabled', true);
        Setting::set('quirofano_enabled', true);
        $this->seed(AccessProfileSeeder::class);

        $this->unidad = Branch::factory()->create();
        $this->otraUnidad = Branch::factory()->create();
        $this->study = Study::factory()->create(['branch_id' => $this->unidad->id]);
    }

    private function puesto(string $slug, UserRole $role, ?Branch $unidad = null): User
    {
        return User::factory()->create([
            'role' => $role, 'active' => true, 'branch_id' => ($unidad ?? $this->unidad)->id,
            'access_profile_id' => AccessProfile::where('slug', $slug)->value('id'),
        ]);
    }

    private function legado(UserRole $role, ?Branch $unidad = null): User
    {
        return User::factory()->create([
            'role' => $role, 'active' => true, 'branch_id' => ($unidad ?? $this->unidad)->id, 'access_profile_id' => null,
        ]);
    }

    /** Dos médicos de la misma unidad que alcanzan el mismo procedimiento (roles sin «solo mis asignados»). */
    private function dosMedicos(): array
    {
        return [$this->puesto('medico', UserRole::CIRUJANO), $this->puesto('medico', UserRole::ANESTESIOLOGO)];
    }

    // ── Recetas ─────────────────────────────────────────────────────────────────────────

    private function receta(User $autor, bool $finalizada = false): Prescription
    {
        return Prescription::create([
            'patient_id' => $this->study->patient_id, 'study_id' => $this->study->id, 'user_id' => $autor->id,
            'items' => [['medication' => 'Paracetamol 500 mg (ficticio)']], 'note_group' => 1, 'version' => 1,
            'is_current' => true, 'finalized_at' => $finalizada ? now() : null, 'approved_by' => $finalizada ? $autor->id : null,
        ]);
    }

    private function cuerpoReceta(array $extra = []): array
    {
        return $extra + ['items' => [['medication' => 'Medicamento reescrito (ficticio)']], 'indications' => 'Ajena'];
    }

    public function test_un_medico_no_reescribe_finaliza_ni_versiona_la_receta_de_otro(): void
    {
        [$autor, $otro] = $this->dosMedicos();
        $borrador = $this->receta($autor);

        $this->actingAs($otro)->putJson("/studies/{$this->study->id}/prescription", $this->cuerpoReceta(['prescription_id' => $borrador->id]))
            ->assertForbidden();
        $this->actingAs($otro)->putJson("/studies/{$this->study->id}/prescription", $this->cuerpoReceta(['prescription_id' => $borrador->id, 'finalize' => true]))
            ->assertForbidden();

        $borrador->refresh();
        $this->assertSame($autor->id, (int) $borrador->user_id);
        $this->assertNull($borrador->finalized_at);
        $this->assertSame('Paracetamol 500 mg (ficticio)', $borrador->items[0]['medication']);

        $borrador->delete();
        $finalizada = $this->receta($autor, finalizada: true);
        $this->actingAs($otro)->putJson("/studies/{$this->study->id}/prescription", $this->cuerpoReceta(['prescription_id' => $finalizada->id]))
            ->assertForbidden();
        $this->assertTrue((bool) $finalizada->fresh()->is_current);
        $this->assertSame(1, Prescription::count());
    }

    public function test_el_autor_sigue_con_su_receta_y_el_otro_hace_la_suya(): void
    {
        [$autor, $otro] = $this->dosMedicos();
        $borrador = $this->receta($autor);

        $this->actingAs($autor)->put("/studies/{$this->study->id}/prescription", $this->cuerpoReceta(['prescription_id' => $borrador->id, 'finalize' => true]))
            ->assertSessionHasNoErrors();
        $this->assertNotNull($borrador->fresh()->finalized_at);

        $this->actingAs($otro)->put("/studies/{$this->study->id}/prescription", $this->cuerpoReceta())->assertSessionHasNoErrors();
        $this->assertSame(1, Prescription::where('user_id', $otro->id)->count());
    }

    // ── Nota quirúrgica ─────────────────────────────────────────────────────────────────

    public function test_un_medico_no_reescribe_ni_finaliza_la_nota_quirurgica_que_empezo_otro(): void
    {
        [$autor, $otro] = $this->dosMedicos();
        $nota = SurgicalNote::create(['study_id' => $this->study->id, 'created_by' => $autor->id, 'findings' => 'Hallazgos del autor']);

        $this->actingAs($otro)->putJson("/studies/{$this->study->id}/surgical-note", ['findings' => 'Reescritos', 'finalize' => true])
            ->assertForbidden();

        $nota->refresh();
        $this->assertSame('Hallazgos del autor', $nota->findings);
        $this->assertNull($nota->finalized_at);
        $this->assertNull($nota->approved_by);
    }

    public function test_el_autor_finaliza_su_nota_quirurgica_y_una_nota_sin_autor_se_puede_empezar(): void
    {
        [$autor] = $this->dosMedicos();
        $this->actingAs($autor)->put("/studies/{$this->study->id}/surgical-note", ['findings' => 'Míos'])->assertSessionHasNoErrors();
        $this->actingAs($autor)->put("/studies/{$this->study->id}/surgical-note", ['findings' => 'Míos, finales', 'finalize' => true])
            ->assertSessionHasNoErrors();
        $nota = SurgicalNote::where('study_id', $this->study->id)->sole();
        $this->assertSame($autor->id, (int) $nota->created_by);
        $this->assertNotNull($nota->finalized_at);

        // Nota heredada sin autor (anterior a la columna): no hay a quién proteger.
        $otroEstudio = Study::factory()->create(['branch_id' => $this->unidad->id]);
        SurgicalNote::create(['study_id' => $otroEstudio->id, 'created_by' => null]);
        $this->actingAs($autor)->put("/studies/{$otroEstudio->id}/surgical-note", ['findings' => 'Completada'])->assertSessionHasNoErrors();
    }

    // ── Alergias, antecedentes y archivos del expediente ────────────────────────────────

    public function test_quien_no_edita_ya_no_escribe_alergias_antecedentes_ni_archivos(): void
    {
        $p = $this->study->patient_id;
        foreach ([$this->legado(UserRole::CAPTURISTA), $this->legado(UserRole::DEPENDENCIA)] as $u) {
            $this->actingAs($u)->postJson("/patients/{$p}/allergies", ['substance' => 'Penicilina (ficticia)'])->assertForbidden();
            $this->actingAs($u)->postJson("/patients/{$p}/antecedents", ['type' => array_key_first(\App\Models\PatientAntecedent::TYPES), 'description' => 'x'])->assertForbidden();
            $this->actingAs($u)->postJson("/patients/{$p}/files", ['kind' => array_key_first(\App\Models\ClinicalFile::KINDS), 'title' => 'x', 'file' => UploadedFile::fake()->create('x.pdf', 10, 'application/pdf')])->assertForbidden();
        }
        $this->assertSame(0, PatientAllergy::count());
        $this->assertDatabaseCount('patient_antecedents', 0);
        $this->assertDatabaseCount('clinical_files', 0);
    }

    public function test_un_archivo_no_se_cuelga_del_procedimiento_de_otro_paciente(): void
    {
        Storage::fake(config('filesystems.uploads_disk'));
        $ajeno = Study::factory()->create(['branch_id' => $this->unidad->id]);
        $admision = $this->puesto('admision', UserRole::RECEPCION);

        $this->actingAs($admision)->post("/patients/{$this->study->patient_id}/files", [
            'kind' => array_key_first(\App\Models\ClinicalFile::KINDS), 'title' => 'Estudio externo (ficticio)',
            'study_id' => $ajeno->id, 'file' => UploadedFile::fake()->create('x.pdf', 10, 'application/pdf'),
        ])->assertSessionHasErrors('study_id');
        $this->assertDatabaseCount('clinical_files', 0);

        $this->actingAs($admision)->post("/patients/{$this->study->patient_id}/files", [
            'kind' => array_key_first(\App\Models\ClinicalFile::KINDS), 'title' => 'Estudio externo (ficticio)',
            'study_id' => $this->study->id, 'file' => UploadedFile::fake()->create('x.pdf', 10, 'application/pdf'),
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('clinical_files', 1);
    }

    public function test_los_puestos_clinicos_siguen_registrando_alergias(): void
    {
        $p = $this->study->patient_id;
        $puestos = [
            $this->puesto('admin', UserRole::ADMIN), $this->puesto('admision', UserRole::RECEPCION),
            $this->puesto('enfermeria', UserRole::ENFERMERIA), $this->puesto('enfermera-quirurgica', UserRole::ENFERMERIA),
            $this->puesto('jefa-enfermeria', UserRole::ENFERMERIA), $this->puesto('almacen', UserRole::TECNICO),
            $this->legado(UserRole::TECNICO),
        ];
        foreach ($puestos as $u) {
            $this->actingAs($u)->post("/patients/{$p}/allergies", ['substance' => 'Látex (ficticio)'])->assertSessionHasNoErrors();
        }
        $this->assertSame(count($puestos), PatientAllergy::count());
    }

    // ── Estatus de citas de Agendas ─────────────────────────────────────────────────────

    private function citaAgenda(?Branch $unidad = null): Appointment
    {
        $unidad ??= $this->unidad;
        $consultorio = ConsultingRoom::create(['name' => 'Consultorio '.uniqid(), 'branch_id' => $unidad->id, 'active' => true]);

        return Appointment::create([
            'branch_id' => $unidad->id, 'patient_id' => $this->study->patient_id, 'consulting_room_id' => $consultorio->id,
            'status' => 'programada', 'starts_at' => now()->addDay()->setTime(10, 0), 'ends_at' => now()->addDay()->setTime(10, 30),
            'scheduled_at' => now()->addDay()->setTime(10, 0), 'duration_min' => 30,
        ]);
    }

    public function test_quien_solo_mira_la_agenda_ya_no_cancela_citas_ni_las_de_otra_unidad(): void
    {
        $cita = $this->citaAgenda();
        foreach ([$this->puesto('medico', UserRole::MEDICO), $this->puesto('enfermeria', UserRole::ENFERMERIA), $this->puesto('almacen', UserRole::TECNICO)] as $u) {
            $this->actingAs($u)->postJson("/agendas/citas/{$cita->id}/estatus", ['status' => 'cancelada', 'cancellation_reason' => 'ajena'])
                ->assertForbidden();
        }
        $ajena = $this->citaAgenda($this->otraUnidad);
        $this->actingAs($this->puesto('admision', UserRole::RECEPCION))
            ->postJson("/agendas/citas/{$ajena->id}/estatus", ['status' => 'cancelada', 'cancellation_reason' => 'ajena'])->assertForbidden();

        $this->assertSame('programada', $cita->fresh()->status);
        $this->assertSame('programada', $ajena->fresh()->status);
    }

    public function test_quien_gestiona_la_agenda_sigue_cambiando_el_estatus(): void
    {
        $puestos = [
            $this->puesto('admin', UserRole::ADMIN), $this->puesto('admision', UserRole::RECEPCION),
            $this->puesto('enfermera-quirurgica', UserRole::ENFERMERIA), $this->puesto('jefa-enfermeria', UserRole::ENFERMERIA),
            $this->legado(UserRole::TECNICO),
        ];
        foreach ($puestos as $u) {
            $cita = $this->citaAgenda();
            $this->actingAs($u)->post("/agendas/citas/{$cita->id}/estatus", ['status' => 'confirmada'])->assertSessionHasNoErrors();
            $this->assertSame('confirmada', $cita->fresh()->status);
        }
    }

    // ── Catálogos de Consulta Externa ───────────────────────────────────────────────────

    public function test_medico_y_admision_ya_no_editan_consultorios_ni_tipos_de_cita(): void
    {
        $consultorio = ConsultingRoom::create(['name' => 'Consultorio original', 'branch_id' => $this->unidad->id, 'active' => true]);
        $tipo = AppointmentType::create(['name' => 'Tipo original', 'duration_min' => 30, 'active' => true]);

        foreach ([$this->puesto('medico', UserRole::MEDICO), $this->puesto('admision', UserRole::RECEPCION)] as $u) {
            $this->actingAs($u)->postJson('/consulta-externa/consultorios', ['name' => 'Nuevo ajeno', 'active' => true])->assertForbidden();
            $this->actingAs($u)->putJson("/consulta-externa/consultorios/{$consultorio->id}", ['name' => 'Renombrado', 'active' => false])->assertForbidden();
            $this->actingAs($u)->postJson('/consulta-externa/tipos', ['name' => 'Tipo ajeno', 'duration_min' => 15])->assertForbidden();
            $this->actingAs($u)->putJson("/consulta-externa/tipos/{$tipo->id}", ['name' => 'Renombrado', 'duration_min' => 5])->assertForbidden();
        }
        $this->assertSame('Consultorio original', $consultorio->fresh()->name);
        $this->assertSame('Tipo original', $tipo->fresh()->name);
        $this->assertDatabaseMissing('consulting_rooms', ['name' => 'Nuevo ajeno']);

        $this->actingAs($this->puesto('admin', UserRole::ADMIN))
            ->post('/consulta-externa/tipos', ['name' => 'Tipo del administrador', 'duration_min' => 20])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('appointment_types', ['name' => 'Tipo del administrador']);
    }

    // ── Alta rápida sin fecha de nacimiento ─────────────────────────────────────────────

    public function test_alta_rapida_sin_fecha_de_nacimiento_es_un_422_y_no_un_500(): void
    {
        $this->actingAs($this->puesto('admision', UserRole::RECEPCION))
            ->postJson('/patients/quick', ['first_name' => 'Sin', 'paternal_last_name' => 'Fecha', 'phone_primary' => '6140000000'])
            ->assertUnprocessable()->assertJsonValidationErrors('birth_date')
            ->assertJsonPath('message', 'Escriba la fecha de nacimiento del paciente.');
        $this->assertDatabaseMissing('patients', ['first_name' => 'Sin']);
    }

    // ── Pasar a consulta: médico responsable ────────────────────────────────────────────

    private function citaConsulta(?User $atiende): Appointment
    {
        $consultorio = ConsultingRoom::create(['name' => 'Consultorio '.uniqid(), 'branch_id' => $this->unidad->id, 'active' => true]);
        $tipo = AppointmentType::firstOrCreate(['name' => 'Primera vez'], ['duration_min' => 30]);

        return Appointment::create([
            'branch_id' => $this->unidad->id, 'patient_id' => $this->study->patient_id, 'consulting_room_id' => $consultorio->id,
            'appointment_type_id' => $tipo->id, 'attending_id' => $atiende?->id, 'status' => 'espera',
            'scheduled_at' => now()->setTime(10, 0), 'starts_at' => now()->setTime(10, 0), 'ends_at' => now()->setTime(10, 30), 'duration_min' => 30,
        ]);
    }

    public function test_el_episodio_de_consulta_nace_con_su_medico_y_el_medico_lo_ve(): void
    {
        $medico = $this->puesto('medico', UserRole::MEDICO);

        // Lo pasa la recepción, la cita trae médico tratante.
        $cita = $this->citaConsulta($medico);
        $this->actingAs($this->puesto('admision', UserRole::RECEPCION))
            ->post("/citas/{$cita->id}/accion", ['action' => 'iniciar'])->assertSessionHasNoErrors();
        $episodio = Study::findOrFail($cita->fresh()->study_id);
        $this->assertSame($medico->id, (int) $episodio->radiologist_id);
        $this->assertTrue($medico->can('view', $episodio));

        // Lo pasa el médico y la cita no traía médico: responde quien la pasa.
        $libre = $this->citaConsulta(null);
        $this->actingAs($medico)->post("/citas/{$libre->id}/accion", ['action' => 'iniciar'])->assertSessionHasNoErrors();
        $this->assertSame($medico->id, (int) Study::findOrFail($libre->fresh()->study_id)->radiologist_id);
    }

    // ── Portal: viewResults ─────────────────────────────────────────────────────────────

    public function test_el_pdf_del_portal_ya_no_niega_siempre_al_personal_y_sigue_cerrado_fuera_de_alcance(): void
    {
        // Sin interpretación aprobada el PDF responde 404: lo que importa es que YA NO es el 403
        // de «no autorizado» para quien alcanza el procedimiento.
        $this->actingAs($this->puesto('admin', UserRole::ADMIN))->get("/resultados/pdf/{$this->study->id}")->assertNotFound();
        $this->actingAs($this->puesto('admision', UserRole::RECEPCION))->get("/resultados/pdf/{$this->study->id}")->assertNotFound();

        $this->actingAs($this->puesto('admision', UserRole::RECEPCION, $this->otraUnidad))->get("/resultados/pdf/{$this->study->id}")->assertForbidden();
        $this->actingAs($this->legado(UserRole::DEPENDENCIA))->get("/resultados/pdf/{$this->study->id}")->assertForbidden();
        $this->actingAs($this->puesto('medico', UserRole::MEDICO))->get("/resultados/pdf/{$this->study->id}")->assertForbidden();
    }
}
