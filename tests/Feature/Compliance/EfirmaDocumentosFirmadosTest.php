<?php

namespace Tests\Feature\Compliance;

use App\Domain\Signing\Services\CanonicalJson;
use App\Domain\Signing\Services\OcspChecker;
use App\Domain\Signing\Services\SigningRollout;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\ClinicalNote;
use App\Models\ConsentForm;
use App\Models\Emisor;
use App\Models\IssuedDocument;
use App\Models\Material;
use App\Models\Patient;
use App\Models\Prescription;
use App\Models\Setting;
use App\Models\SigningCertificate;
use App\Models\SigningEvent;
use App\Models\SigningUnlock;
use App\Models\Study;
use App\Models\User;
use App\Notifications\SigningUnlockedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use LogicException;
use Tests\TestCase;

/**
 * e.firma del SAT en custodia + documentos del hospital firmados con QR verificable (Cumplimiento 2026, porte desde
 * Exclie EMR). Usa los certificados de PRUEBA del SAT (AAA010101AAA, tests/fixtures/efirma); vencieron en 2021, así
 * que la fecha se fija en 2019. El OCSP se sustituye por un doble.
 */
class EfirmaDocumentosFirmadosTest extends TestCase
{
    use RefreshDatabase;

    use EfirmaTestContext;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpEfirma();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // --- Custodia ----------------------------------------------------------------------

    public function test_sube_la_efirma_valida_y_guarda_la_llave_cifrada(): void
    {
        $this->upload()->assertSessionHasNoErrors();

        $cert = SigningCertificate::sole();
        $this->assertSame('AAA010101AAA', $cert->subject_rfc);
        $this->assertSame('good', $cert->revocation_status);
        $this->assertStringNotContainsString(file_get_contents("{$this->fx}/FIEL_AAA010101AAA_private_key.key"), $cert->key_ciphertext);
        $this->assertSame(1, SigningEvent::where('event', 'uploaded')->count());
    }

    public function test_rechaza_csd_contrasena_rfc_distinto_revocada_y_ac_ajena(): void
    {
        $this->upload(['cer' => UploadedFile::fake()->createWithContent('c.cer', file_get_contents("{$this->fx}/CSD01_AAA010101AAA_certificate.cer"))])
            ->assertSessionHasErrors('cer');
        $this->upload(['password' => 'otra'])->assertSessionHasErrors('key');

        $this->doctor->forceFill(['rfc' => 'XAXX010101000'])->save();
        $this->upload()->assertSessionHasErrors('cer');
        $this->doctor->forceFill(['rfc' => 'AAA010101AAA'])->save();

        $this->ocspResult = 'revoked';
        $this->upload()->assertSessionHasErrors('cer');

        config(['signing.verify_chain' => true]); // la AC de pruebas no es una AC de producción del SAT
        $this->ocspResult = 'good';
        $this->upload()->assertSessionHasErrors('cer');

        $this->assertSame(0, SigningCertificate::count());
    }

    public function test_certificado_emitido_hoy_es_utilizable_de_inmediato_en_hora_de_chihuahua(): void
    {
        // Bug del manual: la vigencia llegaba en UTC y se guardaba como hora de pared local, así que un certificado
        // del mismo día salía «No utilizable» ~6 h. La FIEL de prueba arranca el 2017-05-16 23:29:17 UTC.
        config(['app.timezone' => 'America/Chihuahua']);
        date_default_timezone_set('America/Chihuahua');
        Carbon::setTestNow(Carbon::parse('2017-05-17 00:30:00', 'UTC')->setTimezone('America/Chihuahua'));

        $this->upload()->assertSessionHasNoErrors();
        $cert = SigningCertificate::sole();
        $this->assertTrue($cert->valid_from->equalTo(Carbon::parse('2017-05-16 23:29:17', 'UTC')));
        $this->assertTrue($cert->isUsable(), 'una hora después de emitido ya debe servir');
        date_default_timezone_set('UTC');
    }

    public function test_en_produccion_sin_llave_kms_no_recibe_efirmas(): void
    {
        config(['signing.custodian' => 'kms', 'signing.kms_key' => null]);
        $this->upload()->assertSessionHasErrors('cer');
        $this->assertSame(0, SigningCertificate::count());
    }

    public function test_modulo_apagado_o_rol_sin_firma_no_ven_la_efirma(): void
    {
        $nurse = $this->user(UserRole::ENFERMERIA, $this->study->branch_id);
        $this->actingAs($nurse)->get(route('efirma.show'))->assertForbidden();
        $admin = $this->user(UserRole::ADMIN, null);
        $this->actingAs($admin)->get(route('efirma.show'))->assertForbidden();

        $this->actingAs($this->doctor)->get(route('efirma.show'))->assertOk();
        Setting::set(SigningRollout::SETTING, false);
        $this->actingAs($this->doctor)->get(route('efirma.show'))->assertForbidden();
        $this->actingAs($this->doctor)->postJson(route('signed-documents.sign', ['receta', 1]))->assertForbidden();
    }

