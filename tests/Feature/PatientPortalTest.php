<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Client;
use App\Models\ClinicalFile;
use App\Models\Patient;
use App\Models\PatientRegistration;
use App\Models\PatientUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Portal del paciente: el paciente se registra solo y Admisión valida.
 *
 * Lo que se cuida: (1) el auto-registro NO crea expedientes; (2) cada cuenta ve solo lo suyo;
 * (3) la sesión del paciente no abre nada del personal; (4) al vincular, a un expediente
 * existente solo se le completan los vacíos; (5) el consentimiento queda asentado.
 */
class PatientPortalTest extends TestCase
{
    use RefreshDatabase;

    private function registrar(array $extra = []): PatientUser
    {
        $this->post('/portal/registro', array_merge([
            'first_name' => 'Paciente', 'paternal_last_name' => 'Prueba', 'maternal_last_name' => 'Portal',
            'birth_date' => '1990-05-10', 'phone_primary' => '6140000001',
            'email' => 'paciente@example.com',
            'password' => 'secreta123', 'password_confirmation' => 'secreta123',
            'acepta_aviso' => true, 'acepta_datos_sensibles' => true,
        ], $extra))->assertRedirect(route('portal.home'));

        return PatientUser::where('email', $extra['email'] ?? 'paciente@example.com')->firstOrFail();
    }

    private function datosCompletos(array $extra = []): array
    {
        return array_merge([
            'first_name' => 'Paciente', 'paternal_last_name' => 'Prueba', 'maternal_last_name' => 'Portal',
            'birth_date' => '1990-05-10', 'gender' => 'F', 'phone_primary' => '6140000001',
            'street' => 'Calle Uno', 'ext_number' => '10', 'neighborhood' => 'Centro', 'zip' => '31000',
            'municipality' => 'Chihuahua', 'state' => 'Chihuahua', 'education' => 'Licenciatura',
            'allergies' => [['substance' => 'Penicilina', 'reaction' => 'Ronchas']],
            'questionnaire' => [
                'heredofamiliares' => 'Madre con diabetes',
                'personales_patologicos' => ['cirugias_previas' => ['v' => 'si', 'detail' => 'Apendicectomía']],
                'diagnosticos' => 'esto no lo contesta el paciente',
            ],
            'wants_invoice' => true, 'tax_id' => 'XAXX010101000', 'legal_name' => 'PACIENTE PRUEBA',
            'tax_system' => '605', 'tax_zip' => '31000', 'cfdi_use' => 'D01',
        ], $extra);
    }

    public function test_el_registro_crea_cuenta_y_pre_registro_pero_no_expediente(): void
    {
        $cuenta = $this->registrar();

        $this->assertAuthenticatedAs($cuenta, 'patient');
        $this->assertGuest('web');
        $this->assertSame(0, Patient::count(), 'El auto-registro no debe abrir expedientes.');

        $reg = $cuenta->registration;
        $this->assertSame('borrador', $reg->status);
        $this->assertNotNull($reg->privacy_accepted_at);
        $this->assertTrue(AuditLog::where('action', 'PATIENT_PORTAL_ACCOUNT_CREATED')->exists());
    }

    public function test_sin_consentimiento_expreso_no_hay_cuenta(): void
    {
        $this->post('/portal/registro', [
            'first_name' => 'A', 'paternal_last_name' => 'B', 'birth_date' => '1990-01-01',
            'phone_primary' => '6140000000', 'email' => 'x@example.com',
            'password' => 'secreta123', 'password_confirmation' => 'secreta123',
            'acepta_aviso' => true,
        ])->assertSessionHasErrors('acepta_datos_sensibles');

        $this->assertSame(0, PatientUser::count());
    }

    public function test_el_portal_pide_su_propia_sesion_y_no_abre_el_sistema(): void
    {
        $this->get('/portal')->assertRedirect(route('portal.login'));

        $this->registrar();
        $this->get('/portal')->assertOk();
        // La sesión del paciente no es sesión del personal.
        $this->get('/patients')->assertRedirect(route('login'));
    }

