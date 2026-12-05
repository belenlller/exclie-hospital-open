<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\AiRecharge;
use App\Models\AuditLog;
use App\Models\ClinicalPhoto;
use App\Models\Study;
use App\Models\Branch;
use App\Models\CredentialRequest;
use App\Models\DemoVisit;
use App\Models\LoyaltyCard;
use App\Models\LoyaltyReason;
use App\Models\MarketingPage;
use App\Models\Patient;
use App\Models\PatientUser;
use App\Models\RoleViewSetting;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Revisión de seguridad 2026-11-25, tercera tanda: FORMULARIOS PÚBLICOS, MARKETING, LEALTAD,
 * CRÉDITOS DE IA, VISITAS A LA DEMO Y SOLICITUDES DE CREDENCIALIZACIÓN.
 *
 *  · A1: el portal guardaba el tipo de archivo que declaraba el navegador y lo servía en línea:
 *    un PDF políglota declarado `text/html` corría su script en la sesión de Admisión.
 *  · A2: con el acceso rápido «Admisión», cualquiera generaba la contraseña temporal del portal
 *    de una persona registrada y entraba como ella.
 *  · A3: el acceso rápido «Administrador» veía la IP completa de los visitantes reales.
 *  · M4: una cuenta demo publicaba texto arbitrario en `/mk/ver/{slug}` del dominio del hospital.
 *  · M5: el Capturista («solo agregar») creaba y destruía puntos de lealtad (pasivo).
 *  · M6: el Administrador demo se acreditaba créditos de IA sin tope ni bitácora.
 *  · B1/B2: la ficha de una solicitud mandaba los documentos bancarios a quien no ve bancarios y
 *    el documento de la CURP lo descargaba cualquiera que viera Médicos.
 *  · B7: la ruta vieja `/creditos-ia` no llevaba el candado de vista de la nueva.
 *
 * Datos ficticios.
 */
class PublicFormsDemoContainmentTest extends TestCase
{
    use RefreshDatabase;

    private Branch $unidad;

