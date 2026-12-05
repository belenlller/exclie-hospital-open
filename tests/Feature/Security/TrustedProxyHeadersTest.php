<?php

namespace Tests\Feature\Security;

use App\Models\AuditLog;
use App\Models\User;
use App\Notifications\ResetPasswordNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Cabeceras del proxy que la app CONFÍA (revisión de seguridad 2026-11-23).
 *
 * `trustProxies(at: '*')` con el valor por defecto confiaba también en X-Forwarded-Prefix y
 * X-Forwarded-Port. El frontal del servidor no manda ninguna de las dos
 * (`frontal-proxy.inc`: For, Host y Proto), así que cualquiera que las pusiera en su petición
 * cambiaba las URL absolutas de la respuesta. Con `@otro.dominio` como prefijo, la
 * redirección salía hacia otro dominio. Aquí se prueba que el prefijo y el puerto ajenos ya no
 * entran, y que For y Proto (las que sí pone el frontal) se siguen respetando.
 */
class TrustedProxyHeadersTest extends TestCase
{
    use RefreshDatabase;

    private const APP_URL = 'https://hospital.example';

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => self::APP_URL]);
    }

    public function test_un_x_forwarded_prefix_ajeno_no_entra_en_las_redirecciones(): void
    {
        $location = $this->withHeader('X-Forwarded-Prefix', '@otro.example')
            ->post('/forgot-password', ['email' => 'nadie@hospital.example'])
            ->assertRedirect()
            ->headers->get('Location');

        $this->assertStringNotContainsString('otro.example', $location);
    }

    public function test_un_x_forwarded_port_ajeno_no_entra_en_las_redirecciones(): void
    {
        $location = $this->withHeaders(['X-Forwarded-Proto' => 'https', 'X-Forwarded-Port' => '4444'])
            ->post('/forgot-password', ['email' => 'nadie@hospital.example'])
            ->headers->get('Location');

        $this->assertStringNotContainsString(':4444', $location);
    }

    public function test_el_enlace_de_restablecimiento_no_lleva_el_prefijo(): void
    {
        Notification::fake();
        $user = User::factory()->create(['active' => true, 'email' => 'admin@hospital.example']);

        $this->withHeader('X-Forwarded-Prefix', '@otro.example')
            ->post('/forgot-password', ['email' => $user->email]);

        Notification::assertSentTo($user, ResetPasswordNotification::class, function ($n) use ($user) {
            $url = $n->toMail($user)->actionUrl;
            $this->assertStringNotContainsString('otro.example', $url);
            $this->assertStringStartsWith(self::APP_URL.'/reset-password/', $url);

            return true;
        });
    }

    public function test_proto_https_del_frontal_se_sigue_respetando(): void
    {
        // El frontal termina TLS y pasa http al nginx interno con X-Forwarded-Proto: https.
        $location = $this->withHeader('X-Forwarded-Proto', 'https')
            ->post('/forgot-password', ['email' => 'nadie@hospital.example'])
            ->headers->get('Location');

        $this->assertStringStartsWith('https://', $location);
    }

    public function test_la_ip_del_cliente_sigue_saliendo_de_x_forwarded_for(): void
    {
        // El límite de intentos del login y la bitácora dependen de esta IP.
        $this->withHeader('X-Forwarded-For', '203.0.113.9')
            ->post('/login', ['email' => 'nadie@hospital.example', 'password' => 'x']);

        $this->assertSame('203.0.113.9', AuditLog::where('action', 'LOGIN_FAILED')->value('ip_address'));
    }

    public function test_quien_no_llega_por_el_proxy_local_no_elige_su_ip(): void
    {
        // Petición que llega directo (REMOTE_ADDR no es loopback) con una IP inventada:
        // la bitácora y el límite de intentos usan la IP real de la conexión.
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])
            ->withHeader('X-Forwarded-For', '203.0.113.9')
            ->post('/login', ['email' => 'nadie@hospital.example', 'password' => 'x']);

        $this->assertSame('198.51.100.7', AuditLog::where('action', 'LOGIN_FAILED')->value('ip_address'));
    }
}
