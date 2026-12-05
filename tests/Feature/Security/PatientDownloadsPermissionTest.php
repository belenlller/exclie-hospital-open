<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\AccessProfile;
use App\Models\Branch;
use App\Models\Setting;
use App\Models\Study;
use App\Models\User;
use Database\Seeders\AccessProfileSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Revisión de seguridad 2026-11-25 (segunda mitad): descargas del padrón de pacientes.
 *
 *  · Exportación ARCO (portabilidad): el expediente completo en JSON (CURP, domicilio,
 *    antecedentes, diagnósticos y pagos) lo bajaba cualquiera que viera el padrón, almacén y
 *    enfermería incluidos. Ahora, quien atiende las solicitudes ARCO (`gestionar-legales`).
 *  · Estado de cuenta: cargos, descuentos y pagos de todas las unidades del paciente; ahora
 *    lo abre quien cobra (`cobrar`), como la cuenta del procedimiento y el recibo.
 *
 * Datos ficticios.
 */
class PatientDownloadsPermissionTest extends TestCase
{
    use RefreshDatabase;

    private Branch $unidad;

    private Study $study;

    protected function setUp(): void
    {
        parent::setUp();
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setAccessible(true);
        $prop->setValue(null, null);

        $this->seed(AccessProfileSeeder::class);
        $this->unidad = Branch::factory()->create();
        $this->study = Study::factory()->create(['branch_id' => $this->unidad->id]);
    }

    private function puesto(string $slug, UserRole $role): User
    {
        return User::factory()->create([
            'role' => $role, 'active' => true, 'branch_id' => $this->unidad->id,
            'access_profile_id' => AccessProfile::where('slug', $slug)->value('id'),
        ]);
    }

    private function legado(UserRole $role): User
    {
        return User::factory()->create(['role' => $role, 'active' => true, 'branch_id' => $this->unidad->id, 'access_profile_id' => null]);
    }

    public function test_quien_solo_ve_el_padron_ya_no_baja_el_expediente_ni_el_estado_de_cuenta(): void
    {
        $p = $this->study->patient_id;
        foreach ([
            $this->puesto('almacen', UserRole::TECNICO), $this->puesto('enfermeria', UserRole::ENFERMERIA),
            $this->puesto('enfermera-quirurgica', UserRole::ENFERMERIA), $this->puesto('jefa-enfermeria', UserRole::ENFERMERIA),
            $this->puesto('medico', UserRole::MEDICO),
        ] as $u) {
            $this->actingAs($u)->get("/patients/{$p}/export")->assertForbidden();
            $this->actingAs($u)->get("/patients/{$p}/statement")->assertForbidden();
        }
        $this->actingAs($this->puesto('admision', UserRole::RECEPCION))->get("/patients/{$p}/export")->assertForbidden();
        $this->assertDatabaseMissing('audit_log', ['action' => 'PATIENT_DATA_EXPORT']);
    }

    public function test_admision_cobra_y_ve_el_estado_de_cuenta_y_el_administrador_atiende_arco(): void
    {
        $p = $this->study->patient_id;
        foreach ([$this->puesto('admision', UserRole::RECEPCION), $this->legado(UserRole::TECNICO), $this->puesto('admin', UserRole::ADMIN)] as $u) {
            $this->actingAs($u)->get("/patients/{$p}/statement")->assertOk();
        }
        $this->actingAs($this->puesto('admin', UserRole::ADMIN))->get("/patients/{$p}/export")->assertOk();
        $this->assertDatabaseHas('audit_log', ['action' => 'PATIENT_DATA_EXPORT', 'patient_id' => $p]);
    }
}
