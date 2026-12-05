<?php

namespace Tests\Feature\Compliance;

use App\Domain\Signing\Services\DemoCertificateFactory;
use App\Domain\Signing\Services\SigningDemo;
use App\Domain\Signing\Services\SigningRollout;
use App\Enums\UserRole;
use App\Models\ClinicalNote;
use App\Models\ConsentForm;
use App\Models\Emisor;
use App\Models\IssuedDocument;
use App\Models\LabOrder;
use App\Models\Patient;
use App\Models\Setting;
use App\Models\SigningCertificate;
use App\Models\Study;
use App\Models\User;
use App\Support\ClinicMode;
use Database\Seeders\SignedDocumentsDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Modo DEMOSTRACIÓN de la e.firma: certificado ficticio «SIN VALIDEZ», sin KMS, sin CLUES ni domicilio, con la marca
 * de demostración obligatoria en el impreso y en /v/{token}; nunca con `clinic_live`. Y el seeder de ejemplos.
 */
class EfirmaModoDemoTest extends TestCase
{
    use EfirmaTestContext;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpEfirma();
        Carbon::setTestNow(); // el certificado demo se genera con la fecha real
        Notification::fake();
        Setting::set(SigningDemo::SETTING, true);
        // Producción sin llave de KMS ni CLUES/domicilio: lo que en real bloquea, en demo se rotula.
        config(['signing.custodian' => 'kms', 'signing.kms_key' => null]);
        Emisor::query()->update(['clues' => null, 'calle' => null, 'num_ext' => null, 'colonia' => null, 'municipio' => null, 'estado' => null, 'codigo_postal' => null]);
        $this->doctor->forceFill(['rfc' => SigningDemo::RFC])->save();
    }

    private function uploadDemo(?string $rfc = null)
    {
        $demo = app(DemoCertificateFactory::class)->make($rfc ?? SigningDemo::RFC);

        return $this->actingAs($this->doctor)->post(route('efirma.store'), [
            'cer' => UploadedFile::fake()->createWithContent('demo.cer', $demo['cer']),
            'key' => UploadedFile::fake()->createWithContent('demo.key', $demo['key']),
            'password' => SigningDemo::PASSWORD,
            'acepta_custodia' => '1',
        ]);
    }

    private function unlockDemo(): string
    {
        $res = $this->actingAs($this->doctor)->post(route('efirma.unlock'), ['password' => SigningDemo::PASSWORD]);
        $res->assertSessionHasNoErrors();

        return $res->getCookie(config('signing.unlock_cookie'), false)->getValue();
    }

    public function test_certificado_demo_sin_kms_ni_ocsp_firma_con_marca_y_faltantes_rotulados(): void
    {
        $this->ocspResult = 'revoked'; // si se consultara el OCSP, la subida fallaría
        $this->uploadDemo()->assertSessionHasNoErrors();
        $cert = SigningCertificate::sole();
        $this->assertTrue($cert->is_demo);
        $this->assertSame('demo', $cert->revocation_status);
        $this->assertSame('local:v1', $cert->kek_ref);
        $this->assertTrue($cert->isUsable());

        $cookie = $this->unlockDemo();
        $rx = $this->prescription([$this->rx('Paracetamol')], ['is_discharge' => true, 'discharge_instructions' => ['diet' => 'Blanda']]);
        $this->signing($cookie)->postJson(route('signed-documents.sign', ['receta', $rx->id]))->assertOk();
        $doc = IssuedDocument::sole();
        $this->assertTrue($doc->is_demo);
        $this->assertSame(SigningDemo::BAND, $doc->snapshotData()['demo'], 'la marca va dentro de lo firmado');

        $this->actingAs($this->doctor)->get(route('signed-documents.show', $doc))->assertOk()
            ->assertSee(SigningDemo::BAND)->assertSee(SigningDemo::PLACEHOLDER)->assertSee(SigningDemo::REQUIREMENTS)
            ->assertSee('certificado de DEMOSTRACIÓN');
        // Además del QR de la firma, la hoja lleva el folio + QR de impresos (/impreso/{code}) y resuelve.
        $printed = \App\Models\PrintedDocument::latest('id')->firstOrFail();
        $this->get(route('prints.verify', $printed->code))->assertOk();
        $this->get('/v/'.$doc->verification_token)->assertOk()
            ->assertSee(SigningDemo::BAND)->assertSee('Estado: Demostración')->assertDontSee('Documento auténtico y vigente')
            ->assertSee(SigningDemo::PLACEHOLDER);

        $page = $this->actingAs($this->doctor)->get(route('efirma.show'))->assertOk();
        $this->assertSame(SigningDemo::PASSWORD, $page->viewData('page')['props']['demo']['password']);
        $this->assertTrue($page->viewData('page')['props']['certificate']['demo']);
    }

    public function test_boton_de_certificado_demo_y_lista_de_firmados_del_expediente(): void
    {
        $this->doctor->forceFill(['rfc' => null])->save();
        $this->actingAs($this->doctor)->post(route('efirma.demo'))->assertSessionHasNoErrors();
        $this->assertSame(SigningDemo::RFC, $this->doctor->fresh()->rfc);
        $this->assertTrue(SigningCertificate::sole()->is_demo);

        $cookie = $this->unlockDemo();
        $this->signing($cookie)->postJson(route('signed-documents.sign', ['nota', $this->note('egreso')->id]))->assertOk();
        $this->actingAs($this->doctor)->getJson(route('signed-documents.patient', $this->study->patient_id))->assertOk()
            ->assertJsonPath('documents.0.is_demo', true)->assertJsonPath('demo.requirements', SigningDemo::REQUIREMENTS);

        $outsider = $this->user(UserRole::DEPENDENCIA, $this->study->branch_id);
        $this->actingAs($outsider)->getJson(route('signed-documents.patient', $this->study->patient_id))->assertForbidden();
    }

    public function test_con_clinica_real_el_modo_demo_no_aplica_y_todo_se_exige(): void
    {
        $this->uploadDemo()->assertSessionHasNoErrors();
        $cookie = $this->unlockDemo();

        Setting::set(ClinicMode::AJUSTE, true); // la clínica declara datos reales
        $this->assertFalse(SigningDemo::active());
        $this->assertFalse(SigningCertificate::sole()->isUsable(), 'el certificado demo deja de servir');
        $rx = $this->prescription([$this->rx('Paracetamol')]);
        $this->signing($cookie)->postJson(route('signed-documents.sign', ['receta', $rx->id]))->assertStatus(423);

        // Un certificado demo ya no se acepta, la custodia exige KMS y el botón demo no existe.
        $this->uploadDemo()->assertSessionHasErrors('cer');
        $this->actingAs($this->doctor)->post(route('efirma.demo'))->assertNotFound();
        $this->assertNull($this->actingAs($this->doctor)->get(route('efirma.show'))->viewData('page')['props']['demo']);
    }

    public function test_modo_demo_apagado_rechaza_el_certificado_demo(): void
    {
        Setting::set(SigningDemo::SETTING, false);
        config(['signing.custodian' => 'local']);
        $this->uploadDemo()->assertSessionHasErrors('cer');
        $this->assertSame(0, SigningCertificate::count());
    }

    // --- Seeder de ejemplos ----------------------------------------------------------

    private function flagship(): array
    {
        $medico = User::forceCreate(['name' => 'Dr. Médico Tratante', 'email' => 'medico@his.test', 'password' => bcrypt('password'),
            'role' => UserRole::MEDICO, 'branch_id' => $this->study->branch_id, 'active' => true, 'is_demo' => true]);
        $patient = Patient::forceCreate(['first_name' => 'Mariana', 'paternal_last_name' => 'Demo', 'maternal_last_name' => 'Quirúrgico',
            'gender' => 'F', 'birth_date' => '1986-03-14', 'municipality' => 'Chihuahua', 'phone_primary' => '5550000000']);
        $study = Study::forceCreate(['patient_id' => $patient->id, 'branch_id' => $this->study->branch_id, 'payer_id' => $this->study->payer_id,
            'study_date' => now(), 'status' => 1]);
        ClinicalNote::forceCreate(['patient_id' => $patient->id, 'study_id' => $study->id, 'user_id' => $medico->id, 'type' => 'egreso',
            'content' => 'Egreso por mejoría', 'structured' => ['diagnosticos_finales' => 'Postoperada sin complicaciones'],
            'note_group' => (string) Str::uuid(), 'is_current' => true, 'version' => 1, 'finalized_at' => now()]);
        ConsentForm::forceCreate(['patient_id' => $patient->id, 'study_id' => $study->id, 'created_by' => $medico->id, 'type' => 'procedimiento',
            'content' => 'Se me explicó el procedimiento.', 'signed_at' => now()]);
        $order = LabOrder::forceCreate(['study_id' => $study->id, 'patient_id' => $patient->id, 'ordered_by' => $medico->id, 'status' => 'solicitado']);
        $order->items()->create(['test_key' => 'bh', 'test_name' => 'Biometría hemática completa', 'loinc' => '58410-2', 'status' => 'pendiente']);

        return [$medico, $study];
    }

    public function test_seeder_firma_los_ejemplos_con_token_fijo_y_es_idempotente(): void
    {
        Setting::set(SigningDemo::SETTING, false);
        Setting::set(SigningRollout::SETTING, false);
        [$medico, $study] = $this->flagship();

        $this->seed(SignedDocumentsDemoSeeder::class);
        $this->assertTrue(SigningDemo::active());
        $this->assertTrue(SigningRollout::enabledFor($medico->fresh()));
        $this->assertSame($medico->id, $study->fresh()->radiologist_id);
        $types = IssuedDocument::where('study_id', $study->id)->pluck('type')->sort()->values()->all();
        $this->assertSame(['consent', 'discharge_note', 'lab_order', 'medical_certificate', 'prescription'], $types);
        $this->assertTrue(IssuedDocument::where('study_id', $study->id)->get()->every->is_demo);

        $count = IssuedDocument::count();
        $this->seed(SignedDocumentsDemoSeeder::class);
        $this->assertSame($count, IssuedDocument::count(), 'no duplica en cada arranque');
        $this->assertSame(1, SigningCertificate::count());

        foreach (['DemoEjemploNotaEgreso00000000000', 'DemoEjemploSolicitudLab000000000', 'DemoEjemploConsentimiento0000000',
            'DemoEjemploConstancia00000000000', 'DemoEjemploRecetaEgresoGeneral00'] as $token) {
            $this->get('/v/'.$token)->assertOk()->assertSee('Estado: Demostración');
        }

        // Los ejemplos sembrados no se cancelan: su QR debe seguir funcionando para el siguiente visitante.
        $example = IssuedDocument::where('verification_token', 'DemoEjemploNotaEgreso00000000000')->sole();
        $this->actingAs($medico)->postJson(route('signed-documents.cancel', $example), ['reason' => 'Prueba de visitante'])->assertForbidden();
    }

    public function test_seeder_no_hace_nada_con_datos_reales(): void
    {
        Setting::set(SigningDemo::SETTING, false);
        Setting::set(ClinicMode::AJUSTE, true);
        $this->flagship();
        $this->seed(SignedDocumentsDemoSeeder::class);
        $this->assertFalse((bool) Setting::get(SigningDemo::SETTING, false));
        $this->assertSame(0, IssuedDocument::count());
        $this->assertSame(0, SigningCertificate::count());
    }
}
