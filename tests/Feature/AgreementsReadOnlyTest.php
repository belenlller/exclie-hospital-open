<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Payer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * CONVENIOS EN SOLO LECTURA.
 *
 * La SPEC de la clínica (§2) dice que Admisión «visualiza convenios». No podía: los
 * convenios viven dentro de Catálogos, y esa pantalla tiene UN SOLO gate para ver y para
 * editar (`gestionar-catalogos`). Dárselo le habría abierto servicios, precios y todo lo
 * demás con permiso de escritura.
 *
 * Cuando se revisó esto el 02-sep se dejó el hueco A LA VISTA en vez de taparlo concediendo
 * de más. Esta pantalla lo cierra bien, y lo que se prueba aquí es justamente eso: que ver
 * convenios NO trae de la mano poder tocar el catálogo.
 */
class AgreementsReadOnlyTest extends TestCase
{
    use RefreshDatabase;

    private function usuario(UserRole $rol): User
    {
        return User::forceCreate([
            'name' => 'Prueba '.$rol->name,
            'email' => strtolower($rol->name).'@convenios.test',
            'password' => bcrypt('x'),
            'role' => $rol,
            'active' => true,
        ]);
    }

    public function test_admision_ve_los_convenios(): void
    {
        Payer::create(['name' => 'Seguros Monarca', 'active' => true]);

        $props = $this->actingAs($this->usuario(UserRole::RECEPCION))
            ->get('/convenios')->assertOk()->viewData('page')['props'];

        $this->assertSame('Seguros Monarca', $props['convenios'][0]['name'] ?? null);
    }

    public function test_ver_convenios_no_abre_el_catalogo_completo(): void
    {
        // El corazón de M-020: la pantalla nueva NO puede ser una puerta lateral al catálogo,
        // donde están los precios y los servicios con permiso de escritura.
        $admision = $this->usuario(UserRole::RECEPCION);

        $this->actingAs($admision)->get('/convenios')->assertOk();
        $this->actingAs($admision)->get('/catalogs')->assertForbidden();
    }

    public function test_no_existe_ninguna_ruta_para_escribir_convenios_desde_aqui(): void
    {
        // El controlador sólo tiene `index` a propósito. Si alguien agrega una ruta de
        // escritura bajo este prefijo, la está exponiendo a quien sólo debía mirar.
        $deEscritura = collect(app('router')->getRoutes())
            ->filter(fn ($r) => str_starts_with($r->uri(), 'convenios'))
            ->reject(fn ($r) => $r->methods() === ['GET', 'HEAD'])
            ->map(fn ($r) => implode('|', $r->methods()).' '.$r->uri())
            ->values()
            ->all();

        $this->assertSame([], $deEscritura, 'Rutas de escritura bajo /convenios: '.implode(', ', $deEscritura));
    }

    public function test_enfermeria_no_entra_a_convenios(): void
    {
        // La SPEC se los da a Admisión, no a todo el mundo.
        $this->actingAs($this->usuario(UserRole::ENFERMERIA))
            ->get('/convenios')->assertForbidden();
    }

    public function test_el_administrador_si_entra(): void
    {
        $this->actingAs($this->usuario(UserRole::ADMIN))->get('/convenios')->assertOk();
    }
}
