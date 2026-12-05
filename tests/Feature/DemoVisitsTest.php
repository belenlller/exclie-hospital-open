<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Http\Controllers\Signing\PublicDocumentVerificationController;
use App\Models\DemoVisit;
use App\Models\Setting;
use App\Models\User;
use App\Support\ClinicMode;
use App\Support\DemoVisits\DemoVisitTracker;
use App\Support\DemoVisits\UserAgentSummary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * VISITAS A LA DEMOSTRACIÓN — «¿puedes poner algo para saber cuándo entra alguien a ver el
 * sistema?» (20-oct-2026). Se prueba lo que responde esa pregunta: que la visita
 * queda registrada con puesto, dispositivo y QR, y que el id anónimo reconoce a quien regresa; que sale la línea `DEMO_VISITA`
 * de la que cuelga la alerta por correo; y que con datos reales no se registra nada.
 */
class DemoVisitsTest extends TestCase
{
    use RefreshDatabase;

    private const CHROME = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36';

    private const IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1';

    private string $logFile;

    protected function setUp(): void
    {
        parent::setUp();
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setAccessible(true);
        $prop->setValue(null, null);

        // El canal REAL de PROD (`stderr`, mismo formateador), apuntado a un archivo para leer la línea tal cual sale.
        $this->logFile = tempnam(sys_get_temp_dir(), 'demo-visitas');
        config(['logging.default' => 'stderr', 'logging.channels.stderr.handler_with.stream' => $this->logFile]);
        Log::forgetChannel('stderr');
    }

    protected function tearDown(): void
    {
        @unlink($this->logFile);
        parent::tearDown();
    }

    private function browser(string $ua = self::CHROME): static
    {
        return $this->withHeaders(['User-Agent' => $ua]);
    }

    private function logLines(): array
    {
        return array_values(array_filter(
            file($this->logFile, FILE_IGNORE_NEW_LINES) ?: [],
            fn ($l) => str_contains($l, DemoVisitTracker::LOG_MESSAGE),
        ));
    }

    private function user(UserRole $role, string $email): User
    {
        return User::forceCreate([
            'name' => 'Demo '.$role->label(), 'email' => $email, 'password' => Hash::make('password'),
            'role' => $role, 'active' => true, 'is_demo' => true,
        ]);
    }

    // ── Registro en demostración / nada con datos reales ─────────────────────────

    public function test_en_demostracion_registra_la_visita_con_dispositivo_ip_y_modulo(): void
    {
        $res = $this->browser(self::IPHONE)->get('/');

        $res->assertOk()->assertCookie('demo_vid');
        $visit = DemoVisit::sole();
        $this->assertTrue(Str::isUuid($visit->visitor_id));
        $this->assertSame($visit->visitor_id, $res->getCookie('demo_vid')->getValue());
        $this->assertSame(['Celular', 'iOS', 'Safari'], [$visit->device, $visit->os, $visit->browser]);
        $this->assertSame('127.0.0.1', $visit->ip);
        $this->assertSame(['login'], $visit->modules);
        $this->assertSame(1, $visit->page_count);

        $cookie = $res->getCookie('demo_vid', false);
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertTrue($cookie->isSecure());
        $this->assertSame('lax', $cookie->getSameSite());
    }

    public function test_con_clinic_live_no_registra_nada_ni_pone_cookies(): void
    {
        Setting::set(ClinicMode::AJUSTE, true);

        $this->browser()->get('/')->assertOk()->assertCookieMissing('demo_vid');

        $this->assertSame(0, DemoVisit::count());
        $this->assertSame([], $this->logLines());
    }

    // ── Id anónimo de visitante (sin enlaces personalizados) ─────────────────────

