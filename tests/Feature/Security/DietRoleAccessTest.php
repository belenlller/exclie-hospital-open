<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Dietas bajo PRINCIPIOS_UX regla 1: quién INDICA vs quién OPERA.
 *
 *  - `gestionar-dietas` (operar: censo, suspender, imprimir cocina) incluye a
 *    ENFERMERÍA y CIRUJANO — antes no estaban y veían la pestaña con 403 detrás.
 *  - Indicar/cambiar la dieta es orden clínica (NOM-004): la ruta exige además
 *    `escribir-nota-clinica` (médicos/cirujano/anestesiólogo/admin). Enfermería,
 *    técnico y capturista operan pero NO indican.
 */
class DietRoleAccessTest extends TestCase
{
    use RefreshDatabase;

    private static int $seq = 0;

    private function user(UserRole $role): User
    {
        return User::forceCreate([
            'name' => 'Test '.$role->name,
            'email' => 'diet'.(++self::$seq).'@test.local',
            'password' => bcrypt('secret'),
            'role' => $role,
            'active' => true,
        ]);
    }

    public function test_enfermeria_y_cirujano_operan_dietas_y_recepcion_no(): void
    {
        $this->assertTrue(Gate::forUser($this->user(UserRole::ENFERMERIA))->allows('gestionar-dietas'), 'Enfermería opera el censo de dietas.');
        $this->assertTrue(Gate::forUser($this->user(UserRole::CIRUJANO))->allows('gestionar-dietas'), 'El cirujano indica dietas postquirúrgicas.');
        $this->assertFalse(Gate::forUser($this->user(UserRole::RECEPCION))->allows('gestionar-dietas'), 'Recepción no participa en dietas.');
    }

    public function test_quien_opera_no_necesariamente_indica(): void
    {
        // Enfermería/técnico/capturista operan (gestionar-dietas) pero no escriben
        // órdenes clínicas: la ruta de nueva orden les queda cerrada por el gate.
        foreach ([UserRole::ENFERMERIA, UserRole::TECNICO, UserRole::CAPTURISTA] as $role) {
            $this->assertFalse(
                Gate::forUser($this->user($role))->allows('escribir-nota-clinica'),
                "{$role->name} opera dietas pero no debe poder INDICARLAS (orden clínica NOM-004)."
            );
        }
        $this->assertTrue(Gate::forUser($this->user(UserRole::CIRUJANO))->allows('escribir-nota-clinica'));
    }

    public function test_la_ruta_de_nueva_orden_exige_gate_clinico_y_view_de_pestana(): void
    {
        $route = Route::getRoutes()->getByName('diets.orders.store');
        $this->assertNotNull($route);
        $mw = $route->gatherMiddleware();
        $this->assertContains('can:gestionar-dietas', $mw);
        $this->assertContains('can:escribir-nota-clinica', $mw, 'Indicar dieta = orden clínica: exige escribir-nota-clinica.');
        $this->assertContains('view:proc.dieta,menu.dietas', $mw);
    }
}
