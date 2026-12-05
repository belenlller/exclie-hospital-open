<?php

namespace Tests\Feature\Security;

use App\Domain\Signing\Services\SigningDemo;
use App\Enums\UserRole;
use App\Models\IssuedDocument;
use App\Models\LabOrder;
use App\Models\LabOrderItem;
use App\Models\Setting;
use App\Models\Study;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Compliance\EfirmaTestContext;
use Tests\TestCase;

/**
 * Revisión de seguridad 2026-11-25, tercera tanda: FIRMA ELECTRÓNICA.
 *
 *  · H1: la contraseña de la e.firma quedaba en `laravel.log` (argumentos de la traza) cuando el
 *    aviso por correo del desbloqueo fallaba o el sobre no abría (llave de custodia rota).
 *  · H2: un médico CANCELABA con su firma el documento que había firmado otro («Sustituido por…»).
 *  · H3: la demostración aceptaba una e.firma REAL y la guardaba con custodia local.
 *  · H5: el listado de firmados por paciente se saltaba el candado del procedimiento (unidad y
 *    «solo mis asignados») y entregaba el token público de verificación.
 *
 * El certificado es el del kit de pruebas del SAT (público). Datos ficticios.
 */
class SigningCustodyAuthorshipTest extends TestCase
{
    use EfirmaTestContext;
    use RefreshDatabase;

    private string $log;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpEfirma();
        $this->log = tempnam(sys_get_temp_dir(), 'seg-firma-');
        config(['logging.default' => 'seg_firma', 'logging.channels.seg_firma' => ['driver' => 'single', 'path' => $this->log, 'level' => 'debug']]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        @unlink($this->log);
        parent::tearDown();
    }

    private function bitacora(): string
    {
        return (string) @file_get_contents($this->log);
    }

    private function otroFirmante(?int $branchId = null): User
    {
        return $this->user(UserRole::CIRUJANO, $branchId ?? $this->study->branch_id, [
            'name' => 'Dr. Ficticio Ajeno', 'rfc' => 'AAA010101AAA', 'professional_id' => '7654321', 'degree_institution' => 'UAM',
        ]);
    }

    private function subirYDesbloquear(User $u): string
    {
        $this->actingAs($u)->post(route('efirma.store'), [
            'cer' => UploadedFile::fake()->createWithContent('e.cer', file_get_contents("{$this->fx}/FIEL_AAA010101AAA_certificate.cer")),
            'key' => UploadedFile::fake()->createWithContent('e.key', file_get_contents("{$this->fx}/FIEL_AAA010101AAA_private_key.key")),
            'password' => $this->pass, 'acepta_custodia' => '1',
        ])->assertSessionHasNoErrors();
        $res = $this->actingAs($u)->post(route('efirma.unlock'), ['password' => $this->pass])->assertSessionHasNoErrors();

        return $res->getCookie(config('signing.unlock_cookie'), false)->getValue();
    }

    private function solicitudLab(int $ordenadaPor): LabOrder
    {
        $o = LabOrder::forceCreate(['study_id' => $this->study->id, 'patient_id' => $this->study->patient_id,
            'ordered_by' => $ordenadaPor, 'status' => 'solicitado', 'notes' => 'En ayuno']);
        LabOrderItem::forceCreate(['lab_order_id' => $o->id, 'test_key' => 'bh', 'test_name' => 'Biometría hemática', 'loinc' => '58410-2']);

        return $o;
    }

    // ── H1 ───────────────────────────────────────────────────────────────────────────