    public function test_datos_profesionales_validan_rfc_y_no_aceptan_cedula_ni_especialidad(): void
    {
        $this->actingAs($this->doctor)->put(route('efirma.profile'), [
            'rfc' => 'malo', 'degree_institution' => 'UNAM',
        ])->assertSessionHasErrors(['rfc']);

        // Firma H4 (2026-11-25): cédula y especialidad no se capturan en el perfil; si llegan, se ignoran.
        $this->actingAs($this->doctor)->put(route('efirma.profile'), [
            'professional_id' => '0000000', 'rfc' => 'aaa010101aaa', 'degree_institution' => 'UNAM',
            'specialty' => 'Psiquiatría', 'specialty_license' => '7654321',
        ])->assertSessionHasNoErrors();
        $this->assertSame('AAA010101AAA', $this->doctor->fresh()->rfc);
        $this->assertSame('1234567', $this->doctor->fresh()->professional_id);
        $this->assertNull($this->doctor->fresh()->specialty);
    }

    // --- Receta ------------------------------------------------------------------------

    public function test_receta_por_grupo_cofepris_verificable_por_qr_sin_datos_clinicos(): void
    {
        Material::forceCreate(['name' => 'Rivotril', 'generic_name' => 'Clonazepam', 'cofepris_fraction' => 2]);
        $cookie = $this->unlock();
        $rx = $this->prescription([$this->rx('Paracetamol'), $this->rx('Rivotril')], ['is_discharge' => true,
            'discharge_instructions' => ['warning_signs' => 'Fiebre mayor de 38 °C']]);

        $res = $this->signing($cookie)->postJson(route('signed-documents.sign', ['receta', $rx->id]))->assertOk();
        $this->assertCount(2, $res->json('documents'), 'Psicotrópico (II) en receta propia; el resto en la general');

        $docs = IssuedDocument::orderBy('folio')->get();
        $this->assertSame(['R-000001', 'R-000002'], $docs->pluck('folio_display')->all());
        $psico = $docs->first(fn ($d) => ($d->snapshotData()['content']['grupo_cofepris'] ?? null) === 'II');
        $this->assertSame('Clonazepam', $psico->snapshotData()['content']['medicamentos'][0]['generico']);
        $general = $docs->first(fn ($d) => ! isset($d->snapshotData()['content']['grupo_cofepris']));
        $this->assertSame('Signos de alarma — acudir a Urgencias si presenta', $general->snapshotData()['content']['indicaciones_alta'][0]['titulo']);
        $this->assertTrue($general->patient_visible);
        $this->assertSame('CHSMP000001', $general->snapshotData()['establishment']['clues']);

        $cert = SigningCertificate::sole();
        $this->assertSame(1, openssl_verify($general->canonical_string, base64_decode($general->signature), openssl_pkey_get_public($cert->certificatePem()), OPENSSL_ALGO_SHA256));
        $this->assertStringStartsWith(CanonicalJson::PREFIX, $general->canonical_string);

        $this->get('/v/'.$general->verification_token)->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertSee('Documento auténtico y vigente')->assertSee('Paracetamol')->assertSee('A. P. R.')
            ->assertDontSee('Ana Pérez')->assertSee('Hospital de Prueba');
        $this->get('/v/'.$general->verification_token.'/sello.txt')->assertOk()->assertSee($general->signature);
        $this->get('/v/abc')->assertNotFound();
        $this->get('/v/'.str_repeat('A', 32))->assertNotFound();

        $this->actingAs($this->doctor)->get(route('signed-documents.show', $general))->assertOk()
            ->assertSee('R-00000')->assertSee('Copia para el paciente')->assertSee('data:image/png;base64', false)->assertSee('Ana Pérez Ruiz');
        $this->assertTrue(AuditLog::where('action', 'SIGNED_DOCUMENT_VIEW')->exists());
    }

    public function test_sin_desbloquear_no_firma_y_fraccion_i_se_bloquea(): void
    {
        $this->upload()->assertSessionHasNoErrors();
        $rx = $this->prescription([$this->rx('Paracetamol')]);
        $this->actingAs($this->doctor)->postJson(route('signed-documents.sign', ['receta', $rx->id]))->assertStatus(423);

        $cookie = $this->unlock();
        Material::forceCreate(['name' => 'Morfina', 'cofepris_fraction' => 1]);
        $this->signing($cookie)->postJson(route('signed-documents.sign', ['receta', $this->prescription([$this->rx('Morfina')])->id]))
            ->assertStatus(422)->assertJsonValidationErrors('receta');
        $this->signing($cookie)->postJson(route('signed-documents.sign', ['receta', $this->prescription([$this->rx('Paracetamol')], ['finalized_at' => null])->id]))
            ->assertStatus(422);
        $this->assertSame(0, IssuedDocument::count());
    }

