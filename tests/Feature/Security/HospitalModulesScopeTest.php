<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\AccessProfile;
use App\Models\Anesthesiologist;
use App\Models\Appointment;
use App\Models\AppointmentType;
use App\Models\Branch;
use App\Models\ConsultingRoom;
use App\Models\DietOrder;
use App\Models\DietType;
use App\Models\EmergencyVisit;
use App\Models\Interconsultation;
use App\Models\Setting;
use App\Models\Study;
use App\Models\Surgeon;
use App\Models\Surgery;
use App\Models\TransfusionRequest;
use App\Models\User;
use Database\Seeders\AccessProfileSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Revisión de seguridad 2026-11-23 (segunda tanda), alcance de los módulos hospitalarios.
 *
 *  · M1  AgendaQX: confirmar, marcar tiempos y cambiar el estatus lo hace el equipo de ESA
 *        cirugía o quien gestiona la agenda; antes, cualquiera que viera la agenda (un médico
 *        cancelaba la cirugía de otro).
 *  · M8  Urgencias, Consulta Externa, Interconsultas, Banco de Sangre y Dietas: listados y
 *        acceso por número acotados a la unidad (y, para el médico de planta, a lo suyo),
 *        con el mismo criterio que `StudyPolicy` y `User::scopedBranch()`.
 *
 * Los casos de bloqueo responden 403 o no aparecen en la lista; sin el cambio, la petición
 * llegaba y el registro aparecía. Los de «sigue trabajando» usan los perfiles de fábrica.
 * Datos ficticios.
 */
class HospitalModulesScopeTest extends TestCase
{
    use RefreshDatabase;

    private Branch $unidad;

    private Branch $otraUnidad;

    private Study $study;