    public function test_la_contrasena_no_llega_a_la_bitacora_si_falla_el_correo_del_desbloqueo(): void
    {
        $this->upload()->assertSessionHasNoErrors();
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 1, 'mail.mailers.smtp.timeout' => 2]);

        $this->actingAs($this->doctor)->post(route('efirma.unlock'), ['password' => $this->pass])->assertSessionHasNoErrors();

        $this->assertStringContainsString('UnlockVault->unlock(', $this->bitacora(), 'el fallo de correo sí se reporta');
        $this->assertStringNotContainsString("'".$this->pass."'", $this->bitacora());
    }

    public function test_la_contrasena_no_llega_a_la_bitacora_si_la_llave_de_custodia_no_abre(): void
    {
        Notification::fake();
        $cookie = $this->unlock();
        // Rotación de APP_KEY: la cookie sigue abriendo, la llave local de custodia ya no.
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        $rx = $this->prescription([$this->rx('Paracetamol')]);

        $this->signing($cookie)->postJson(route('signed-documents.sign', ['receta', $rx->id]))->assertStatus(500);

        $this->assertStringContainsString('UnlockVault->credential(', $this->bitacora());
        $this->assertStringNotContainsString("'".$this->pass."'", $this->bitacora());
    }

    // ── H2 ───────────────────────────────────────────────────────────────────────────

    public function test_un_medico_no_cancela_con_su_firma_lo_que_firmo_otro(): void
    {
        Notification::fake();
        $orden = $this->solicitudLab($this->doctor->id);
        $cookieA = $this->subirYDesbloquear($this->doctor);
        $this->signing($cookieA)->postJson(route('signed-documents.sign', ['laboratorio', $orden->id]))->assertOk();
        $docA = IssuedDocument::sole();

        $orden->forceFill(['notes' => 'En ayuno de 8 horas'])->save();
        $b = $this->otroFirmante();
        $cookieB = $this->subirYDesbloquear($b);
        $this->signing($cookieB, $b)->postJson(route('signed-documents.sign', ['laboratorio', $orden->id]))
            ->assertStatus(422)->assertJsonValidationErrors('documento');

        $this->assertFalse($docA->fresh()->isCancelled());
        $this->assertSame(1, IssuedDocument::count());
    }

    public function test_el_mismo_medico_si_sustituye_su_propia_version(): void
    {
        Notification::fake();
        $orden = $this->solicitudLab($this->doctor->id);
        $cookie = $this->subirYDesbloquear($this->doctor);
        $this->signing($cookie)->postJson(route('signed-documents.sign', ['laboratorio', $orden->id]))->assertOk();

        $orden->forceFill(['notes' => 'En ayuno de 8 horas'])->save();
        $this->signing($cookie)->postJson(route('signed-documents.sign', ['laboratorio', $orden->id]))->assertOk();

        $this->assertSame(2, IssuedDocument::count());
        $this->assertSame(1, IssuedDocument::whereNotNull('cancelled_at')->count());
    }

    // ── H3 ───────────────────────────────────────────────────────────────────────────

    public function test_la_demostracion_no_recibe_una_efirma_real(): void
    {
        Setting::set(SigningDemo::SETTING, true);

        $this->upload()->assertSessionHasErrors('cer');
        $this->assertSame(0, DB::table('signing_certificates')->count());
    }

    // ── H5 ───────────────────────────────────────────────────────────────────────────

    public function test_el_listado_por_paciente_respeta_el_candado_del_procedimiento(): void
    {
        Notification::fake();
        $cookie = $this->unlock();
        $rx = $this->prescription([$this->rx('Paracetamol')]);
        $this->signing($cookie)->postJson(route('signed-documents.sign', ['receta', $rx->id]))->assertOk();

        // Cirujano de otra unidad. Desde el cierre del 2026-11-25 (PatientPolicy por unidad) ni
        // siquiera alcanza al paciente mientras no tenga un episodio en su unidad.
        $otraUnidad = DB::table('branches')->insertGetId(['name' => 'Otra unidad ficticia', 'created_at' => now(), 'updated_at' => now()]);
        $ajeno = $this->user(UserRole::CIRUJANO, $otraUnidad);
        $this->actingAs($ajeno)->getJson(route('signed-documents.patient', $this->study->patient_id))->assertForbidden();
        // Con un episodio en su unidad ve al paciente (expediente), pero no el procedimiento ajeno.
        Study::forceCreate(['patient_id' => $this->study->patient_id, 'branch_id' => $otraUnidad,
            'payer_id' => $this->study->payer_id, 'study_date' => now(), 'status' => 1]);
        $this->actingAs($ajeno)->getJson(route('signed-documents.patient', $this->study->patient_id))
            ->assertOk()->assertJsonCount(0, 'documents');

        // Médico «solo mis asignados» con OTRO procedimiento del mismo paciente.
        $medico = $this->user(UserRole::MEDICO, $this->study->branch_id);
        Study::forceCreate(['patient_id' => $this->study->patient_id, 'branch_id' => $this->study->branch_id,
            'payer_id' => $this->study->payer_id, 'study_date' => now(), 'status' => 1, 'radiologist_id' => $medico->id]);
        $this->actingAs($medico)->getJson(route('signed-documents.patient', $this->study->patient_id))
            ->assertOk()->assertJsonCount(0, 'documents');

        // Quien firmó (alcanza el procedimiento) lo sigue viendo.
        $this->actingAs($this->doctor)->getJson(route('signed-documents.patient', $this->study->patient_id))
            ->assertOk()->assertJsonCount(1, 'documents');
    }

    // ── H7 ───────────────────────────────────────────────────────────────────────────

    public function test_la_pagina_publica_no_publica_el_motivo_libre_de_cancelacion(): void
    {
        Notification::fake();
        $cookie = $this->unlock();
        $rx = $this->prescription([$this->rx('Paracetamol')]);
        $this->signing($cookie)->postJson(route('signed-documents.sign', ['receta', $rx->id]))->assertOk();
        $doc = IssuedDocument::sole();
        $this->signing($cookie)->postJson(route('signed-documents.cancel', $doc), ['reason' => 'Dato clínico ficticio sensible'])->assertOk();

        auth()->logout();
        $this->get('/v/'.$doc->fresh()->verification_token)->assertOk()
            ->assertSee('CANCELADO')->assertDontSee('Dato clínico ficticio sensible');
    }
}