    public function test_el_id_anonimo_reconoce_al_navegador_que_regresa(): void
    {
        $res = $this->browser()->get('/');
        $vid = $res->getCookie('demo_vid')->getValue();

        // Días después vuelve el mismo navegador: la cookie no se reemplaza y avisa que regresa.
        $this->travel(3)->days();
        $this->browser()->withCookie('demo_vid', $vid)->get('/login')->assertOk()->assertCookieMissing('demo_vid');

        $this->assertSame([$vid, $vid], DemoVisit::orderBy('id')->pluck('visitor_id')->all());
        $this->assertStringContainsString('"visita_numero":2', $this->logLines()[1]);
    }

    public function test_un_id_de_visitante_alterado_se_reemplaza(): void
    {
        $this->browser()->withCookie('demo_vid', 'no-es-un-uuid')->get('/')->assertCookie('demo_vid');

        $this->assertTrue(Str::isUuid(DemoVisit::sole()->visitor_id));
    }

    // ── Exclusiones ──────────────────────────────────────────────────────────────

    public function test_excluye_up_tasks_bots_y_sondas(): void
    {
        $this->browser()->get('/up')->assertOk()->assertCookieMissing('demo_vid');
        $this->browser()->post('/tasks/refresh-demo')->assertForbidden();
        $this->browser()->get('/tasks/refresh-demo');
        $this->browser('WhatsApp/2.23.20.0 A')->get('/')->assertCookieMissing('demo_vid');
        $this->browser('GoogleHC/1.0')->get('/')->assertCookieMissing('demo_vid');
        $this->browser('Google-Cloud-Scheduler')->get('/');
        $this->browser('Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)')->get('/');
        $this->get('/'); // cliente sin user-agent de navegador

        $this->assertSame(0, DemoVisit::count());
    }

    public function test_este_navegador_excluido_no_se_registra(): void
    {
        $this->browser()->withCookie('demo_vno', '1')->get('/')->assertOk()->assertCookieMissing('demo_vid');

        $this->assertSame(0, DemoVisit::count());
    }

    // ── Una visita = actividad sin silencios de más de 30 min ────────────────────

    public function test_una_visita_nueva_empieza_despues_de_30_minutos_sin_actividad(): void
    {
        $vid = (string) Str::uuid();

        $this->browser()->withCookie('demo_vid', $vid)->get('/');
        $this->travel(20)->minutes();
        $this->browser()->withCookie('demo_vid', $vid)->get('/registro');

        $this->assertSame(1, DemoVisit::count());
        $this->assertSame(2, DemoVisit::sole()->page_count);
        $this->assertSame(['login', 'registro'], DemoVisit::sole()->modules);

        $this->travel(31)->minutes();
        $this->browser()->withCookie('demo_vid', $vid)->get('/');

        $this->assertSame(2, DemoVisit::count());
        $this->assertSame([2, 1], DemoVisit::orderBy('id')->pluck('page_count')->all());
        $this->assertSame(1, DemoVisit::distinct()->count('visitor_id'));
    }

    // ── Login, QR y la línea DEMO_VISITA ─────────────────────────────────────────

    public function test_el_login_actualiza_el_puesto_y_avisa_una_sola_vez(): void
    {
        $this->user(UserRole::MEDICO, 'medico@his.test');
        $vid = (string) Str::uuid();

        $this->browser()->withCookie('demo_vid', $vid)->get('/')->assertOk();
        $this->browser()->withCookie('demo_vid', $vid)->post('/login', ['email' => 'medico@his.test', 'password' => 'password'])
            ->assertRedirect('/dashboard');
        $this->browser()->withCookie('demo_vid', $vid)->get('/entrenamiento')->assertOk();
        $this->browser()->withCookie('demo_vid', $vid)->get('/configuracion')->assertOk();

        $visit = DemoVisit::sole();
        $this->assertSame('medico@his.test', $visit->user_email);
        $this->assertSame(UserRole::MEDICO->label(), $visit->role);
        $this->assertNotNull($visit->logged_in_at);
        $this->assertSame(['login', 'entrenamiento', 'configuracion'], $visit->modules);

        $lines = $this->logLines();
        $this->assertCount(2, $lines, 'inicio + login; las páginas siguientes no vuelven a avisar');
        $this->assertStringContainsString('"evento":"inicio"', $lines[0]);
        $this->assertStringContainsString('"visita_numero":1', $lines[0]);
        $this->assertStringContainsString('"evento":"login"', $lines[1]);
        $this->assertStringContainsString('"puesto":"'.UserRole::MEDICO->label().'"', $lines[1]);
    }

