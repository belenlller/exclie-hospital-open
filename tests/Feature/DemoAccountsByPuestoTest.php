<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Setting;
use App\Models\Surgeon;
use App\Models\User;
use App\Support\ClinicMode;
use Database\Seeders\AccessProfileSeeder;
use Database\Seeders\DemoUsersSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Las cuentas de demostración cubren los PUESTOS de la clínica.
 *
 * Los accesos rápidos solo daban Admisión (cuatro cuentas con el mismo menú), médico y
 * administrador: no había cómo enseñar lo que ve enfermería, quirófano o almacén. Y el médico
 * de la demo entraba a una bandeja de Procedimientos vacía porque ningún cirujano del catálogo
 * tenía cuenta (la bandeja filtra por la cuenta del cirujano asignado).
 */
class DemoAccountsByPuestoTest extends TestCase
{
    use RefreshDatabase;

    private function sembrar(): void
    {
        Branch::factory()->create(['name' => 'Unidad Principal']);
        $this->seed(DemoUsersSeeder::class);
        $this->seed(AccessProfileSeeder::class);
    }

    public function test_cada_puesto_tiene_su_cuenta_demo(): void
    {
        $this->sembrar();
        $this->seed(DemoUsersSeeder::class); // idempotente, y ya con perfiles existentes

        foreach (DemoUsersSeeder::PERFIL_POR_CORREO as $email => $slug) {
            $u = User::with('accessProfile')->where('email', $email)->first();
            $this->assertNotNull($u, "Falta la cuenta demo {$email}.");
            $this->assertTrue($u->is_demo);
            $this->assertSame($slug, $u->accessProfile?->slug, "{$email} debe entrar como «{$slug}».");
        }
    }

    public function test_el_medico_demo_es_cirujano_del_catalogo_y_no_se_duplica(): void
    {
        $this->sembrar();
        $this->seed(DemoUsersSeeder::class);

        $medico = User::where('email', 'medico@his.test')->first();
        $this->assertSame(1, Surgeon::where('user_id', $medico->id)->count());
    }

    public function test_con_datos_reales_no_nacen_cuentas_demo_ni_se_liga_al_medico(): void
    {
        Branch::factory()->create(['name' => 'Unidad Principal']);
        Setting::set(ClinicMode::AJUSTE, true);

        $this->seed(DemoUsersSeeder::class);

        $this->assertSame(0, User::where('is_demo', true)->count());
        $this->assertSame(0, Surgeon::whereNotNull('user_id')->count());
    }
}