    private static int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setAccessible(true);
        $prop->setValue(null, null);
        $this->unidad = Branch::factory()->create(['name' => 'Unidad ficticia']);
        Storage::fake((string) config('filesystems.uploads_disk', 'local'));
    }

    private function cuenta(UserRole $rol, bool $demo = false): User
    {
        return User::forceCreate([
            'name' => 'Cuenta ficticia '.(++self::$n), 'email' => 'c'.self::$n.'@ejemplo.test',
            'password' => bcrypt('secreto-ficticio'), 'role' => $rol, 'branch_id' => $this->unidad->id,
            'is_demo' => $demo, 'active' => true,
        ]);
    }

    private function subida(string $contenido, string $nombre, string $mimeCliente): UploadedFile
    {
        $ruta = tempnam(sys_get_temp_dir(), 'pol');
        file_put_contents($ruta, $contenido);

        return new UploadedFile($ruta, $nombre, $mimeCliente, null, true);
    }

    private function registrarPaciente(string $email = 'paciente@ejemplo.test'): void
    {
        $this->post('/portal/registro', [
            'first_name' => 'Paciente', 'paternal_last_name' => 'Ficticio', 'maternal_last_name' => 'Prueba',
            'birth_date' => '1990-05-10', 'phone_primary' => '6140000001', 'email' => $email,
            'password' => 'secreta123', 'password_confirmation' => 'secreta123',
            'acepta_aviso' => true, 'acepta_datos_sensibles' => true,
        ]);
    }

    // ── A1 ───────────────────────────────────────────────────────────────────────────

    public function test_un_archivo_del_portal_se_sirve_con_su_tipo_real_y_no_el_declarado(): void
    {
        $this->registrarPaciente();
        $html = $this->post('/portal/estudios', ['kind' => 'laboratorio', 'title' => 'Biometría',
            'file' => $this->subida("%PDF-1.4\n<html><body><script>alert(document.domain)</script></body></html>", 'estudio.pdf', 'text/html'),
        ])->assertStatus(201)->json('id');
        $js = $this->post('/portal/estudios', ['kind' => 'imagen', 'title' => 'Placa',
            'file' => $this->subida("RIFF=1//WEBPVP8 \nalert(document.domain);//", 'placa.webp', 'text/javascript'),
        ])->assertStatus(201)->json('id');

        $propia = $this->get("/portal/estudios/{$html}");
        $this->assertStringStartsNotWith('text/html', (string) $propia->headers->get('Content-Type'));

        $reg = PatientUser::where('email', 'paciente@ejemplo.test')->firstOrFail()->registration;
        $reg->forceFill(['status' => 'enviado', 'submitted_at' => now()])->save();
        $this->post('/portal/salir');

        $recepcion = $this->cuenta(UserRole::RECEPCION);
        $r1 = $this->actingAs($recepcion)->get("/pre-registros/{$reg->id}/archivos/{$html}")->assertOk();
        $this->assertSame('application/pdf', $r1->headers->get('Content-Type'));
        $r2 = $this->actingAs($recepcion)->get("/pre-registros/{$reg->id}/archivos/{$js}")->assertOk();
        $this->assertStringStartsNotWith('text/javascript', (string) $r2->headers->get('Content-Type'));
        $this->assertSame('nosniff', $r2->headers->get('X-Content-Type-Options'));
    }

    // ── A2 ───────────────────────────────────────────────────────────────────────────

    public function test_admision_demo_no_genera_la_contrasena_del_portal_y_la_real_si(): void
    {
        $this->registrarPaciente();
        $reg = PatientUser::where('email', 'paciente@ejemplo.test')->firstOrFail()->registration;
        $this->post('/portal/salir');

        $this->actingAs($this->cuenta(UserRole::RECEPCION, true))->post("/pre-registros/{$reg->id}/contrasena")->assertForbidden();
        $this->assertSame(0, AuditLog::where('action', 'PATIENT_PORTAL_PASSWORD_RESET')->count());

        $this->actingAs($this->cuenta(UserRole::RECEPCION))->post("/pre-registros/{$reg->id}/contrasena")->assertRedirect();
        $this->assertSame(1, AuditLog::where('action', 'PATIENT_PORTAL_PASSWORD_RESET')->count());
    }

    // ── A3 ───────────────────────────────────────────────────────────────────────────

    public function test_el_administrador_demo_ve_las_visitas_sin_la_ip_completa(): void
    {
        DemoVisit::create([
            'visitor_id' => (string) Str::uuid(), 'ip' => '198.51.100.23', 'browser' => 'Chrome', 'os' => 'Windows',
            'device' => 'Computadora', 'started_at' => now(), 'last_seen_at' => now(), 'page_count' => 1, 'modules' => ['login'],
        ]);

        $this->actingAs($this->cuenta(UserRole::ADMIN, true))->get('/visitas-demo')->assertOk()
            ->assertInertia(fn ($p) => $p->where('visits.0.ip', '198.51.100.x'));
        $this->actingAs($this->cuenta(UserRole::ADMIN))->get('/visitas-demo')->assertOk()
            ->assertInertia(fn ($p) => $p->where('visits.0.ip', '198.51.100.23'));
    }

    // ── M4 ───────────────────────────────────────────────────────────────────────────

    public function test_una_cuenta_demo_no_publica_paginas_de_marketing(): void
    {
        $this->actingAs($this->cuenta(UserRole::ADMIN, true))->post('/marketing', [
            'title' => 'Aviso ficticio', 'content' => 'Deposite a la CLABE ficticia.', 'active' => true,
        ])->assertSessionHasNoErrors();
        $pagina = MarketingPage::firstOrFail();
        $this->assertFalse((bool) $pagina->active);
        auth()->logout();
        $this->get("/mk/ver/{$pagina->slug}")->assertNotFound();

        $this->actingAs($this->cuenta(UserRole::ADMIN))->post('/marketing', [
            'title' => 'Campaña real ficticia', 'content' => 'Texto.', 'active' => true,
        ])->assertSessionHasNoErrors();
        $this->assertTrue((bool) MarketingPage::where('title', 'Campaña real ficticia')->value('active'));
    }

    // ── M5 ───────────────────────────────────────────────────────────────────────────

    public function test_el_capturista_no_mueve_puntos_y_el_administrativo_si(): void
    {
        $tarjeta = LoyaltyCard::create(['patient_id' => Patient::factory()->create()->id, 'active' => true, 'issued_on' => now()->toDateString(), 'origin' => 'prueba']);
        $motivo = LoyaltyReason::create(['name' => 'Cortesía ficticia', 'sign' => LoyaltyReason::SIGN_AMBOS, 'active' => true, 'sort' => 1]);

        $this->actingAs($this->cuenta(UserRole::CAPTURISTA))->post("/tarjetas-admin/{$tarjeta->id}/ajuste", ['points' => 500, 'reason_id' => $motivo->id])->assertForbidden();
        $this->actingAs($this->cuenta(UserRole::CAPTURISTA))->post("/tarjetas-admin/{$tarjeta->id}/baja", ['reason' => 'ficticio'])->assertForbidden();
        $this->assertTrue((bool) $tarjeta->fresh()->active);

        $this->actingAs($this->cuenta(UserRole::ADMINISTRATIVO))->post("/tarjetas-admin/{$tarjeta->id}/ajuste", ['points' => 50, 'reason_id' => $motivo->id])
            ->assertSessionHasNoErrors();
    }

    // ── M6 ───────────────────────────────────────────────────────────────────────────

    public function test_la_demo_no_se_regala_creditos_y_la_recarga_real_tiene_tope_y_rastro(): void
    {
        $this->actingAs($this->cuenta(UserRole::ADMIN, true))->post('/ai-credits/recharge', ['credits' => 99999999, 'reason' => 'regalo'])->assertForbidden();
        $this->assertSame(0, AiRecharge::count());

        $admin = $this->cuenta(UserRole::ADMIN);
        $this->actingAs($admin)->post('/ai-credits/recharge', ['credits' => 99999999])->assertSessionHasErrors('credits');
        $this->actingAs($admin)->post('/ai-credits/recharge', ['credits' => 500, 'amount_mxn' => 100, 'reason' => 'Compra ficticia'])
            ->assertSessionHasNoErrors();
        $this->assertSame(1, AiRecharge::count());
        $this->assertSame($admin->id, AuditLog::where('action', 'AI_CREDITS_RECHARGE')->value('user_id'));
    }

    // ── B1 + B2 ──────────────────────────────────────────────────────────────────────

    public function test_la_solicitud_no_manda_documentos_sensibles_a_quien_no_ve_bancarios(): void
    {
        $disco = Storage::disk((string) config('filesystems.uploads_disk', 'local'));
        $disco->put('credential-requests/1/clabe.pdf', '%PDF-1.4 ficticio');
        $disco->put('credential-requests/1/curp.pdf', '%PDF-1.4 ficticio');
        $s = CredentialRequest::forceCreate([
            'kind' => 'medico', 'status' => 'pendiente', 'name' => 'Médico Ficticio', 'email' => 'medico@ejemplo.test',
            'curp' => 'AAAA900101HCHXXX01', 'bank_clabe' => '012345678901234567', 'submitted_at' => now(),
        ]);
        $s->documents()->create(['type' => 'caratula_bancaria', 'file_path' => 'credential-requests/1/clabe.pdf', 'original_name' => 'clabe.pdf', 'mime' => 'application/pdf', 'size_bytes' => 10]);
        $curp = $s->documents()->create(['type' => 'curp', 'file_path' => 'credential-requests/1/curp.pdf', 'original_name' => 'curp.pdf', 'mime' => 'application/pdf', 'size_bytes' => 10]);
        $enfermeria = $this->cuenta(UserRole::ENFERMERIA);

        $this->actingAs($enfermeria)->get("/medicos/solicitudes/{$s->id}")->assertOk()
            ->assertInertia(fn ($p) => $p->missing('solicitud.documents')->where('documentos', fn ($d) => collect($d)->pluck('type')->intersect(['caratula_bancaria', 'curp'])->isEmpty()));
        $this->actingAs($enfermeria)->get("/medicos/solicitudes/{$s->id}/documentos/{$curp->id}")->assertForbidden();

        // Quien ve bancarios (administrador) sigue descargándolo.
        $this->actingAs($this->cuenta(UserRole::ADMIN))->get("/medicos/solicitudes/{$s->id}/documentos/{$curp->id}")->assertOk();
    }

    // ── A1 (fotos clínicas) ──────────────────────────────────────────────────────────

    public function test_una_foto_clinica_se_sirve_con_su_tipo_real(): void
    {
        $estudio = Study::factory()->create(['branch_id' => $this->unidad->id]);
        Storage::disk((string) config('filesystems.uploads_disk'))->put('clinical-photos/x.jpg', "%PDF-1.4\n<html><script>alert(1)</script></html>");
        $foto = ClinicalPhoto::forceCreate([
            'study_id' => $estudio->id, 'patient_id' => $estudio->patient_id, 'category' => 'preqx',
            'path' => 'clinical-photos/x.jpg', 'original_name' => 'x.jpg', 'mime' => 'text/html', 'size' => 40,
        ]);

        $r = $this->actingAs($this->cuenta(UserRole::ADMIN))->get("/photos/{$foto->id}/file")->assertOk();
        $this->assertStringStartsNotWith('text/html', (string) $r->headers->get('Content-Type'));
    }

    // ── B7 ───────────────────────────────────────────────────────────────────────────

    public function test_la_ruta_vieja_de_creditos_lleva_el_mismo_candado_de_vista(): void
    {
        $capturista = $this->cuenta(UserRole::CAPTURISTA);
        RoleViewSetting::create(['role' => UserRole::CAPTURISTA->value, 'view_key' => 'menu.creditos', 'capability' => 'ver', 'enabled' => false]);

        // `view:` responde 404 (la pantalla apagada no anuncia que existe); las dos rutas igual.
        $this->actingAs($capturista)->get('/ai-credits')->assertNotFound();
        $this->actingAs($capturista)->get('/creditos-ia')->assertNotFound();
    }
}