    public function test_entrar_con_correo_y_contrasena(): void
    {
        $this->registrar();
        $this->post('/portal/salir');
        $this->assertGuest('patient');

        $this->post('/portal/entrar', ['email' => 'paciente@example.com', 'password' => 'mala'])
            ->assertSessionHasErrors('email');
        $this->post('/portal/entrar', ['email' => 'PACIENTE@example.com', 'password' => 'secreta123'])
            ->assertRedirect(route('portal.home'));
        $this->assertAuthenticated('patient');
    }

    public function test_enviar_exige_lo_minimo_y_sanea_el_cuestionario(): void
    {
        $cuenta = $this->registrar();

        $this->post('/portal/mis-datos/enviar', ['first_name' => 'Paciente'])->assertSessionHas('error');
        $this->assertSame('borrador', $cuenta->registration->fresh()->status);

        $this->post('/portal/mis-datos/enviar', $this->datosCompletos())->assertSessionHas('success');
        $reg = $cuenta->registration->fresh();
        $this->assertSame('enviado', $reg->status);
        $this->assertSame('Madre con diabetes', $reg->questionnaire['heredofamiliares']);
        $this->assertArrayNotHasKey('diagnosticos', $reg->questionnaire, 'El diagnóstico es del médico.');
        $this->assertSame('Calle Uno 10, Col. Centro, C.P. 31000', $reg->composedAddress());
    }