    public function test_la_linea_demo_visita_sale_en_una_sola_linea_de_texto_con_el_formato_de_stderr(): void
    {
        $this->browser(self::IPHONE)->get('/');

        $lines = $this->logLines();
        $this->assertCount(1, $lines);
        // Así llega a Cloud Logging como textPayload: «[fecha] production.INFO: DEMO_VISITA {json}».
        $this->assertMatchesRegularExpression(
            '/^\[\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\] testing\.INFO: DEMO_VISITA \{"evento":"inicio","nueva_visita":true,"visitante":"[0-9a-f]{8}","visita_numero":1,"dispositivo":"Celular","sistema":"iOS","navegador":"Safari","visita":\d+\} ?$/',
            $lines[0],
        );
    }

    public function test_el_escaneo_del_qr_queda_registrado_y_avisa(): void
    {
        // El documento firmado real necesita toda la e.firma sembrada; aquí basta con que /v/ responda.
        $this->mock(PublicDocumentVerificationController::class)
            ->shouldReceive('show')->andReturn(response('<html>verificado</html>'));
        $vid = (string) Str::uuid();

        $this->browser()->withCookie('demo_vid', $vid)->get('/');
        $this->browser()->withCookie('demo_vid', $vid)->get('/v/DemoEjemploNotaEgreso00000000000')->assertOk();
        $this->browser()->withCookie('demo_vid', $vid)->get('/v/DemoEjemploConstancia00000000000')->assertOk();
        $this->browser()->withCookie('demo_vid', $vid)->get('/v/x7Kp92aaaaaaaaaaaaaaaaaaaaaaaaaa')->assertOk();

        $visit = DemoVisit::sole();
        $this->assertSame([
            '/v/DemoEjemploNotaEgreso00000000000',
            '/v/DemoEjemploConstancia00000000000',
            '/v/x7Kp92…', // un token que no es ejemplo sembrado no se guarda completo
        ], $visit->documents);
        $this->assertSame(['login', 'v'], $visit->modules);

        $lines = $this->logLines();
        $this->assertCount(2, $lines, 'inicio + PRIMER qr');
        $this->assertStringContainsString('"evento":"qr"', $lines[1]);
        $this->assertStringContainsString('"ruta_qr":"/v/DemoEjemploNotaEgreso00000000000"', $lines[1]);
    }

    public function test_una_visita_que_empieza_por_el_qr_deja_una_sola_linea(): void
    {
        $this->mock(PublicDocumentVerificationController::class)
            ->shouldReceive('show')->andReturn(response('<html>verificado</html>'));

        $this->browser(self::IPHONE)->get('/v/DemoEjemploNotaEgreso00000000000')->assertOk();

        $lines = $this->logLines();
        $this->assertCount(1, $lines);
        $this->assertStringContainsString('"evento":"qr","nueva_visita":true', $lines[0]);
    }

    // ── Panel ────────────────────────────────────────────────────────────────────

