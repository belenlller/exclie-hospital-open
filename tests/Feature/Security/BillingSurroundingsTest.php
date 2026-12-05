<?php

namespace Tests\Feature\Security;

use App\Domain\Billing\Services\FacturapiClient;
use App\Enums\UserRole;
use App\Models\AccessProfile;
use App\Models\AccessProfileCapability;
use App\Models\Branch;
use App\Models\Emisor;
use App\Models\Modality;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Quote;
use App\Models\Setting;
use App\Models\Study;
use App\Models\StudyCharge;
use App\Models\StudyType;
use App\Models\Surgery;
use App\Models\User;
use Database\Seeders\AccessProfileSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/**
 * Revisión de seguridad 2026-11-25, tercera tanda: LO QUE QUEDABA ALREDEDOR DE COBRO Y CFDI
 * (las correcciones por unidad de cobros y facturas ya existían, M4).
 *
 *  · B1: timbrar la factura global bastaba con VER Facturación; la normal y la concentradora ya
 *    pedían `crear`.
 *  · B2: subir el CSD reemplaza el certificado con el que timbra la casa en Facturapi; el
 *    acceso rápido «Administrador» de la demo lo hacía.
 *  · B3: el Capturista («solo agregar») anulaba cargos de la cuenta del paciente.
 *  · B4: una cotización se ligaba a la cirugía de otra unidad y heredaba su paciente.
 *
 * Datos ficticios.
 */
class BillingSurroundingsTest extends TestCase
{
    use RefreshDatabase;

    private Branch $a;

    private Branch $b;

    protected function setUp(): void
    {
        parent::setUp();
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setAccessible(true);
        $prop->setValue(null, null);

        $this->seed(AccessProfileSeeder::class);
        $this->a = Branch::factory()->create(['name' => 'Unidad A ficticia']);
        $this->b = Branch::factory()->create(['name' => 'Unidad B ficticia']);
    }

    private function usuario(UserRole $rol, ?string $perfil = null, array $extra = []): User
    {
        return User::factory()->create($extra + [
            'role' => $rol, 'active' => true, 'branch_id' => $this->a->id,
            'access_profile_id' => $perfil ? AccessProfile::where('slug', $perfil)->value('id') : null,
        ]);
    }

    private function estudio(Branch $unidad): Study
    {
        $payer = Payer::firstOrCreate(['name' => 'Público en General'], ['active' => true]);
        Modality::firstOrCreate(['code' => 'CEX'], ['name' => 'Consulta Externa', 'active' => true]);

        return Study::create([
            'patient_id' => Patient::factory()->create()->id, 'branch_id' => $unidad->id,
            'payer_id' => $payer->id, 'study_date' => now(),
        ]);
    }

    // ── B1 ───────────────────────────────────────────────────────────────────────────

    public function test_quien_solo_ve_facturacion_no_timbra_la_global(): void
    {
        $perfil = AccessProfile::create(['name' => 'Consulta de facturas', 'slug' => 'consulta-facturas', 'is_admin' => false, 'active' => true]);
        AccessProfileCapability::create(['access_profile_id' => $perfil->id, 'view_key' => 'menu.facturacion', 'capability' => 'ver', 'enabled' => true]);
        $consulta = User::factory()->create(['role' => UserRole::RECEPCION, 'active' => true, 'branch_id' => $this->a->id, 'access_profile_id' => $perfil->id]);

        $this->actingAs($consulta)->get('/facturas')->assertOk();
        $this->actingAs($consulta)->post('/facturas/global', ['payment_ids' => [1], 'date' => now()->toDateString()])
            ->assertForbidden();
    }

    public function test_admision_sigue_llegando_a_timbrar_la_global(): void
    {
        $admision = $this->usuario(UserRole::RECEPCION, 'admision');

        // Pasa la autorización y se detiene en la validación (no hay cobros con ese id).
        $this->actingAs($admision)->post('/facturas/global', ['payment_ids' => [999999], 'date' => now()->toDateString()])
            ->assertSessionHasErrors('payment_ids.0');
    }

    // ── B2 ───────────────────────────────────────────────────────────────────────────

