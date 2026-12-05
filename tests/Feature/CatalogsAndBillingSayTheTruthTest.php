<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\Setting;
use App\Models\Surgeon;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * CATÁLOGOS Y FACTURACIÓN: CUATRO COSAS QUE NO DECÍAN LA VERDAD.
 *
 * ── DE DÓNDE SALEN ───────────────────────────────────────────────────────────────────
 *  · El seeder daba de alta al equipo quirúrgico buscando por NOMBRE. En la
 *    clínica ya existían las mismas personas escritas sin acentos, con la misma cédula: se
 *    duplicaron las tres, y sólo una de cada par tenía cuenta para firmar. Y como esto corre en
 *    cada arranque, cualquier corrección ortográfica hecha a mano volvía a duplicar.
 *  · El kiosco `/checador` es una URL PÚBLICA y listaba la unidad de demostración.
 *    Un empleado podía checar contra una sucursal que no existe.
 *  · El error del PAC salía como `[ "FACTURAPI_KEY no configurada." ]`, con
 *    corchetes y comillas, encima de un modal que seguía abierto. Y ese es el estado en que la
 *    clínica va a operar hasta que el contador entregue el CSD: no es un error raro, es el día
 *    a día.
 *  · La vigencia del convenio se pintaba como el timestamp crudo del servidor.
 */
class CatalogsAndBillingSayTheTruthTest extends TestCase
{
    use RefreshDatabase;

    // ────────────────────────────────────────────────────────────────

    // ────────────────────────────────────────────────────────────────

    public function test_el_kiosco_publico_no_ofrece_unidades_sin_personal(): void
    {
        Setting::set('personal_enabled', true);

        $real = Branch::factory()->create(['name' => 'Unidad Principal', 'active' => true]);
        $demo = Branch::factory()->create(['name' => 'Anexo Quirurgico Norte *@', 'active' => true]);

        Employee::create([
            'branch_id' => $real->id, 'nombre' => 'Enf. Daniela', 'puesto' => 'Enfermería',
            'pin' => '4321', 'fecha_ingreso' => '2026-01-10', 'activo' => true,
        ]);

        $this->get('/checador')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('branches', fn ($b) => collect($b)->pluck('id')->all() === [$real->id]));

        $this->assertTrue($demo->exists, 'La unidad no se borra: simplemente deja de ofrecerse donde nadie puede checar.');
    }

    // ────────────────────────────────────────────────────────────────

    public function test_la_pantalla_de_facturas_sabe_si_se_puede_timbrar(): void
    {
        config(['services.facturapi.api_key' => '']);

        $admin = User::factory()->create(['role' => UserRole::ADMIN, 'branch_id' => Branch::factory()->create()->id]);

        $this->actingAs($admin)->get('/facturas')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('facturacionActiva', false));
    }

    public function test_el_error_del_pac_habla_en_lenguaje_de_la_clinica(): void
    {
        $fuente = file_get_contents(app_path('Domain/Billing/Services/FacturapiClient.php'));

        $this->assertStringNotContainsString("'FACTURAPI_KEY no configurada.'", $fuente,
            'El mensaje técnico llega tal cual a una administradora de clínica.');
        $this->assertStringContainsString('La facturación electrónica aún no está activada', $fuente);
    }

    // ────────────────────────────────────────────────────────────────

    public function test_la_vigencia_del_convenio_no_se_pinta_como_timestamp(): void
    {
        $vista = file_get_contents(resource_path('js/Pages/Catalogs.vue'));

        $this->assertFalse((bool) preg_match('~\$\{payer\.agreement_end\}~', $vista),
            'La vigencia sigue saliendo como «Hasta 2027-08-31T06:00:00.000000Z».');
        $this->assertStringContainsString('soloFecha', $vista);
    }
}
