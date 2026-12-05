<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\AccessProfile;
use App\Models\AccessProfileCapability;
use App\Models\ArcoRequest;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\CompanyDocument;
use App\Models\RoleViewSetting;
use App\Models\Setting;
use App\Models\User;
use App\Support\ClinicMode;
use Database\Seeders\AccessProfileSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Revisión de seguridad 2026-11-25, tercera tanda: LO QUE LA DEMO NO CAMBIA DE LA CASA, y ARCO.
 *
 * El acceso rápido «Administrador» lo abre cualquiera en internet (cuenta `is_demo`).
 *  · D1: cambiaba capacidades, desactivaba o borraba los perfiles con los que entran las
 *    cuentas reales (quitarle todo a «Médico» dejaba sin sistema a cada médico real).
 *  · D2: cambiaba las plantillas de permisos y de tablero por rol (las heredan las cuentas
 *    reales de ese rol), subía, bajaba y borraba documentos de la empresa (constancia fiscal,
 *    cuenta bancaria) y podía declarar «datos reales», que cierra la demo sin vuelta atrás.
 *  · A1: cambiar el estado de una solicitud ARCO no dejaba rastro ni pedía editar ARCO.
 *
 * Una cuenta REAL de administrador sigue pudiendo todo eso. Datos ficticios.
 */
class DemoHouseSettingsTest extends TestCase
{
    use RefreshDatabase;

    private Branch $unidad;

    protected function setUp(): void
    {
        parent::setUp();
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setAccessible(true);
        $prop->setValue(null, null);

        $this->seed(AccessProfileSeeder::class);
        $this->unidad = Branch::factory()->create();
    }

    private function admin(bool $demo): User
    {
        return User::factory()->create([
            'role' => UserRole::ADMIN, 'active' => true, 'branch_id' => $this->unidad->id, 'is_demo' => $demo,
            'access_profile_id' => AccessProfile::where('slug', 'admin')->value('id'),
        ]);
    }

    private function perfil(string $slug): AccessProfile
    {
        return AccessProfile::where('slug', $slug)->firstOrFail();
    }

    private function capacidades(AccessProfile $p): int
    {
        return AccessProfileCapability::where('access_profile_id', $p->id)->count();
    }

    // ── D1: perfiles de acceso ───────────────────────────────────────────────────────

    public function test_la_demo_no_toca_los_perfiles_de_fabrica(): void
    {
        $medico = $this->perfil('medico');
        $antes = $this->capacidades($medico);
        $demo = $this->admin(true);

        $this->actingAs($demo)->put("/perfiles/{$medico->id}/capacidades", ['capabilities' => ['menu.worklist|ver' => false, 'menu.pacientes|ver' => false]])
            ->assertSessionHas('error');
        $this->actingAs($demo)->put("/perfiles/{$medico->id}", ['name' => 'Médico', 'active' => false])
            ->assertSessionHas('error');

        $this->assertSame($antes, $this->capacidades($medico));
        $this->assertTrue((bool) $medico->fresh()->active);
    }

    public function test_la_demo_no_toca_un_perfil_propio_que_usa_una_cuenta_de_la_casa(): void
    {
        $perfil = AccessProfile::create(['name' => 'Coordinación ficticia', 'slug' => 'coordinacion-ficticia', 'is_admin' => false, 'is_system' => false, 'active' => true]);
        User::factory()->create(['role' => UserRole::RECEPCION, 'active' => true, 'is_demo' => false, 'access_profile_id' => $perfil->id]);

        $this->actingAs($this->admin(true))->put("/perfiles/{$perfil->id}/capacidades", ['capabilities' => ['menu.finanzas|ver' => true]])
            ->assertSessionHas('error');
        $this->assertSame(0, $this->capacidades($perfil));
    }

    public function test_la_demo_si_arma_un_perfil_propio_y_la_cuenta_real_ajusta_los_de_fabrica(): void
    {
        $demo = $this->admin(true);
        $this->actingAs($demo)->post('/perfiles', ['name' => 'Prueba de visita'])->assertSessionHas('success');
        $propio = AccessProfile::where('name', 'Prueba de visita')->firstOrFail();
        $this->actingAs($demo)->put("/perfiles/{$propio->id}/capacidades", ['capabilities' => ['menu.worklist|ver' => true]])
            ->assertSessionHas('success');
        $this->assertSame(1, $this->capacidades($propio));

        $medico = $this->perfil('medico');
        $antes = $this->capacidades($medico);
        $this->actingAs($this->admin(false))->put("/perfiles/{$medico->id}/capacidades", ['capabilities' => ['menu.finanzas|ver' => true]])
            ->assertSessionHas('success');
        $this->assertSame($antes + 1, $this->capacidades($medico));
    }

    // ── D2: plantillas por rol, documentos de la empresa, datos reales ───────────────

