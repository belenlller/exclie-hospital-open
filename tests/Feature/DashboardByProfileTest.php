<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AccessProfile;
use App\Models\User;
use App\Support\DashboardWidgets;
use Database\Seeders\AccessProfileSeeder;
use Database\Seeders\ProductionBaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * EL TABLERO SE REPARTE POR PUESTO, NO POR ROL LEGADO.
 *
 * Origen (02-sep-2026): en la clínica, cuatro personas con el MISMO perfil (Admisión)
 * veían cuatro tableros distintos —12, 25, 15 y **cero** widgets— porque el menú se resolvía
 * por perfil y el tablero por el rol antiguo. La de cero entraba a «No tienes widgets activos»:
 * una pantalla muerta el primer día de trabajo.
 */
class DashboardByProfileTest extends TestCase
{
    use RefreshDatabase;

    private function usuario(string $slug, UserRole $rolLegado): User
    {
        $perfil = AccessProfile::where('slug', $slug)->firstOrFail();

        return User::forceCreate([
            'name' => "Prueba {$slug}",
            'email' => $slug.'-'.$rolLegado->value.'@test.local',
            'password' => bcrypt('x'),
            'role' => $rolLegado,
            'access_profile_id' => $perfil->id,
            'active' => true,
        ]);
    }

    public function test_ningun_puesto_nace_con_el_tablero_vacio(): void
    {
        $this->seed(ProductionBaseSeeder::class);

        $vacios = [];
        foreach (array_keys(AccessProfileSeeder::MATRIX) as $slug) {
            $widgets = DashboardWidgets::defaultForProfile($slug);
            if (count($widgets) < 4) {
                $vacios[] = "{$slug}: ".count($widgets);
            }
        }

        $this->assertSame([], $vacios, implode("\n", array_merge(
            ['Puestos que entran a un tablero vacío o casi vacío (mínimo 4 widgets):'],
            $vacios,
        )));
    }

    public function test_dos_personas_del_mismo_puesto_ven_el_mismo_tablero(): void
    {
        $this->seed(ProductionBaseSeeder::class);

        // Los cuatro roles legados que en la clínica caían todos en el perfil «Admisión».
        $roles = [UserRole::RECEPCION, UserRole::ADMINISTRATIVO, UserRole::TECNICO, UserRole::CAPTURISTA];

        $tableros = [];
        foreach ($roles as $rol) {
            $usuario = $this->usuario('admision', $rol);
            $res = $this->actingAs($usuario)->get('/dashboard')->assertStatus(200);
            $activos = $res->viewData('page')['props']['enabled'] ?? null;

            $this->assertIsArray($activos, "No se pudieron leer los widgets de {$rol->name}");
            $this->assertNotEmpty($activos, "El rol {$rol->name} entra a un tablero VACÍO");

            $tableros[$rol->name] = $activos;
        }

        $primero = reset($tableros);
        foreach ($tableros as $nombre => $activos) {
            $this->assertSame(
                $primero,
                $activos,
                "«{$nombre}» ve un tablero distinto al de sus compañeros del mismo puesto"
            );
        }
    }

    public function test_los_widgets_del_hospital_escuela_no_le_tocan_a_la_clinica(): void
    {
        // La clínica no tiene programa de residentes. Que aparezcan «Residentes activos» y
        // «Prácticas por calificar» en el tablero de recepción no es un adorno: es ruido que
        // enseña un cero permanente y hace dudar de todo lo demás.
        foreach (['admision', 'almacen', 'enfermeria', 'enfermera-quirurgica', 'jefa-enfermeria', 'medico'] as $slug) {
            $widgets = DashboardWidgets::defaultForProfile($slug);

            $this->assertNotContains('residentes_activos', $widgets, "«{$slug}» no debe ver residentes");
            $this->assertNotContains('practicas_por_calificar', $widgets, "«{$slug}» no debe ver prácticas");
        }
    }

    public function test_el_catalogo_no_deja_widgets_sin_puesto_asignado(): void
    {
        // Un widget sin `profiles` es un widget que, tras el cambio a puestos, no le tocaría a
        // nadie: quedaría en el catálogo del editor pero jamás saldría por default.
        $huerfanos = [];
        foreach (DashboardWidgets::all() as $w) {
            if (empty($w['profiles'])) {
                $huerfanos[] = $w['key'];
            }
        }

        $this->assertSame([], $huerfanos, 'Widgets sin puesto asignado: '.implode(', ', $huerfanos));
    }

    public function test_quien_no_tiene_perfil_todavia_alcanza_su_tablero_por_el_rol_viejo(): void
    {
        // Nadie debe quedarse sin tablero por un detalle de migración que no le consta.
        $sinPerfil = User::forceCreate([
            'name' => 'Sin perfil', 'email' => 'sinperfil@test.local', 'password' => bcrypt('x'),
            'role' => UserRole::RECEPCION, 'access_profile_id' => null, 'active' => true,
        ]);

        $res = $this->actingAs($sinPerfil)->get('/dashboard')->assertStatus(200);

        $this->assertNotEmpty($res->viewData('page')['props']['enabled'] ?? []);
    }
}