    public function test_receta_sin_cambios_no_se_refirma_y_la_version_nueva_cancela_la_anterior(): void
    {
        $cookie = $this->unlock();
        $v1 = $this->prescription([$this->rx('Paracetamol')]);
        $this->signing($cookie)->postJson(route('signed-documents.sign', ['receta', $v1->id]))->assertOk();
        $this->signing($cookie)->postJson(route('signed-documents.sign', ['receta', $v1->id]))->assertStatus(422);

        $v1->forceFill(['is_current' => null])->save();
        $v2 = $this->prescription([$this->rx('Ibuprofeno')], ['note_group' => $v1->note_group, 'version' => 2]);
        $this->signing($cookie)->postJson(route('signed-documents.sign', ['receta', $v2->id]))->assertOk();

        $old = IssuedDocument::where('source_id', $v1->id)->sole();
        $new = IssuedDocument::where('source_id', $v2->id)->sole();
        $this->assertTrue($old->isCancelled());
        $this->assertSame($new->id, $old->replaced_by_id);
        $this->get('/v/'.$old->verification_token)->assertSee('CANCELADO')->assertSee($new->folio_display);
    }

    // --- Notas NOM-004 -------------------------------------------------------------------

    public function test_nota_medica_firmada_no_es_copia_del_paciente_ni_se_ve_en_la_verificacion(): void
    {
        $cookie = $this->unlock();
        $note = $this->note('evolucion', ['content' => 'Paciente con dolor abdominal persistente']);
        $this->signing($cookie)->postJson(route('signed-documents.sign', ['nota', $note->id]))->assertOk();

        $doc = IssuedDocument::sole();
        $this->assertSame('clinical_note', $doc->type);
        $this->assertFalse($doc->patient_visible);
        $this->assertSame('NM-000001', $doc->folio_display);
        $this->get('/v/'.$doc->verification_token)->assertOk()->assertSee('confidencial')->assertDontSee('dolor abdominal');
        $this->actingAs($this->doctor)->get(route('signed-documents.show', $doc))->assertSee('no se entrega al paciente')->assertSee('dolor abdominal');

        $egreso = $this->note('egreso', ['structured' => ['diagnosticos_finales' => 'Apendicitis resuelta', 'recomendaciones' => 'Dieta blanda']]);
        $this->signing($cookie)->postJson(route('signed-documents.sign', ['nota', $egreso->id]))->assertOk();
        $resumen = IssuedDocument::where('type', 'discharge_note')->sole();
        $this->assertTrue($resumen->patient_visible);
        $this->assertSame('Diagnósticos finales', $resumen->snapshotData()['content']['secciones'][0]['titulo']);
        $this->get('/v/'.$resumen->verification_token)->assertDontSee('Apendicitis');
    }

    public function test_nota_sin_finalizar_o_de_otro_autor_no_se_firma(): void
    {
        $cookie = $this->unlock();
        $this->signing($cookie)->postJson(route('signed-documents.sign', ['nota', $this->note('evolucion', ['finalized_at' => null])->id]))->assertStatus(422);

        $other = $this->user(UserRole::CIRUJANO, $this->study->branch_id);
        $this->signing($cookie)->postJson(route('signed-documents.sign', ['nota', $this->note('evolucion', ['user_id' => $other->id])->id]))->assertForbidden();
        $this->assertSame(0, IssuedDocument::count());
    }