    public function test_cada_quien_ve_solo_sus_estudios(): void
    {
        Storage::fake('local');
        config(['filesystems.uploads_disk' => 'local']);

        $this->registrar();
        $subido = $this->post('/portal/estudios', [
            'kind' => 'laboratorio', 'title' => 'Biometría',
            'file' => UploadedFile::fake()->create('bh.pdf', 100, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertCreated()->json();
        $this->get("/portal/estudios/{$subido['id']}")->assertOk();
        $this->post('/portal/salir');

        $this->registrar(['email' => 'otra@example.com']);
        $this->get("/portal/estudios/{$subido['id']}")->assertNotFound();
        $this->deleteJson("/portal/estudios/{$subido['id']}")->assertNotFound();
    }

    public function test_admision_abre_expediente_con_alergias_estudios_y_datos_fiscales(): void
    {
        Storage::fake('local');
        config(['filesystems.uploads_disk' => 'local']);
        $cuenta = $this->registrar();
        $this->post('/portal/estudios', [
            'kind' => 'imagen', 'title' => 'Ultrasonido',
            'file' => UploadedFile::fake()->image('us.jpg'),
        ], ['Accept' => 'application/json'])->assertCreated();
        $this->post('/portal/mis-datos/enviar', $this->datosCompletos());
        $reg = $cuenta->registration->fresh();

        $admin = User::factory()->create(['role' => UserRole::ADMIN]);
        $this->actingAs($admin)->get('/pre-registros')->assertOk();
        $this->actingAs($admin)->get("/pre-registros/{$reg->id}")->assertOk();
        $this->actingAs($admin)->post("/pre-registros/{$reg->id}/crear-expediente")->assertRedirect();

        $reg->refresh();
        $this->assertSame('vinculado', $reg->status);
        $p = Patient::findOrFail($reg->patient_id);
        $this->assertSame('Prueba', $p->paternal_last_name);
        $this->assertSame('Calle Uno 10, Col. Centro, C.P. 31000', $p->address);
        $this->assertSame(['Penicilina'], $p->allergies()->pluck('substance')->all());
        $this->assertSame(1, ClinicalFile::where('patient_id', $p->id)->count());
        $this->assertTrue(Client::where('patient_id', $p->id)->where('tax_id', 'XAXX010101000')->exists());

        // Vinculado: ya no se edita desde el portal, pero los estudios nuevos entran al expediente.
        $this->post('/portal/mis-datos', ['first_name' => 'Otro'])->assertStatus(405);
        $this->put('/portal/mis-datos', ['first_name' => 'Otro'])->assertSessionHas('error');
        $this->post('/portal/estudios', [
            'kind' => 'laboratorio', 'title' => 'Química', 'file' => UploadedFile::fake()->create('q.pdf', 50, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertCreated();
        $this->assertSame(2, ClinicalFile::where('patient_id', $p->id)->count());
    }

    public function test_unir_a_expediente_existente_solo_completa_vacios(): void
    {
        $existente = Patient::create([
            'first_name' => 'Nombre Original', 'paternal_last_name' => 'Prueba', 'gender' => 'F',
            'birth_date' => '1990-05-10', 'state' => 'Chihuahua', 'municipality' => 'Chihuahua',
            'phone_primary' => '6149999999',
        ]);
        $cuenta = $this->registrar();
        $this->post('/portal/mis-datos/enviar', $this->datosCompletos());
        $reg = $cuenta->registration->fresh();

        $admin = User::factory()->create(['role' => UserRole::ADMIN]);
        $show = $this->actingAs($admin)->get("/pre-registros/{$reg->id}")->assertOk();
        $this->assertSame($existente->id, $show->viewData('page')['props']['candidatos'][0]['id']);

        $this->actingAs($admin)->post("/pre-registros/{$reg->id}/vincular", ['patient_id' => $existente->id])->assertRedirect();

        $existente->refresh();
        $this->assertSame('Nombre Original', $existente->first_name, 'No se pisa lo que ya tenía.');
        $this->assertSame('6149999999', $existente->phone_primary);
        $this->assertSame('Calle Uno 10, Col. Centro, C.P. 31000', $existente->address, 'Se completa lo vacío.');
        $this->assertSame($existente->id, $reg->fresh()->patient_id);
    }

    public function test_la_historia_clinica_sale_precargada_con_el_cuestionario(): void
    {
        $cuenta = $this->registrar();
        $this->post('/portal/mis-datos/enviar', $this->datosCompletos());
        $reg = $cuenta->registration->fresh();
        $admin = User::factory()->create(['role' => UserRole::ADMIN]);
        $this->actingAs($admin)->post("/pre-registros/{$reg->id}/crear-expediente");
        $reg->refresh();

        $study = \App\Models\Study::factory()->create(['patient_id' => $reg->patient_id]);
        $json = $this->actingAs($admin)->getJson("/studies/{$study->id}/clinical-history/prefill")->assertOk()->json();

        $this->assertSame('Madre con diabetes', $json['structured']['heredofamiliares']);
        $this->assertSame('si', $json['structured']['personales_patologicos']['cirugias_previas']['v']);
        $this->assertSame('Licenciatura', $json['structured']['generales']['escolaridad']);
        $this->assertStringContainsString('portal', $json['source']);
    }

    public function test_devolver_al_paciente_con_nota(): void
    {
        $cuenta = $this->registrar();
        $this->post('/portal/mis-datos/enviar', $this->datosCompletos());
        $reg = $cuenta->registration->fresh();

        $admin = User::factory()->create(['role' => UserRole::ADMIN]);
        $this->actingAs($admin)->post("/pre-registros/{$reg->id}/devolver", ['review_notes' => 'Falta tu CURP'])->assertRedirect();
        $this->assertSame('rechazado', $reg->fresh()->status);
        $this->assertSame(0, Patient::count());
    }

    public function test_los_errores_regresan_al_portal_aunque_no_haya_referer(): void
    {
        // El portal manda no-referrer: sin esto, un error devolvía al paciente a otra página.
        $this->get('/portal/entrar');
        $this->post('/portal/registro', ['email' => 'no-es-correo'])->assertRedirect(route('portal.register'));

        $this->registrar();
        $this->put('/portal/mis-datos', ['zip' => '12'])->assertRedirect(route('portal.home'));
        $this->post('/portal/mis-datos/enviar', [])->assertRedirect(route('portal.home'));
    }
}