    public function test_la_demo_no_cambia_plantillas_por_rol_y_la_cuenta_real_si(): void
    {
        $payload = ['role' => UserRole::TECNICO->value, 'settings' => ['menu.finanzas|ver' => 'on']];

        $this->actingAs($this->admin(true))->put('/configuracion/roles/permisos', $payload)->assertSessionHasErrors('settings');
        $this->assertSame(0, RoleViewSetting::count());

        $this->actingAs($this->admin(true))->post('/configuracion/dashboard-defaults', ['role' => 3, 'widgets' => []])
            ->assertSessionHasErrors('widgets');
        $this->assertNull(Setting::get('dashboard.defaults.3'));

        $this->actingAs($this->admin(false))->put('/configuracion/roles/permisos', $payload)->assertSessionHas('success');
        $this->assertSame(1, RoleViewSetting::count());
    }

    public function test_la_demo_no_baja_ni_borra_documentos_de_la_empresa(): void
    {
        $disco = (string) config('filesystems.uploads_disk', 'local');
        Storage::fake($disco);
        Storage::disk($disco)->put('company-documents/csf.pdf', '%PDF-1.4 ficticio');
        $doc = CompanyDocument::create([
            'type' => array_key_first(CompanyDocument::TYPES), 'name' => 'Constancia ficticia',
            'file_path' => 'company-documents/csf.pdf', 'original_name' => 'csf.pdf', 'mime' => 'application/pdf', 'size_bytes' => 17,
        ]);
        $demo = $this->admin(true);

        $this->actingAs($demo)->get("/configuracion/documentos/{$doc->id}")->assertForbidden();
        $this->actingAs($demo)->delete("/configuracion/documentos/{$doc->id}")->assertSessionHasErrors('document');
        $this->assertNotNull($doc->fresh());
        Storage::disk($disco)->assertExists('company-documents/csf.pdf');

        $this->actingAs($this->admin(false))->get("/configuracion/documentos/{$doc->id}")->assertOk();
    }

    public function test_la_demo_no_declara_datos_reales_pero_sigue_ajustando_modulos(): void
    {
        $base = [
            'worklist_enabled' => true, 'quirofano_enabled' => true, 'expediente_qx_enabled' => true,
            'inventario_avanzado_enabled' => true, 'residente_ia_enabled' => false,
        ];
        $demo = $this->admin(true);

        $this->actingAs($demo)->put('/configuracion/sistema', $base + ['clinic_live' => true])
            ->assertSessionHasErrors('clinic_live');
        $this->assertTrue(ClinicMode::esDemostracion());

        $this->actingAs($demo)->put('/configuracion/sistema', $base + ['clinic_live' => false])
            ->assertSessionHasNoErrors();
        $this->assertTrue((bool) Setting::get('quirofano_enabled'));
    }

    // ── A1: ARCO ─────────────────────────────────────────────────────────────────────

    public function test_cambiar_el_estado_de_una_solicitud_arco_deja_rastro(): void
    {
        $admin = $this->admin(false);
        $arco = ArcoRequest::create(['requester_name' => 'Titular Ficticio', 'type' => array_key_first(ArcoRequest::TYPES), 'status' => 'recibida', 'received_by' => $admin->id]);

        $this->actingAs($admin)->post("/arco/{$arco->id}/status", ['status' => 'resuelta', 'resolution_notes' => 'Atendida (ficticia)'])
            ->assertRedirect();

        $asiento = AuditLog::where('action', 'ARCO_REQUEST_STATUS')->firstOrFail();
        $this->assertSame($admin->id, $asiento->user_id);
        $this->assertSame('recibida', $asiento->old_values['status']);
        $this->assertSame('resuelta', $asiento->new_values['status']);
    }

    public function test_quien_solo_ve_arco_no_cambia_el_estado(): void
    {
        $perfil = AccessProfile::create(['name' => 'Consulta ARCO', 'slug' => 'consulta-arco', 'is_admin' => false, 'active' => true]);
        foreach ([['menu.legales', 'ver'], ['menu.arco', 'ver'], ['accion.editar', 'ver']] as [$k, $c]) {
            AccessProfileCapability::create(['access_profile_id' => $perfil->id, 'view_key' => $k, 'capability' => $c, 'enabled' => true]);
        }
        $consulta = User::factory()->create(['role' => UserRole::RECEPCION, 'active' => true, 'branch_id' => $this->unidad->id, 'access_profile_id' => $perfil->id]);
        $arco = ArcoRequest::create(['requester_name' => 'Titular Ficticio', 'type' => array_key_first(ArcoRequest::TYPES), 'status' => 'recibida']);

        $this->actingAs($consulta)->get('/arco')->assertOk();
        $this->actingAs($consulta)->post("/arco/{$arco->id}/status", ['status' => 'rechazada'])->assertForbidden();
        $this->assertSame('recibida', $arco->fresh()->status);
    }
}
