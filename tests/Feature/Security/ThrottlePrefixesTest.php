<?php

namespace Tests\Feature\Security;

use App\Domain\Signing\Services\SigningRollout;
use App\Enums\UserRole;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Revisión de seguridad 2026-11-25 (cierre de abiertos, punto 8): en Laravel todo `throttle:N,M`
 * SIN NOMBRE comparte un solo contador (`ThrottleRequests::resolveRequestSignature`: el id del
 * usuario con sesión, o dominio + IP sin ella) y cada ruta lo compara contra su propio máximo.
 * Una ruta de mucho uso (el autoguardado, la verificación de impresos) agotaba la de otra más
 * estricta (desbloquear la e.firma, pedir el enlace de resultados, entrar al portal) para ese
 * usuario, o para todo un hospital que sale a internet por la misma IP. Ahora cada `throttle:`
 * de `routes/` lleva su prefijo y los máximos no cambian.
 *
 * Datos ficticios.
 */
class ThrottlePrefixesTest extends TestCase
{
    use RefreshDatabase;

    public function test_el_autoguardado_no_agota_el_desbloqueo_de_la_efirma(): void
    {
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setValue(null, null);
        Setting::set(SigningRollout::SETTING, true);
        $medico = User::factory()->create(['role' => UserRole::MEDICO, 'active' => true, 'access_profile_id' => null]);

        for ($i = 0; $i < 12; $i++) {
            $this->actingAs($medico)->putJson('/drafts/expediente.nota.1', ['payload' => ['n' => $i]])->assertOk();
        }

        // Sin e.firma cargada responde con su propio error (no 429): llegó al controlador.
        $r = $this->actingAs($medico)->post('/configuracion/efirma/desbloquear', ['password' => 'x']);
        $this->assertNotSame(429, $r->getStatusCode());
    }

    public function test_verificar_impresos_desde_la_red_del_hospital_no_agota_el_enlace_de_resultados(): void
    {
        for ($i = 0; $i < 4; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9'])->get('/impreso/ABCDEF123456');
        }

        $r = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9'])
            ->post('/resultados/solicitar-enlace', ['email' => 'paciente@ejemplo.test']);
        $this->assertNotSame(429, $r->getStatusCode());
    }

    public function test_cada_throttle_de_las_rutas_lleva_su_prefijo(): void
    {
        $sinNombre = collect(Route::getRoutes()->getRoutes())
            ->flatMap(fn ($r) => collect($r->gatherMiddleware())->filter(fn ($m) => is_string($m) && str_starts_with($m, 'throttle:'))
                ->map(fn ($m) => [$r->uri(), $m]))
            ->filter(fn ($p) => count(explode(',', substr($p[1], 9))) < 3)
            ->map(fn ($p) => "{$p[0]} ({$p[1]})")->values()->all();

        $this->assertSame([], $sinNombre, 'throttle sin prefijo: comparte contador con todas las demás');
    }
}
