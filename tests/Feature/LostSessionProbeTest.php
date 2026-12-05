<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

/**
 * Sonda de sesiones perdidas. Los cierres de sesión del 01-sep no se pudieron
 * diagnosticar; la sonda deja en los registros la causa de cada invitado con cookie que
 * es mandado al login. Se prueba con el driver real de PROD (`database`), no con `array`.
 */
class LostSessionProbeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['session.driver' => 'database']);
        Log::spy();
    }

    private function sessionCookie(string $id): array
    {
        return [config('session.cookie') => $id];
    }

    private function assertLost(string $reason): void
    {
        Log::shouldHaveReceived('warning')
            ->with('session.lost', Mockery::on(fn ($ctx) => $ctx['reason'] === $reason
                && $ctx['path'] === 'dashboard'
                && array_key_exists('revision', $ctx)))
            ->once();
    }

    public function test_cookie_vigente_sin_fila_se_registra_como_row_missing(): void
    {
        $this->withCookies($this->sessionCookie(Str::random(40)))
            ->get('/dashboard')
            ->assertRedirect(route('login'));

        $this->assertLost('row_missing');
    }

    public function test_fila_sin_usuario_se_registra_con_minutos_de_inactividad(): void
    {
        $id = Str::random(40);
        DB::table('sessions')->insert([
            'id' => $id, 'user_id' => null, 'ip_address' => '127.0.0.1', 'user_agent' => 'test',
            'payload' => base64_encode(serialize([])), 'last_activity' => time() - 600,
        ]);

        $this->withCookies($this->sessionCookie($id))
            ->get('/dashboard')
            ->assertRedirect(route('login'));

        Log::shouldHaveReceived('warning')
            ->with('session.lost', Mockery::on(fn ($ctx) => $ctx['reason'] === 'row_without_user'
                && $ctx['idle_minutes'] === 10))
            ->once();
    }

    private function sessionRow(?int $userId, int $idleSeconds): string
    {
        $id = Str::random(40);
        DB::table('sessions')->insert([
            'id' => $id, 'user_id' => $userId, 'ip_address' => '127.0.0.1', 'user_agent' => 'test',
            'payload' => base64_encode(serialize([])), 'last_activity' => time() - $idleSeconds,
        ]);

        return $id;
    }

    public function test_fila_con_usuario_y_sin_actividad_mas_alla_de_la_vida_es_expired(): void
    {
        // El caso medido el 16-oct: 3 h 12 min sin peticiones, vida de sesión 120 min.
        config(['session.lifetime' => 120]);
        $id = $this->sessionRow(User::factory()->create()->id, 192 * 60);

        $this->withCookies($this->sessionCookie($id))
            ->get('/dashboard')
            ->assertRedirect(route('login'));

        Log::shouldHaveReceived('warning')
            ->with('session.lost', Mockery::on(fn ($ctx) => $ctx['reason'] === 'expired'
                && $ctx['idle_minutes'] === 192))
            ->once();
    }

    public function test_fila_con_usuario_vigente_que_no_autentica_es_row_with_user(): void
    {
        // Payload vacío: la fila dice «usuario 1» pero la sesión no trae el login → anomalía.
        $id = $this->sessionRow(User::factory()->create()->id, 60);

        $this->withCookies($this->sessionCookie($id))
            ->get('/dashboard')
            ->assertRedirect(route('login'));

        $this->assertLost('row_with_user');
    }

    public function test_cookie_que_no_se_puede_descifrar_apunta_a_app_key_distinta(): void
    {
        $this->withUnencryptedCookies($this->sessionCookie('basura-cifrada-con-otra-llave'))
            ->get('/dashboard')
            ->assertRedirect(route('login'));

        $this->assertLost('cookie_undecryptable');
    }

    public function test_visitante_sin_cookie_no_genera_ruido(): void
    {
        $this->get('/dashboard')->assertRedirect(route('login'));

        Log::shouldNotHaveReceived('warning', ['session.lost', Mockery::any()]);
    }

    public function test_sesion_valida_no_se_toca(): void
    {
        $this->actingAs(User::factory()->create())->get('/dashboard')->assertOk();

        Log::shouldNotHaveReceived('warning', ['session.lost', Mockery::any()]);
    }
}
