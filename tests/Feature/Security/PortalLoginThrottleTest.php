<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\PatientUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Revisión de seguridad 2026-11-25 (cierre de abiertos, punto 1): el login del PORTAL DEL
 * PACIENTE (`POST /portal/entrar`) solo frenaba por IP (throttle:10,1 en la ruta). Repartiendo
 * los intentos entre IP, o yendo a 9 por minuto, se adivinaba la contraseña de una paciente sin
 * freno. Ahora lleva el mismo `LoginThrottle` que el personal (correo + IP, y presupuesto por
 * IP), con contadores propios y respuesta genérica.
 *
 * Datos ficticios.
 */
class PortalLoginThrottleTest extends TestCase
{
    use RefreshDatabase;

    private const IP_A = '203.0.113.7';

    private const IP_B = '198.51.100.20';

    protected function setUp(): void
    {
        parent::setUp();
        PatientUser::create(['name' => 'Paciente Ficticia', 'email' => 'paciente@ejemplo.test', 'password' => 'clave-de-la-paciente']);
    }

    private function intentar(string $email, string $password, string $ip = self::IP_A)
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->post('/portal/entrar', ['email' => $email, 'password' => $password]);
    }

    private function fallar(int $veces, string $email = 'paciente@ejemplo.test', string $ip = self::IP_A): void
    {
        for ($i = 0; $i < $veces; $i++) {
            $this->intentar($email, 'adivinanza-'.$i, $ip);
        }
    }

    private function error(): string
    {
        $e = session('errors');

        return (string) ($e instanceof \Illuminate\Support\ViewErrorBag ? $e->first('email') : ($e['default']['messages']['email'][0] ?? ''));
    }

    public function test_cinco_fallos_bloquean_la_cuenta_aunque_luego_llegue_la_contrasena_correcta(): void
    {
        $this->fallar(5);
        $this->assertStringContainsString('Demasiados intentos', $this->error());

        $this->intentar('paciente@ejemplo.test', 'clave-de-la-paciente')->assertRedirect(route('portal.login'));
        $this->assertGuest('patient');
        $this->assertSame(1, AuditLog::where('action', 'PATIENT_PORTAL_LOCKOUT')->count());
        // El correo de la paciente no queda en claro en la bitácora.
        $this->assertStringNotContainsString('paciente@ejemplo.test', (string) AuditLog::where('action', 'PATIENT_PORTAL_LOCKOUT')->value('description'));
    }

    public function test_el_aviso_es_el_mismo_exista_o_no_la_cuenta(): void
    {
        $this->fallar(5, 'nadie@ejemplo.test');
        $noExiste = $this->error();
        $this->fallar(5);
        $existe = $this->error();

        $this->assertSame($noExiste, $existe);
    }

    public function test_sigue_trabajando_la_paciente_legitima_y_el_acierto_borra_sus_fallos(): void
    {
        $this->fallar(3);
        $this->intentar('paciente@ejemplo.test', 'clave-de-la-paciente')->assertRedirect(route('portal.home'));
        $this->assertAuthenticated('patient');
        $this->post('/portal/salir');

        // Tras entrar bien, otros 4 fallos no bloquean (el contador de esa cuenta volvió a cero).
        $this->fallar(4);
        $this->intentar('paciente@ejemplo.test', 'clave-de-la-paciente')->assertRedirect(route('portal.home'));
    }

    public function test_el_bloqueo_desde_una_ip_no_deja_fuera_a_la_paciente_desde_otra(): void
    {
        $this->fallar(5, ip: self::IP_A);

        $this->intentar('paciente@ejemplo.test', 'clave-de-la-paciente', self::IP_B)->assertRedirect(route('portal.home'));
    }

    public function test_los_contadores_del_portal_no_castigan_el_login_del_personal(): void
    {
        User::forceCreate(['name' => 'Personal ficticio', 'email' => 'paciente@ejemplo.test', 'password' => Hash::make('clave-del-personal'),
            'role' => UserRole::ADMIN, 'active' => true, 'is_demo' => false]);
        $this->fallar(5);

        $this->withServerVariables(['REMOTE_ADDR' => self::IP_A])
            ->post('/login', ['email' => 'paciente@ejemplo.test', 'password' => 'clave-del-personal'])
            ->assertSessionHasNoErrors();
        $this->assertAuthenticated();
    }
}
