<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\AccessProfile;
use App\Models\MedicalCatalog;
use App\Models\ReportTemplate;
use App\Models\Setting;
use App\Models\User;
use Database\Seeders\AccessProfileSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Revisión de seguridad 2026-11-25 (cierre de abiertos, punto 4, rutas con solo un vistazo):
 *  · `ReportTemplateController` decidía «administrador» por el número de rol (1) y no por el
 *    permiso `es-admin`: con perfiles de acceso, un perfil Administrador sobre otro rol no podía
 *    publicar plantillas globales y un rol 1 con perfil restringido sí.
 *  · `GET /medical-catalogs/search?type=PERSONAL` devolvía los diagnósticos personales de todos
 *    los médicos (texto libre escrito por otro).
 *
 * Datos ficticios.
 */
class ReportTemplatesCatalogsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setValue(null, null);
        $this->seed(AccessProfileSeeder::class);
    }

    private function con(string $slug, UserRole $role): User
    {
        return User::factory()->create(['role' => $role, 'active' => true,
            'access_profile_id' => AccessProfile::where('slug', $slug)->value('id')]);
    }

    public function test_global_lo_publica_quien_tiene_es_admin_no_el_numero_de_rol(): void
    {
        // Rol 1 con perfil Médico: ya no es administrador; su plantilla queda personal.
        $rolUnoSinPermiso = $this->con('medico', UserRole::ADMIN);
        $this->actingAs($rolUnoSinPermiso)->post('/report-templates', ['name' => 'Plantilla ficticia A', 'scope' => 'global', 'body' => 'x']);
        $this->assertSame('personal', ReportTemplate::where('name', 'Plantilla ficticia A')->value('scope'));

        // Perfil Administrador: sí publica global y borra la de otro.
        $admin = $this->con('admin', UserRole::ADMIN);
        $this->actingAs($admin)->post('/report-templates', ['name' => 'Plantilla ficticia B', 'scope' => 'global', 'body' => 'x']);
        $this->assertSame('global', ReportTemplate::where('name', 'Plantilla ficticia B')->value('scope'));

        $ajena = ReportTemplate::where('name', 'Plantilla ficticia A')->first();
        $this->actingAs($this->con('medico', UserRole::MEDICO))->delete("/report-templates/{$ajena->id}")->assertForbidden();
        $this->actingAs($admin)->delete("/report-templates/{$ajena->id}")->assertRedirect();
        $this->assertNull($ajena->fresh());
    }

    public function test_sigue_trabajando_el_medico_con_sus_plantillas_personales(): void
    {
        $medico = $this->con('medico', UserRole::MEDICO);
        $this->actingAs($medico)->post('/report-templates', ['name' => 'Mía ficticia', 'body' => 'x'])->assertRedirect();
        $mia = ReportTemplate::where('name', 'Mía ficticia')->firstOrFail();

        $this->actingAs($medico)->getJson('/report-templates')->assertOk()->assertJsonFragment(['name' => 'Mía ficticia']);
        $this->actingAs($medico)->delete("/report-templates/{$mia->id}")->assertRedirect();
        $this->assertNull($mia->fresh());
    }

    public function test_los_diagnosticos_personales_de_otro_medico_no_salen_en_la_busqueda(): void
    {
        $yo = $this->con('medico', UserRole::MEDICO);
        $otro = $this->con('medico', UserRole::MEDICO);
        MedicalCatalog::create(['code' => 'PERS-OTRO', 'description' => 'Diagnóstico ficticio ajeno', 'type' => 'PERSONAL', 'user_id' => $otro->id]);
        MedicalCatalog::create(['code' => 'PERS-MIO', 'description' => 'Diagnóstico ficticio mío', 'type' => 'PERSONAL', 'user_id' => $yo->id]);

        foreach (['PERSONAL', 'ALL'] as $tipo) {
            $codigos = collect($this->actingAs($yo)->getJson("/medical-catalogs/search?q=ficticio&type={$tipo}")->assertOk()->json('results'))->pluck('code');
            $this->assertTrue($codigos->contains('PERS-MIO'), $tipo);
            $this->assertFalse($codigos->contains('PERS-OTRO'), $tipo);
        }
    }
}
