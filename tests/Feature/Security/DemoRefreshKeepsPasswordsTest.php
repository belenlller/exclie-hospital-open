<?php

namespace Tests\Feature\Security;

use App\Models\Branch;
use App\Models\Setting;
use App\Models\User;
use App\Support\DemoQuickAccess;
use Database\Seeders\AccessProfileSeeder;
use Database\Seeders\DemoUsersSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Revisión de seguridad 2026-11-25, tercera tanda, punto 8: ¿LA TAREA DIARIA DE LA DEMO
 * DEVUELVE UNA CONTRASEÑA CONOCIDA?
 *
 * El 25-nov se rotaron las nueve cuentas demo a valores aleatorios (`demo:rotar-contrasenas`).
 * Cada madrugada una tarea programada del servidor hace POST a `/tasks/refresh-demo`, y en cada
 * despliegue corre `DemoUsersSeeder`. Si alguno de los dos volviera a sembrar la contraseña que
 * fue pública, la rotación duraría hasta el día siguiente. Esta prueba lo vigila: las contraseñas
 * rotadas sobreviven a la tarea y al seeder, y ninguna vuelve a ser la pública.
 *
 * Datos ficticios.
 */
class DemoRefreshKeepsPasswordsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setAccessible(true);
        $prop->setValue(null, null);

        Branch::factory()->create(['name' => 'Unidad de prueba']);
        $this->seed(AccessProfileSeeder::class);
        $this->seed(DemoUsersSeeder::class);
        config(['services.scheduler.token' => 'token-ficticio-de-prueba']);
    }

    /** @return array<string, string> correo => hash de contraseña */
    private function hashes(): array
    {
        return User::whereIn('email', array_keys(DemoQuickAccess::CUENTAS))->orderBy('email')->pluck('password', 'email')->all();
    }

    public function test_la_tarea_diaria_y_el_seeder_no_regresan_una_contrasena_conocida(): void
    {
        $this->artisan('demo:rotar-contrasenas', ['--ejecutar' => true])->assertExitCode(0);
        $rotadas = $this->hashes();
        $this->assertCount(count(DemoQuickAccess::CUENTAS), $rotadas);

        $this->withHeader('X-Scheduler-Token', 'token-ficticio-de-prueba')
            ->postJson('/tasks/refresh-demo')->assertOk()->assertJson(['ok' => true]);
        $this->seed(DemoUsersSeeder::class);

        $this->assertSame($rotadas, $this->hashes(), 'la tarea o el seeder cambiaron una contraseña demo');
        foreach (User::whereIn('email', array_keys(DemoQuickAccess::CUENTAS))->get() as $u) {
            foreach (DemoUsersSeeder::CONTRASENAS_PUBLICAS as $publica) {
                $this->assertFalse(Hash::check($publica, (string) $u->password), "{$u->email} volvió a la contraseña pública");
            }
        }
    }

    public function test_la_tarea_diaria_sin_token_no_corre(): void
    {
        $this->postJson('/tasks/refresh-demo')->assertForbidden();
        $this->withHeader('X-Scheduler-Token', 'otro')->postJson('/tasks/refresh-demo')->assertForbidden();
    }
}