    public function test_el_panel_solo_lo_ve_el_administrador(): void
    {
        $admin = $this->user(UserRole::ADMIN, 'admin@his.test');
        $medico = $this->user(UserRole::MEDICO, 'medico@his.test');
        $vid = (string) Str::uuid();
        DemoVisit::create(['visitor_id' => $vid, 'role' => 'Médico', 'device' => 'Computadora',
            'started_at' => now()->subDays(2), 'last_seen_at' => now()->subDays(2), 'page_count' => 1, 'modules' => ['login'], 'documents' => []]);
        DemoVisit::create(['visitor_id' => $vid, 'role' => 'Médico', 'device' => 'Computadora',
            'started_at' => now(), 'last_seen_at' => now()->addMinutes(12), 'page_count' => 5, 'modules' => ['login', 'patients'], 'documents' => []]);

        $this->get('/visitas-demo')->assertRedirect('/');
        $this->actingAs($medico)->get('/visitas-demo')->assertForbidden();
        $this->actingAs($medico)->get('/configuracion')->assertInertia(fn ($p) => $p->where('auth.views', fn ($v) => ($v['menu.visitas_demo'] ?? false) === false));

        $this->actingAs($admin)->get('/visitas-demo')->assertOk()->assertInertia(fn ($p) => $p
            ->component('DemoVisits', false) // false: Inertia busca en js/pages (minúsculas); en Linux no existe y la página vive en Pages
            ->has('visits', 2)
            ->where('visits.0.visit_number', 2) // la más reciente arriba: el mismo navegador regresó
            ->where('visits.1.visit_number', 1)
            ->where('visits.0.minutes', 12)
            ->where('visits.0.modules', ['Inicio de sesión', 'Pacientes'])
            ->where('summary.today', 1)
            ->where('summary.week', 2)
            ->where('summary.unique_week', 1)
            ->where('tracking.active', true));

        // Abrir el panel no cuenta como visita (ni dispara la alerta).
        $this->browser()->actingAs($admin)->get('/visitas-demo')->assertOk();
        $this->assertSame(2, DemoVisit::count());
    }

    public function test_el_admin_puede_excluir_su_navegador(): void
    {
        $admin = $this->user(UserRole::ADMIN, 'admin@his.test');

        $this->actingAs($admin)->post('/visitas-demo/este-navegador', ['excluir' => true])->assertCookie('demo_vno', '1');
        $this->actingAs($admin)->post('/visitas-demo/este-navegador', ['excluir' => false])->assertCookieExpired('demo_vno');
    }

    // ── Retención ────────────────────────────────────────────────────────────────

    public function test_la_retencion_borra_las_visitas_viejas(): void
    {
        config(['demo_visits.retention_days' => 90]);
        DemoVisit::create(['visitor_id' => (string) Str::uuid(), 'started_at' => now()->subDays(100), 'last_seen_at' => now()->subDays(100), 'page_count' => 1]);
        DemoVisit::create(['visitor_id' => (string) Str::uuid(), 'started_at' => now()->subDays(10), 'last_seen_at' => now()->subDays(10), 'page_count' => 1]);

        $this->artisan('demo-visits:prune')->assertSuccessful();

        $this->assertSame(1, DemoVisit::count());
    }

    public function test_el_login_de_la_demo_avisa_del_registro(): void
    {
        $this->get('/')->assertInertia(fn ($p) => $p->where('demoVisitNotice', true));

        Setting::set(ClinicMode::AJUSTE, true);
        $this->get('/')->assertInertia(fn ($p) => $p->where('demoVisitNotice', false));
    }

    public function test_resumen_del_user_agent(): void
    {
        $this->assertSame(['browser' => 'Chrome', 'os' => 'Windows', 'device' => 'Computadora'], UserAgentSummary::summarize(self::CHROME));
        $this->assertSame('Edge', UserAgentSummary::summarize(self::CHROME.' Edg/130.0.0.0')['browser']);
        $this->assertSame('Tableta', UserAgentSummary::summarize('Mozilla/5.0 (Linux; Android 14; SM-X710) AppleWebKit/537.36 Chrome/130.0 Safari/537.36')['device']);
        $this->assertSame('Celular', UserAgentSummary::summarize('Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 Chrome/130.0 Mobile Safari/537.36')['device']);
        $this->assertTrue(UserAgentSummary::isBot('Mozilla/5.0 (Windows NT 10.0) AppleWebKit/537.36 HeadlessChrome/130.0 Safari/537.36'));
        $this->assertFalse(UserAgentSummary::isBot(self::IPHONE));
    }
}
