<?php

namespace Tests\Feature\Security;

use App\Domain\Signing\Services\SigningDemo;
use App\Enums\UserRole;
use App\Models\AccessProfile;
use App\Models\AuditLog;
use App\Models\Doctor;
use App\Models\IssuedDocument;
use App\Models\User;
use Database\Seeders\AccessProfileSeeder;
use Database\Seeders\SignedDocumentsDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Compliance\EfirmaTestContext;
use Tests\TestCase;

/**
 * Revisión de seguridad 2026-11-25 (cierre de abiertos, punto 3, firma H4): la cédula, la
 * especialidad y el nombre que aparecían en un documento firmado con e.firma los DECLARABA el
 * propio médico en su perfil (`PUT /configuracion/efirma/datos`). Un médico general firmaba una
 * receta como psiquiatra con la cédula de otro y la verificación pública la daba por auténtica.
 * Ahora: nombre y RFC salen del certificado; cédula y especialidad, del registro de Médicos que
 * administra el hospital y que está ligado a la cuenta. Sin cédula ahí, no firma como médico.
 *
 * El certificado es el del kit de pruebas del SAT (público). Datos ficticios.
 */
class SigningIssuerCredentialTest extends TestCase
{
    use EfirmaTestContext;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpEfirma();
    }

    protected function tearDown(): void
    {
        \Illuminate\Support\Carbon::setTestNow();
        parent::tearDown();
    }

    private function firmarReceta(string $cookie)
    {
        return $this->signing($cookie)->postJson(route('signed-documents.sign', ['receta', $this->prescription([$this->rx('Paracetamol')])->id]));
    }

    public function test_la_especialidad_y_la_cedula_que_declara_el_medico_no_llegan_a_lo_firmado(): void
    {
        $cookie = $this->unlock();
        // El médico se declara especialista con la cédula de otro.
        $this->doctor->forceFill(['specialty' => 'Psiquiatría', 'specialty_license' => '9999999', 'professional_id' => '0000001'])->save();

        $this->firmarReceta($cookie)->assertOk();

        $emisor = IssuedDocument::firstOrFail()->snapshotData()['issuer'];
        $this->assertSame('1234567', $emisor['cedula'], 'la cédula sale del registro de Médicos');
        $this->assertArrayNotHasKey('especialidad', $emisor);
        $this->assertArrayNotHasKey('cedula_especialidad', $emisor);
        // El nombre es el del certificado, no el de la cuenta.
        $this->assertNotSame('Dra. Prueba Firmante', $emisor['nombre']);
        $this->assertSame(\App\Models\SigningCertificate::firstOrFail()->subject_name, $emisor['nombre']);
        $this->assertSame('AAA010101AAA', $emisor['rfc']);
    }

    public function test_sin_registro_en_medicos_o_sin_cedula_no_firma_como_medico(): void
    {
        $cookie = $this->unlock();
        $registro = Doctor::where('user_id', $this->doctor->id)->firstOrFail();

        $registro->forceFill(['professional_id' => null])->save();
        $this->firmarReceta($cookie)->assertStatus(422)->assertJsonPath('errors.perfil.0', fn ($m) => str_contains($m, 'cédula profesional'));

        $registro->forceFill(['professional_id' => '1234567', 'user_id' => null])->save();
        $this->firmarReceta($cookie)->assertStatus(422)->assertJsonPath('errors.perfil.0', fn ($m) => str_contains($m, 'registro en Médicos'));
        $this->assertSame(0, IssuedDocument::count());
    }

    public function test_la_especialidad_del_registro_exige_su_cedula_y_llega_a_lo_firmado(): void
    {
        $cookie = $this->unlock();
        $registro = Doctor::where('user_id', $this->doctor->id)->firstOrFail();
        $registro->forceFill(['specialty' => 'Cirugía general', 'specialty_license' => null])->save();
        $this->firmarReceta($cookie)->assertStatus(422);

        $registro->forceFill(['specialty_license' => '7654321'])->save();
        $this->firmarReceta($cookie)->assertOk();
        $emisor = IssuedDocument::firstOrFail()->snapshotData()['issuer'];
        $this->assertSame('Cirugía general', $emisor['especialidad']);
        $this->assertSame('7654321', $emisor['cedula_especialidad']);
    }

    public function test_admision_liga_la_cuenta_solo_a_un_rol_que_firma_y_queda_en_bitacora(): void
    {
        $this->seed(AccessProfileSeeder::class);
        $admision = User::factory()->create(['role' => UserRole::RECEPCION, 'active' => true,
            'access_profile_id' => AccessProfile::where('slug', 'admision')->value('id')]);
        $registro = Doctor::forceCreate(['name' => 'Dr. Ficticio Sin Cuenta', 'professional_id' => '5555555', 'active' => true]);
        $medico = $this->user(UserRole::MEDICO, $this->study->branch_id);
        $base = ['name' => $registro->name, 'doctor_type' => 'general', 'active' => true, 'professional_id' => '5555555'];

        // Una cuenta que no firma (la propia de Admisión) no se liga.
        $this->actingAs($admision)->put(route('medicos.update', $registro), $base + ['user_id' => $admision->id])->assertSessionHasErrors('user_id');
        // Una cuenta ya ligada a otro registro, tampoco.
        $this->actingAs($admision)->put(route('medicos.update', $registro), $base + ['user_id' => $this->doctor->id])->assertSessionHasErrors('user_id');

        $this->actingAs($admision)->put(route('medicos.update', $registro), $base + ['user_id' => $medico->id])->assertSessionHasNoErrors();
        $this->assertSame($medico->id, $registro->fresh()->user_id);
        $this->assertSame(1, AuditLog::where('action', 'medico_cuenta_firma')->count());
    }

    public function test_sigue_trabajando_el_medico_demo_en_la_demostracion(): void
    {
        Notification::fake();
        \App\Models\Setting::set(SigningDemo::SETTING, true);
        $medico = User::forceCreate(['name' => 'Dr. Médico Tratante', 'email' => 'medico@his.test', 'password' => bcrypt('x'),
            'role' => UserRole::MEDICO, 'branch_id' => $this->study->branch_id, 'active' => true, 'is_demo' => true]);

        $this->seed(SignedDocumentsDemoSeeder::class);
        $this->seed(SignedDocumentsDemoSeeder::class); // idempotente

        $this->assertSame(1, Doctor::where('user_id', $medico->id)->count());
        $this->assertSame('FICTICIA-3030', Doctor::where('user_id', $medico->id)->value('professional_id'));
        $this->assertSame([], \App\Domain\Signing\Services\SnapshotParts::missingIssuerData($medico->fresh()));

        // Una base demo sembrada ANTES de H4 se arregla sola con la tarea diaria.
        \App\Models\Doctor::where('user_id', $medico->id)->delete();
        config(['services.scheduler.token' => 'token-ficticio']);
        $this->post('/tasks/refresh-demo', [], ['X-Scheduler-Token' => 'token-ficticio'])->assertOk()
            ->assertJsonPath('medico_demo_credencializado', true);
        $this->assertSame('FICTICIA-3030', Doctor::where('user_id', $medico->id)->value('professional_id'));
    }
}