    protected function setUp(): void
    {
        parent::setUp();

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

    // ── M1 · AgendaQX ────────────────────────────────────────────────────────────────────

    private function cirugia(array $extra = []): Surgery
    {
        return Surgery::create($extra + [
            'study_id' => $this->study->id, 'branch_id' => $this->unidad->id, 'patient_id' => $this->study->patient_id,
            'scheduled_start' => now()->subHour(), 'status' => 'por_confirmar', 'priority' => 'electiva',
        ]);
    }

    public function test_un_medico_ajeno_a_la_cirugia_ya_no_la_cancela_confirma_ni_marca(): void
    {
        $cirugia = $this->cirugia();
        $ajeno = $this->puesto('medico', UserRole::MEDICO);

        $this->actingAs($ajeno)
            ->postJson("/agenda-qx/surgeries/{$cirugia->id}/status", ['status' => 'cancelada', 'cancellation_reason' => 'medico: ajeno'])
            ->assertForbidden();
        $this->actingAs($ajeno)
            ->postJson("/agenda-qx/surgeries/{$cirugia->id}/confirm", ['fasting_confirmed' => true, 'patient_arrived' => true])
            ->assertForbidden();
        $this->actingAs($ajeno)
            ->postJson("/agenda-qx/surgeries/{$cirugia->id}/times", ['mark' => 'entered_room'])
            ->assertForbidden();

        $cirugia->refresh();
        $this->assertSame('por_confirmar', $cirugia->status);
        $this->assertNull($cirugia->confirmed_at);
        $this->assertNull($cirugia->entered_room_at);
    }

    public function test_un_medico_sin_perfil_tampoco_opera_la_cirugia_ajena_pero_si_la_suya(): void
    {
        // Camino por rol: la línea base de `editar` le daba la agenda entera a cualquier médico.
        $ajeno = $this->legado(UserRole::MEDICO);
        $cirujano = $this->legado(UserRole::CIRUJANO);
        $cirugia = $this->cirugia([
            'surgeon_id' => Surgeon::create(['name' => 'Dr. Ficticio', 'user_id' => $cirujano->id, 'active' => true])->id,
        ]);

        $this->actingAs($ajeno)
            ->postJson("/agenda-qx/surgeries/{$cirugia->id}/status", ['status' => 'cancelada', 'cancellation_reason' => 'medico: ajeno'])
            ->assertForbidden();
        $this->actingAs($cirujano)
            ->post("/agenda-qx/surgeries/{$cirugia->id}/status", ['status' => 'finalizada'])
            ->assertSessionHasNoErrors();
        $this->assertSame('finalizada', $cirugia->fresh()->status);
    }

    public function test_enfermeria_de_piso_y_almacen_miran_la_agenda_pero_no_operan_cirugias(): void
    {
        $cirugia = $this->cirugia();

        foreach ([$this->puesto('enfermeria', UserRole::ENFERMERIA), $this->puesto('almacen', UserRole::TECNICO)] as $u) {
            $this->actingAs($u)
                ->postJson("/agenda-qx/surgeries/{$cirugia->id}/status", ['status' => 'finalizada'])
                ->assertForbidden();
        }
        $this->assertSame('por_confirmar', $cirugia->fresh()->status);
    }

    public function test_el_equipo_de_la_cirugia_sigue_operandola(): void
    {
        $cirujano = $this->puesto('medico', UserRole::MEDICO);
        $anestesiologo = $this->puesto('medico', UserRole::ANESTESIOLOGO);
        $cirugia = $this->cirugia([
            'surgeon_id' => Surgeon::create(['name' => 'Dr. Ficticio', 'user_id' => $cirujano->id, 'active' => true])->id,
            'anesthesiologist_id' => Anesthesiologist::create(['name' => 'Dra. Ficticia', 'user_id' => $anestesiologo->id, 'active' => true])->id,
        ]);

        $this->actingAs($anestesiologo)
            ->post("/agenda-qx/surgeries/{$cirugia->id}/confirm", ['fasting_confirmed' => true, 'patient_arrived' => true])
            ->assertSessionHasNoErrors();
        $this->assertNotNull($cirugia->fresh()->confirmed_at);

        $this->actingAs($cirujano)
            ->post("/agenda-qx/surgeries/{$cirugia->id}/times", ['mark' => 'entered_room'])
            ->assertSessionHasNoErrors();
        $this->assertNotNull($cirugia->fresh()->entered_room_at);

        $this->actingAs($cirujano)
            ->post("/agenda-qx/surgeries/{$cirugia->id}/status", ['status' => 'finalizada'])
            ->assertSessionHasNoErrors();
        $this->assertSame('finalizada', $cirugia->fresh()->status);

        // El médico responsable del procedimiento (sin estar en el catálogo) también.
        $responsable = $this->puesto('medico', UserRole::MEDICO);
        $this->study->update(['radiologist_id' => $responsable->id]);
        $otra = $this->cirugia();
        $this->actingAs($responsable)
            ->post("/agenda-qx/surgeries/{$otra->id}/status", ['status' => 'finalizada'])
            ->assertSessionHasNoErrors();
        $this->assertSame('finalizada', $otra->fresh()->status);
    }

    public function test_quien_gestiona_la_agenda_sigue_operando_cualquier_cirugia_de_su_unidad(): void
    {
        $gestores = [
            'admisión' => $this->puesto('admision', UserRole::RECEPCION),
            'enfermera quirúrgica' => $this->puesto('enfermera-quirurgica', UserRole::ENFERMERIA),
            'jefa de enfermería' => $this->puesto('jefa-enfermeria', UserRole::ENFERMERIA),
            'técnico por rol' => $this->legado(UserRole::TECNICO),
            'administrador' => $this->puesto('admin', UserRole::ADMIN),
        ];
        foreach ($gestores as $quien => $u) {
            $cirugia = $this->cirugia();
            $this->actingAs($u)
                ->post("/agenda-qx/surgeries/{$cirugia->id}/status", ['status' => 'cancelada', 'cancellation_reason' => 'paciente: no llegó'])
                ->assertSessionHasNoErrors();
            $this->assertSame('cancelada', $cirugia->fresh()->status, "{$quien} gestiona la agenda");
        }
    }

    public function test_el_calendario_dice_a_quien_puede_operar_cada_cirugia(): void
    {
        $cirujano = $this->puesto('medico', UserRole::MEDICO);
        $cirugia = $this->cirugia([
            'surgeon_id' => Surgeon::create(['name' => 'Dr. Ficticio', 'user_id' => $cirujano->id, 'active' => true])->id,
        ]);
        $rango = '?start='.now()->subDay()->toDateString().'&end='.now()->addDay()->toDateString();

        $this->actingAs($cirujano)->getJson('/agenda-qx/events'.$rango)
            ->assertOk()->assertJsonPath('0.id', $cirugia->id)->assertJsonPath('0.extendedProps.canManage', true);
        $this->actingAs($this->puesto('medico', UserRole::MEDICO))->getJson('/agenda-qx/events'.$rango)
            ->assertOk()->assertJsonPath('0.extendedProps.canManage', false);
    }

    // ── M8 · Urgencias ───────────────────────────────────────────────────────────────────

    private function visita(): EmergencyVisit
    {
        return EmergencyVisit::create([
            'patient_id' => $this->study->patient_id, 'branch_id' => $this->unidad->id,
            'arrived_at' => now(), 'chief_complaint' => 'Dolor ficticio', 'status' => 'espera',
        ]);
    }

    public function test_urgencias_de_otra_unidad_no_ven_ni_tocan_la_visita(): void
    {
        $visita = $this->visita();
        $otra = $this->puesto('admision', UserRole::RECEPCION, $this->otraUnidad);

        $this->actingAs($otra)->get('/urgencias')->assertOk()->assertInertia(fn ($p) => $p->has('visits', 0));
        $this->actingAs($otra)->postJson("/urgencias/{$visita->id}/triage", ['triage_level' => 3])->assertForbidden();
        $this->actingAs($otra)->postJson("/urgencias/{$visita->id}/estado", ['status' => 'atencion'])->assertForbidden();
        $this->actingAs($otra)->get("/urgencias/{$visita->id}/print")->assertForbidden();
        $this->assertNull($visita->fresh()->triage_level);
    }

    public function test_urgencias_de_la_unidad_siguen_operando_y_la_llegada_queda_en_su_unidad(): void
    {
        $visita = $this->visita();
        $recepcion = $this->puesto('admision', UserRole::RECEPCION);
        $medico = $this->puesto('medico', UserRole::MEDICO);

        $this->actingAs($recepcion)->get('/urgencias')->assertOk()->assertInertia(fn ($p) => $p->has('visits', 1));
        $this->actingAs($recepcion)->post("/urgencias/{$visita->id}/triage", ['triage_level' => 3])->assertSessionHasNoErrors();
        // El médico de Urgencias toma al siguiente de la fila aunque no sea «suyo».
        $this->actingAs($medico)->post("/urgencias/{$visita->id}/estado", ['status' => 'atencion'])->assertSessionHasNoErrors();
        $this->assertSame('atencion', $visita->fresh()->status);

        $otra = $this->puesto('admision', UserRole::RECEPCION, $this->otraUnidad);
        $this->actingAs($otra)->post('/urgencias', ['patient_id' => $this->study->patient_id, 'chief_complaint' => 'Llegada ficticia'])
            ->assertSessionHasNoErrors();
        $this->assertSame($this->otraUnidad->id, (int) EmergencyVisit::where('chief_complaint', 'Llegada ficticia')->value('branch_id'));
    }

    // ── M8 · Consulta Externa ────────────────────────────────────────────────────────────

    private function cita(?User $atiende, ?Branch $unidad = null): Appointment
    {
        $unidad ??= $this->unidad;
        $consultorio = ConsultingRoom::create(['name' => 'Consultorio '.uniqid(), 'branch_id' => $unidad->id, 'active' => true]);
        $tipo = AppointmentType::firstOrCreate(['name' => 'Primera vez'], ['duration_min' => 30]);

        return Appointment::create([
            'branch_id' => $unidad->id, 'patient_id' => $this->study->patient_id, 'consulting_room_id' => $consultorio->id,
            'appointment_type_id' => $tipo->id, 'attending_id' => $atiende?->id, 'status' => 'programada',
            'scheduled_at' => now()->setTime(10, 0), 'starts_at' => now()->setTime(10, 0), 'ends_at' => now()->setTime(10, 30),
            'duration_min' => 30,
        ]);
    }

    public function test_consulta_externa_de_otra_unidad_y_de_otro_medico_queda_fuera(): void
    {
        $medicoA = $this->puesto('medico', UserRole::MEDICO);
        $cita = $this->cita($medicoA);

        $otra = $this->puesto('admision', UserRole::RECEPCION, $this->otraUnidad);
        $this->actingAs($otra)->get('/consulta-externa')->assertOk()->assertInertia(fn ($p) => $p->has('appointments', 0));
        $this->actingAs($otra)->postJson("/citas/{$cita->id}/accion", ['action' => 'confirmar'])->assertForbidden();
        $this->actingAs($otra)->get("/citas/{$cita->id}/print")->assertForbidden();

        $medicoB = $this->puesto('medico', UserRole::MEDICO);
        $this->actingAs($medicoB)->get('/consulta-externa')->assertOk()->assertInertia(fn ($p) => $p->has('appointments', 0));
        $this->actingAs($medicoB)->postJson("/citas/{$cita->id}/accion", ['action' => 'cancelar'])->assertForbidden();
        $this->assertSame('programada', $cita->fresh()->status);
    }

    public function test_consulta_externa_sigue_para_recepcion_y_para_el_medico_que_atiende(): void
    {
        $medicoA = $this->puesto('medico', UserRole::MEDICO);
        $suya = $this->cita($medicoA);
        $sinMedico = $this->cita(null);

        $this->actingAs($this->puesto('admision', UserRole::RECEPCION))->get('/consulta-externa')
            ->assertOk()->assertInertia(fn ($p) => $p->has('appointments', 2));
        $this->actingAs($medicoA)->get('/consulta-externa')
            ->assertOk()->assertInertia(fn ($p) => $p->has('appointments', 2));
        $this->actingAs($medicoA)->post("/citas/{$suya->id}/accion", ['action' => 'confirmar'])->assertSessionHasNoErrors();
        $this->assertSame('confirmada', $suya->fresh()->status);

        // Una cita nueva queda en la unidad de su consultorio.
        $this->actingAs($this->puesto('admision', UserRole::RECEPCION))->post('/citas', [
            'patient_id' => $this->study->patient_id, 'consulting_room_id' => $sinMedico->consulting_room_id,
            'appointment_type_id' => $sinMedico->appointment_type_id, 'scheduled_at' => now()->setTime(12, 0)->toDateTimeString(),
            'reason' => 'Cita ficticia nueva',
        ])->assertSessionHasNoErrors();
        $this->assertSame($this->unidad->id, (int) Appointment::where('reason', 'Cita ficticia nueva')->value('branch_id'));
    }

    // ── M8 · Interconsultas ──────────────────────────────────────────────────────────────

    private function interconsulta(User $pide, ?User $asignada, string $status = 'en_atencion'): Interconsultation
    {
        return Interconsultation::create([
            'study_id' => $this->study->id, 'patient_id' => $this->study->patient_id, 'specialty' => 'Cardiología',
            'priority' => 'ordinaria', 'status' => $status, 'reason' => 'Motivo ficticio',
            'requested_by' => $pide->id, 'assigned_to' => $asignada?->id, 'requested_at' => now(),
        ]);
    }

    public function test_interconsultas_de_otra_unidad_o_que_atiende_otro_medico_quedan_fuera(): void
    {
        $pide = $this->puesto('medico', UserRole::MEDICO);
        $atiende = $this->puesto('medico', UserRole::MEDICO);
        $ic = $this->interconsulta($pide, $atiende);

        $otraUnidad = $this->puesto('medico', UserRole::CIRUJANO, $this->otraUnidad);
        $this->actingAs($otraUnidad)->get('/interconsultas')->assertOk()->assertInertia(fn ($p) => $p->has('items', 0));
        $this->actingAs($otraUnidad)->get("/interconsultas/{$ic->id}/print")->assertForbidden();

        $tercero = $this->puesto('medico', UserRole::MEDICO);
        $this->actingAs($tercero)->get('/interconsultas')->assertOk()->assertInertia(fn ($p) => $p->has('items', 0));
        $this->actingAs($tercero)->postJson("/interconsultas/{$ic->id}/responder", ['findings' => 'x', 'recommendations' => 'y'])->assertForbidden();
        $this->actingAs($tercero)->postJson("/interconsultas/{$ic->id}/cancelar")->assertForbidden();
        $this->assertSame('en_atencion', $ic->fresh()->status);

        // Pedir interconsulta sobre un procedimiento que no alcanza.
        $this->study->update(['radiologist_id' => $pide->id]);
        $this->actingAs($tercero)->postJson('/interconsultas', [
            'study_id' => $this->study->id, 'specialty' => 'Neurología', 'priority' => 'ordinaria', 'reason' => 'Ajena',
        ])->assertForbidden();
    }

    public function test_interconsultas_siguen_para_quien_pide_quien_atiende_y_la_fila_libre(): void
    {
        $pide = $this->puesto('medico', UserRole::MEDICO);
        $atiende = $this->puesto('medico', UserRole::MEDICO);
        $this->interconsulta($pide, $atiende);
        $libre = $this->interconsulta($pide, null, 'solicitada');

        $this->actingAs($pide)->get('/interconsultas')->assertOk()->assertInertia(fn ($p) => $p->has('items', 2));
        $this->actingAs($atiende)->get('/interconsultas')->assertOk()->assertInertia(fn ($p) => $p->has('items', 2));

        // Un especialista cualquiera de la unidad ve la fila libre y la toma.
        $especialista = $this->puesto('medico', UserRole::MEDICO);
        $this->actingAs($especialista)->get('/interconsultas')->assertOk()
            ->assertInertia(fn ($p) => $p->has('items', 1)->where('items.0.id', $libre->id));
        $this->actingAs($especialista)->post("/interconsultas/{$libre->id}/atender")->assertSessionHasNoErrors();
        $this->assertSame($especialista->id, (int) $libre->fresh()->assigned_to);
    }

    public function test_ver_la_fila_libre_no_es_poder_cancelarla(): void
    {
        $pide = $this->puesto('medico', UserRole::MEDICO);
        $libre = $this->interconsulta($pide, null, 'solicitada');

        $this->actingAs($this->puesto('medico', UserRole::MEDICO))
            ->postJson("/interconsultas/{$libre->id}/cancelar", ['reason' => 'ajena'])->assertForbidden();
        $this->assertSame('solicitada', $libre->fresh()->status);

        $this->actingAs($pide)->post("/interconsultas/{$libre->id}/cancelar", ['reason' => 'ya no hace falta'])
            ->assertSessionHasNoErrors();
        $this->assertSame('cancelada', $libre->fresh()->status);
    }

    // ── M8 · Banco de Sangre ─────────────────────────────────────────────────────────────

    private function solicitudTransfusion(User $pide): TransfusionRequest
    {
        return TransfusionRequest::create([
            'patient_id' => $this->study->patient_id, 'component' => 'eritrocitos', 'blood_type' => 'O+',
            'units_requested' => 1, 'urgency' => 'urgente', 'reason' => 'Motivo ficticio',
            'status' => 'solicitada', 'requested_by' => $pide->id,
        ]);
    }

    public function test_banco_de_sangre_de_otra_unidad_y_medico_ajeno_quedan_fuera(): void
    {
        $req = $this->solicitudTransfusion($this->puesto('medico', UserRole::MEDICO));

        $tecnicoOtra = $this->legado(UserRole::TECNICO, $this->otraUnidad);
        $this->actingAs($tecnicoOtra)->get('/banco-sangre')->assertOk()->assertInertia(fn ($p) => $p->has('requests', 0));
        $this->actingAs($tecnicoOtra)->postJson("/banco-sangre/solicitudes/{$req->id}/cerrar", ['status' => 'cancelada'])->assertForbidden();
        $this->actingAs($tecnicoOtra)->get("/banco-sangre/solicitudes/{$req->id}/print")->assertForbidden();

        $medicoAjeno = $this->puesto('medico', UserRole::MEDICO);
        $this->actingAs($medicoAjeno)->get('/banco-sangre')->assertOk()->assertInertia(fn ($p) => $p->has('requests', 0));
        $this->actingAs($medicoAjeno)->get("/banco-sangre/solicitudes/{$req->id}/print")->assertForbidden();
        $this->assertSame('solicitada', $req->fresh()->status);
    }

    public function test_banco_de_sangre_sigue_para_el_tecnico_de_la_unidad_y_el_medico_que_pide(): void
    {
        $medico = $this->puesto('medico', UserRole::MEDICO);
        $req = $this->solicitudTransfusion($medico);
        $tecnico = $this->legado(UserRole::TECNICO);

        $this->actingAs($tecnico)->get('/banco-sangre')->assertOk()->assertInertia(fn ($p) => $p->has('requests', 1));
        $this->actingAs($medico)->get('/banco-sangre')->assertOk()->assertInertia(fn ($p) => $p->has('requests', 1));
        $this->actingAs($medico)->get("/banco-sangre/solicitudes/{$req->id}/print")->assertOk();
        $this->actingAs($tecnico)->post("/banco-sangre/solicitudes/{$req->id}/cerrar", ['status' => 'cancelada'])->assertSessionHasNoErrors();
        $this->assertSame('cancelada', $req->fresh()->status);
    }

    // ── M8 · Dietas ──────────────────────────────────────────────────────────────────────

    private function ordenDieta(): DietOrder
    {
        $tipo = DietType::create(['name' => 'Dieta blanda ficticia', 'active' => true]);

        return DietOrder::create([
            'study_id' => $this->study->id, 'patient_id' => $this->study->patient_id, 'diet_type_id' => $tipo->id,
            'status' => 'activa', 'starts_at' => now(),
        ]);
    }

    public function test_dietas_de_otra_unidad_quedan_fuera(): void
    {
        $orden = $this->ordenDieta();
        $otra = $this->puesto('enfermeria', UserRole::ENFERMERIA, $this->otraUnidad);

        $this->actingAs($otra)->get('/dietas')->assertOk()->assertInertia(fn ($p) => $p->has('recentOrders', 0));
        $this->actingAs($otra)->get("/diet-orders/{$orden->id}/print")->assertForbidden();
        $this->actingAs($otra)->postJson("/diet-orders/{$orden->id}/estado", ['status' => 'suspendida'])->assertForbidden();
        $this->actingAs($otra)->getJson("/studies/{$this->study->id}/diet-orders")->assertForbidden();
        $this->assertSame('activa', $orden->fresh()->status);
    }

    public function test_dietas_siguen_para_enfermeria_de_la_unidad_y_el_medico_del_paciente(): void
    {
        $orden = $this->ordenDieta();
        $enfermera = $this->puesto('enfermeria', UserRole::ENFERMERIA);
        $medico = $this->puesto('medico', UserRole::MEDICO);
        $this->study->update(['radiologist_id' => $medico->id]);

        $this->actingAs($enfermera)->get('/dietas')->assertOk()->assertInertia(fn ($p) => $p->has('recentOrders', 1));
        $this->actingAs($enfermera)->get("/diet-orders/{$orden->id}/print")->assertOk();
        $this->actingAs($enfermera)->post("/diet-orders/{$orden->id}/estado", ['status' => 'suspendida', 'reason' => 'Ayuno ficticio'])
            ->assertSessionHasNoErrors();
        $this->assertSame('suspendida', $orden->fresh()->status);
        $this->actingAs($medico)->getJson("/studies/{$this->study->id}/diet-orders")->assertOk();
    }
}