    public function test_una_cuenta_demo_no_reemplaza_el_csd_en_facturapi(): void
    {
        $emisor = Emisor::create(['name' => 'Emisor ficticio', 'active' => true, 'facturapi_organization_id' => 'org_ficticia']);
        $facturapi = $this->mock(FacturapiClient::class);
        $facturapi->shouldNotReceive('uploadOrganizationCertificate');
        $demo = $this->usuario(UserRole::ADMIN, 'admin', ['is_demo' => true]);

        $this->actingAs($demo)->post("/emisores/{$emisor->id}/csd", $this->csd())
            ->assertSessionHasErrors('csd');
    }

    public function test_una_cuenta_real_si_carga_su_csd(): void
    {
        $emisor = Emisor::create(['name' => 'Emisor ficticio', 'active' => true, 'facturapi_organization_id' => 'org_ficticia']);
        $facturapi = $this->mock(FacturapiClient::class);
        $facturapi->shouldReceive('uploadOrganizationCertificate')->once();
        $facturapi->shouldReceive('getOrganization')->once()->andReturn([]);
        $admin = $this->usuario(UserRole::ADMIN, 'admin');

        $this->actingAs($admin)->post("/emisores/{$emisor->id}/csd", $this->csd())
            ->assertSessionHasNoErrors();
    }

    private function csd(): array
    {
        return [
            'cer' => UploadedFile::fake()->create('ficticio.cer', 2),
            'key' => UploadedFile::fake()->create('ficticio.key', 2),
            'password' => 'contrasena-ficticia',
        ];
    }

    // ── B3 ───────────────────────────────────────────────────────────────────────────

    public function test_el_capturista_no_anula_cargos_y_admision_si(): void
    {
        $estudio = $this->estudio($this->a);
        $tipo = StudyType::factory()->create(['billing_mode' => 'desglosada']);
        $estudio->studyTypes()->attach($tipo->id);
        $cargo = fn () => StudyCharge::create([
            'study_id' => $estudio->id, 'kind' => 'cargo', 'description' => 'Cargo ficticio',
            'quantity' => 1, 'unit_price' => 100, 'iva_rate' => 0.16, 'source' => 'manual',
        ]);
        $capturista = $this->usuario(UserRole::CAPTURISTA);
        $admision = $this->usuario(UserRole::RECEPCION, 'admision');

        $uno = $cargo();
        $this->actingAs($capturista)->postJson("/cuenta/cargos/{$uno->id}/anular", ['reason' => 'error ficticio'])
            ->assertForbidden();
        $this->assertNull($uno->fresh()->voided_at);

        $this->actingAs($admision)->postJson("/cuenta/cargos/{$uno->id}/anular", ['reason' => 'error ficticio'])
            ->assertOk();
        $this->assertNotNull($uno->fresh()->voided_at);
    }

    // ── B4 ───────────────────────────────────────────────────────────────────────────

    public function test_una_cotizacion_no_se_liga_a_la_cirugia_de_otra_unidad(): void
    {
        $admision = $this->usuario(UserRole::RECEPCION, 'admision');
        $tipo = StudyType::factory()->create();
        $cotizacion = Quote::create([
            'branch_id' => $this->a->id, 'client_name' => 'Prospecto Ficticio', 'status' => 'borrador',
            'study_type_id' => $tipo->id, 'created_by' => $admision->id,
        ]);
        $ajena = Surgery::create([
            'patient_id' => Patient::factory()->create()->id, 'branch_id' => $this->b->id,
            'scheduled_start' => now()->addWeek(), 'status' => 'por_confirmar', 'priority' => 'electiva',
        ]);
        $propia = Surgery::create([
            'patient_id' => Patient::factory()->create()->id, 'branch_id' => $this->a->id,
            'scheduled_start' => now()->addWeek(), 'status' => 'por_confirmar', 'priority' => 'electiva',
        ]);

        $this->actingAs($admision)->post("/cotizaciones/{$cotizacion->id}/cirugia", ['surgery_id' => $ajena->id])
            ->assertForbidden();
        $this->assertNull($cotizacion->fresh()->surgery_id);
        $this->assertNull($cotizacion->fresh()->patient_id);

        $this->actingAs($admision)->post("/cotizaciones/{$cotizacion->id}/cirugia", ['surgery_id' => $propia->id])
            ->assertRedirect();
        $this->assertSame($propia->id, $cotizacion->fresh()->surgery_id);
    }
}
