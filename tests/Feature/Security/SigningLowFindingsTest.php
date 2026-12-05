<?php

namespace Tests\Feature\Security;

use App\Domain\Signing\Services\SigningRollout;
use App\Enums\UserRole;
use App\Models\IssuedDocument;
use App\Models\LabOrder;
use App\Models\Setting;
use App\Models\SigningUnlock;
use App\Models\Surgeon;
use App\Models\Surgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Compliance\EfirmaTestContext;
use Tests\TestCase;

/**
 * Revisión de seguridad 2026-11-25 (cierre de abiertos, punto 5): bajos de FIRMA ELECTRÓNICA.
 *  · H6: informes y constancias los emitía cualquier firmante que viera el procedimiento.
 *  · H8: la página pública pintaba el snapshot pero comprobaba otra cosa (la cadena firmada).
 *  · H12: una ventana de firma vencida guardaba para siempre la contraseña sellada.
 *  · H13: cancelar no pedía el módulo de firma encendido ni guardaba con qué certificado.
 *  · H14: firmar respondía distinto si el número existía o no.
 *  · H15: la cadena del SAT se apagaba por variable de entorno también en producción.
 * (H9 está en Nom151ConstanciaTest; H10, carreras, no se puede reproducir aquí.)
 *
 * El certificado es el del kit de pruebas del SAT (público). Datos ficticios.
 */
class SigningLowFindingsTest extends TestCase
{
    use EfirmaTestContext;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpEfirma();
        Notification::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function constancia(string $cookie, $user = null)
    {
        return $this->signing($cookie, $user)->postJson(route('signed-documents.narrative', [$this->study, 'constancia']), [
            'cuerpo' => 'Hago constar que la paciente ficticia acudió a consulta.', 'reposo_desde' => '2019-06-01', 'reposo_hasta' => '2019-06-03',
        ]);
    }

    // ── H6 ───────────────────────────────────────────────────────────────────────────

    public function test_la_constancia_la_emite_solo_quien_tiene_vinculo_con_el_caso(): void
    {
        $cookie = $this->unlock();
        // Cirujano de la misma unidad, ve el procedimiento pero no tiene nada que ver con él.
        $this->constancia($cookie)->assertForbidden();
        $this->assertSame(0, IssuedDocument::count());

        // En el equipo de la cirugía (cuenta ligada al cirujano), sí.
        $cirujano = Surgeon::forceCreate(['name' => 'Cirujano ficticio', 'user_id' => $this->doctor->id, 'active' => true]);
        Surgery::forceCreate(['study_id' => $this->study->id, 'branch_id' => $this->study->branch_id, 'patient_id' => $this->study->patient_id,
            'surgeon_id' => $cirujano->id, 'scheduled_start' => now(), 'scheduled_end' => now()->addHour(), 'status' => 'programada']);
        $this->constancia($cookie)->assertOk();
    }

    // ── H8 ───────────────────────────────────────────────────────────────────────────

    public function test_la_pagina_publica_no_da_por_autentico_un_snapshot_alterado(): void
    {
        $cookie = $this->unlock();
        $this->signing($cookie)->postJson(route('signed-documents.sign', ['receta', $this->prescription([$this->rx('Paracetamol')])->id]))->assertOk();
        $doc = IssuedDocument::sole();
        $this->get('/v/'.$doc->verification_token)->assertOk()->assertSee('auténtico');

        // Alguien con acceso a la base cambia el médico que se pinta (la cadena firmada sigue igual).
        $s = $doc->snapshotData();
        $s['issuer']['nombre'] = 'OTRO MEDICO FICTICIO';
        DB::table('issued_documents')->where('id', $doc->id)->update(['snapshot' => json_encode($s, JSON_UNESCAPED_UNICODE)]);

        $this->get('/v/'.$doc->verification_token)->assertOk()->assertDontSee('Documento auténtico');
    }

    // ── H12 ──────────────────────────────────────────────────────────────────────────

    public function test_la_ventana_vencida_ya_no_guarda_la_contrasena_sellada(): void
    {
        $cookie = $this->unlock();
        $this->assertNotSame('', (string) SigningUnlock::sole()->sealed_key);

        Carbon::setTestNow(now()->addHours((int) config('signing.unlock_hours') + 1));
        $this->signing($cookie)->postJson(route('signed-documents.sign', ['receta', $this->prescription([$this->rx('Paracetamol')])->id]))->assertStatus(423);

        $this->assertSame('', (string) SigningUnlock::sole()->sealed_key);
    }