    public function test_consentimiento_exige_firma_del_paciente_y_constancia_con_reposo(): void
    {
        $cookie = $this->unlock();
        $consent = ConsentForm::forceCreate(['patient_id' => $this->study->patient_id, 'study_id' => $this->study->id, 'created_by' => $this->doctor->id,
            'type' => 'procedimiento', 'content' => 'Se me explicó el procedimiento y sus riesgos.', 'witness' => 'Testigo Uno']);
        $this->signing($cookie)->postJson(route('signed-documents.sign', ['consentimiento', $consent->id]))->assertStatus(422);
        $consent->forceFill(['signed_at' => now()])->save();
        $this->signing($cookie)->postJson(route('signed-documents.sign', ['consentimiento', $consent->id]))->assertOk();
        $this->assertSame(['Testigo Uno'], IssuedDocument::where('type', 'consent')->sole()->snapshotData()['content']['testigos']);

        // H6 (2026-11-25): la constancia la emite quien tiene vínculo con el caso (aquí, el responsable).
        $this->study->forceFill(['radiologist_id' => $this->doctor->id])->save();
        $this->signing($cookie)->postJson(route('signed-documents.narrative', [$this->study, 'constancia']), [
            'cuerpo' => 'Hago constar que la paciente estuvo hospitalizada en este establecimiento.',
            'reposo_desde' => '2019-06-01', 'reposo_hasta' => '2019-06-07',
        ])->assertOk();
        $cm = IssuedDocument::where('type', 'medical_certificate')->sole();
        $this->get('/v/'.$cm->verification_token)->assertSee('07/06/2019')->assertDontSee('hospitalizada');

        $list = $this->actingAs($this->doctor)->getJson(route('signed-documents.index', $this->study))->assertOk();
        $this->assertTrue($list->json('can_sign'));
        $this->assertCount(2, $list->json('documents'));
    }

    // --- Inmutabilidad, cancelación, ventana y alcance ----------------------------------

    public function test_documento_inmutable_y_cancelacion_firmada(): void
    {
        $cookie = $this->unlock();
        $this->signing($cookie)->postJson(route('signed-documents.sign', ['receta', $this->prescription([$this->rx('Paracetamol')])->id]))->assertOk();
        $doc = IssuedDocument::sole();

        try {
            $doc->update(['snapshot' => '{}']);
            $this->fail('Debió impedir editar el documento firmado');
        } catch (LogicException) {
        }
        $this->expectsDeleteToFail($doc);

        $other = $this->user(UserRole::CIRUJANO, $this->study->branch_id);
        $this->signing($cookie, $other)->postJson(route('signed-documents.cancel', $doc), ['reason' => 'No me corresponde'])->assertForbidden();

        $this->signing($cookie)->postJson(route('signed-documents.cancel', $doc), ['reason' => 'Dosis equivocada'])->assertOk();
        $this->assertTrue($doc->fresh()->isCancelled());
        $this->assertNotEmpty($doc->fresh()->cancellation_signature);
        // Revisión 2026-11-25 (H7): el motivo libre ya no se publica en la página sin sesión.
        $this->get('/v/'.$doc->verification_token)->assertSee('CANCELADO')->assertDontSee('Dosis equivocada');
    }

    public function test_ventana_ligada_al_navegador_y_contrasena_erronea_se_registra(): void
    {
        Notification::fake();
        $this->upload()->assertSessionHasNoErrors();
        $this->actingAs($this->doctor)->post(route('efirma.unlock'), ['password' => 'mala'])->assertSessionHasErrors('password');
        $this->assertSame(1, SigningEvent::where('event', 'unlock_failed')->count());

        $this->actingAs($this->doctor)->post(route('efirma.unlock'), ['password' => $this->pass])->assertSessionHasNoErrors();
        Notification::assertSentTo($this->doctor, SigningUnlockedNotification::class);
        $rx = $this->prescription([$this->rx('Paracetamol')]);
        $this->signing(SigningUnlock::sole()->id.'.'.str_repeat('A', 43))->postJson(route('signed-documents.sign', ['receta', $rx->id]))->assertStatus(423);
    }

    public function test_sin_domicilio_del_establecimiento_no_se_emite_y_otra_unidad_no_ve_el_documento(): void
    {
        $cookie = $this->unlock();
        Emisor::query()->update(['calle' => null, 'num_ext' => null, 'municipio' => null, 'estado' => null, 'codigo_postal' => null, 'colonia' => null]);
        $rx = $this->prescription([$this->rx('Paracetamol')]);
        $this->signing($cookie)->postJson(route('signed-documents.sign', ['receta', $rx->id]))->assertStatus(422)->assertJsonValidationErrors('perfil');

        Emisor::query()->update(['calle' => 'Av. Prueba', 'municipio' => 'Chihuahua']);
        $this->signing($cookie)->postJson(route('signed-documents.sign', ['receta', $rx->id]))->assertOk();
        $doc = IssuedDocument::sole();

        $otherBranch = DB::table('branches')->insertGetId(['name' => 'Otra unidad', 'created_at' => now(), 'updated_at' => now()]);
        $stranger = $this->user(UserRole::CIRUJANO, $otherBranch);
        $this->actingAs($stranger)->get(route('signed-documents.show', $doc))->assertNotFound();
        $this->actingAs($stranger)->getJson(route('signed-documents.index', $this->study))->assertForbidden();
    }

    private function expectsDeleteToFail(IssuedDocument $doc): void
    {
        try {
            $doc->delete();
            $this->fail('Debió impedir borrar el documento firmado');
        } catch (LogicException) {
        }
    }
}