    // ── H13 ──────────────────────────────────────────────────────────────────────────

    public function test_cancelar_pide_el_modulo_encendido_y_guarda_con_que_certificado(): void
    {
        $cookie = $this->unlock();
        $this->signing($cookie)->postJson(route('signed-documents.sign', ['receta', $this->prescription([$this->rx('Paracetamol')])->id]))->assertOk();
        $doc = IssuedDocument::sole();

        Setting::set(SigningRollout::SETTING, false);
        $this->signing($cookie)->postJson(route('signed-documents.cancel', $doc), ['reason' => 'Error de captura ficticio'])->assertForbidden();
        Setting::set(SigningRollout::SETTING, true);

        $this->signing($cookie)->postJson(route('signed-documents.cancel', $doc), ['reason' => 'Error de captura ficticio'])->assertOk();
        $doc->refresh();
        $this->assertSame($doc->certificate_id, $doc->cancellation_certificate_id);
        $this->assertTrue(\App\Domain\Signing\Actions\CancelIssuedDocumentAction::signatureValid($doc));

        // Un motivo cambiado en la base ya no corresponde a la firma de la cancelación.
        DB::table('issued_documents')->where('id', $doc->id)->update(['cancellation_reason' => 'Motivo alterado ficticio']);
        $this->get('/v/'.$doc->verification_token)->assertOk()->assertSee('La firma de esta cancelación no se pudo comprobar');
    }

    // ── H14 ──────────────────────────────────────────────────────────────────────────

    public function test_firmar_no_revela_que_registros_existen(): void
    {
        $this->upload()->assertSessionHasNoErrors(); // e.firma cargada, ventana cerrada
        $otraUnidad = DB::table('branches')->insertGetId(['name' => 'Otra unidad ficticia', 'created_at' => now(), 'updated_at' => now()]);
        $ajena = \App\Models\Study::forceCreate(['patient_id' => $this->study->patient_id, 'branch_id' => $otraUnidad,
            'payer_id' => $this->study->payer_id, 'study_date' => now(), 'status' => 1]);
        $orden = LabOrder::forceCreate(['study_id' => $ajena->id, 'patient_id' => $ajena->patient_id, 'ordered_by' => $this->doctor->id, 'status' => 'solicitado']);

        $this->actingAs($this->doctor)->postJson(route('signed-documents.sign', ['laboratorio', 999999]))->assertNotFound();
        $this->actingAs($this->doctor)->postJson(route('signed-documents.sign', ['laboratorio', $orden->id]))->assertNotFound();
        // Lo propio sí llega a la ventana de firma (423: desbloquéala).
        $propia = LabOrder::forceCreate(['study_id' => $this->study->id, 'patient_id' => $this->study->patient_id, 'ordered_by' => $this->doctor->id, 'status' => 'solicitado']);
        $this->actingAs($this->doctor)->postJson(route('signed-documents.sign', ['laboratorio', $propia->id]))->assertStatus(423);
    }

    // ── H15 ──────────────────────────────────────────────────────────────────────────

    public function test_en_produccion_la_cadena_del_sat_se_exige_aunque_la_variable_la_apague(): void
    {
        // Sin ninguna AC de confianza: la cadena no se puede comprobar.
        $vacio = sys_get_temp_dir().'/sin-ac-'.bin2hex(random_bytes(4));
        mkdir($vacio);
        config(['signing.sat_ca_dir' => $vacio]);
        $this->app['env'] = 'production';
        $inspeccionar = fn () => app(\App\Domain\Signing\Services\CertificateInspector::class)->inspect(
            file_get_contents("{$this->fx}/FIEL_AAA010101AAA_certificate.cer"), file_get_contents("{$this->fx}/FIEL_AAA010101AAA_private_key.key"), $this->pass, $this->doctor);
        try {
            // Directo al inspector: en «production» el middleware de HTTPS respondería antes.
            $inspeccionar();
            $this->fail('en producción debió exigir la cadena del SAT');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('cer', $e->errors());
        } finally {
            $this->app['env'] = 'testing';
            @rmdir($vacio);
        }
        $this->assertFalse($inspeccionar()['demo'], 'fuera de producción, con la variable apagada, pasa (pruebas)');
    }
}
