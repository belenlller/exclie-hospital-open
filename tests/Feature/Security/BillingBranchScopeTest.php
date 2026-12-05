<?php

namespace Tests\Feature\Security;

use App\Enums\PaymentMethod;
use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Client;
use App\Models\Emisor;
use App\Models\Invoice;
use App\Models\Modality;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Payment;
use App\Models\Setting;
use App\Models\Study;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * M4 (revisión de seguridad 2026-11-23): RECIBOS Y FACTURAS CON ALCANCE POR UNIDAD, Y EL
 * CAPTURISTA YA NO CANCELA CFDI.
 *
 * Bastaba el gate `cobrar` o `facturar` para abrir el recibo o la factura de cualquier unidad
 * cambiando el id, listar las facturas de todas, juntar cobros ajenos en la global y cancelar
 * ante el SAT siendo Capturista (perfil de «solo agregar»). Mismo criterio que `StudyPolicy` y
 * `User::scopedBranch()`: sin «ver todas las unidades», solo la propia.
 */
class BillingBranchScopeTest extends TestCase
{
    use RefreshDatabase;

    private Branch $a;

    private Branch $b;

    private User $recepcionA;

    private User $admin;

    private Emisor $emisor;

    private Client $cliente;

    protected function setUp(): void
    {
        parent::setUp();
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setAccessible(true);
        $prop->setValue(null, null);

        $this->a = Branch::factory()->create(['name' => 'Unidad A']);
        $this->b = Branch::factory()->create(['name' => 'Unidad B']);
        $this->recepcionA = $this->usuario(UserRole::RECEPCION, $this->a);
        $this->admin = $this->usuario(UserRole::ADMIN, $this->a);
        $this->emisor = Emisor::create(['name' => 'Emisor ficticio', 'active' => true]);
        $this->cliente = Client::create([
            'legal_name' => 'CLIENTE FICTICIO', 'tax_id' => 'AAA010101AAA',
            'tax_system' => '601', 'zip' => '31000', 'email' => 'cliente@ejemplo.test',
            'default_cfdi_use' => 'G03',
        ]);
        $disk = (string) config('filesystems.uploads_disk', 'local');
        Storage::fake($disk);
        Storage::disk($disk)->put('facturas/f.pdf', '%PDF-1.4 prueba');
        Storage::disk($disk)->put('facturas/f.xml', '<cfdi:Comprobante/>');
    }

    private function usuario(UserRole $rol, Branch $unidad): User
    {
        static $n = 0;

        return User::forceCreate([
            'name' => 'Persona ficticia '.(++$n), 'email' => "persona{$n}@ejemplo.test",
            'password' => bcrypt('secreto-ficticio'), 'role' => $rol,
            'branch_id' => $unidad->id, 'active' => true,
        ]);
    }

    private function estudio(Branch $unidad): Study
    {
        $payer = Payer::firstOrCreate(['name' => 'Público en General'], ['active' => true]);
        Modality::firstOrCreate(['code' => 'CEX'], ['name' => 'Consulta Externa', 'active' => true]);
        $paciente = Patient::factory()->create();

        return Study::create([
            'patient_id' => $paciente->id, 'branch_id' => $unidad->id,
            'payer_id' => $payer->id, 'study_date' => now(),
        ]);
    }

    private function cobro(Branch $unidad): Payment
    {
        $pago = Payment::create([
            'branch_id' => $unidad->id, 'collected_by' => $this->admin->id,
            'payment_method' => PaymentMethod::EFECTIVO->value,
            'subtotal' => 100, 'tax' => 16, 'discount_amount' => 0, 'discount_type' => 'pesos', 'total' => 116,
        ]);
        $pago->studies()->attach($this->estudio($unidad)->id);

        return $pago;
    }

    private function factura(Branch $unidad, string $estado = Invoice::STATUS_STAMPED): Invoice
    {
        return Invoice::forceCreate([
            'client_id' => $this->cliente->id, 'emisor_id' => $this->emisor->id, 'branch_id' => $unidad->id,
            'type' => Invoice::TYPE_NORMAL, 'status' => $estado, 'uuid' => 'UUID-'.uniqid(), 'total' => 116,
            'facturapi_invoice_id' => 'fac_'.uniqid(), 'pdf_path' => 'facturas/f.pdf', 'xml_path' => 'facturas/f.xml',
        ]);
    }

    // ── Recibos ──────────────────────────────────────────────────────────────────────

    public function test_el_recibo_de_otra_unidad_no_se_abre_cambiando_el_id(): void
    {
        $this->actingAs($this->recepcionA)->get('/payments/'.$this->cobro($this->b)->id.'/receipt')->assertForbidden();
    }

    public function test_el_recibo_de_la_propia_unidad_y_el_de_quien_ve_todas_si_se_abren(): void
    {
        $this->actingAs($this->recepcionA)->get('/payments/'.$this->cobro($this->a)->id.'/receipt')->assertOk();
        $this->actingAs($this->admin)->get('/payments/'.$this->cobro($this->b)->id.'/receipt')->assertOk();
    }

    // ── Facturas por id ──────────────────────────────────────────────────────────────

    public function test_la_factura_de_otra_unidad_no_se_descarga_reenvia_ni_cancela(): void
    {
        $ajena = $this->factura($this->b);
        $this->actingAs($this->recepcionA);

        $this->get("/facturas/{$ajena->id}/pdf")->assertForbidden();
        $this->get("/facturas/{$ajena->id}/xml")->assertForbidden();
        $this->post("/facturas/{$ajena->id}/email", ['email' => 'x@ejemplo.test'])->assertForbidden();
        $this->post("/facturas/{$ajena->id}/cancelar", ['motive' => '02'])->assertForbidden();

        $this->assertSame(Invoice::STATUS_STAMPED, $ajena->fresh()->status);
    }

    public function test_la_factura_propia_y_la_de_quien_ve_todas_si_se_descargan(): void
    {
        $this->actingAs($this->recepcionA)->get('/facturas/'.$this->factura($this->a)->id.'/pdf')->assertOk();
        $this->actingAs($this->admin)->get('/facturas/'.$this->factura($this->b)->id.'/xml')->assertOk();
    }

    public function test_el_listado_solo_trae_las_facturas_de_la_unidad(): void
    {
        $propia = $this->factura($this->a);
        $ajena = $this->factura($this->b);

        $ids = fn (User $u) => collect($this->actingAs($u)->get('/facturas')->assertOk()
            ->viewData('page')['props']['invoices']['data'])->pluck('id')->all();

        $this->assertSame([$propia->id], $ids($this->recepcionA));
        $this->assertEqualsCanonicalizing([$propia->id, $ajena->id], $ids($this->admin));
    }

    // ── Altas que juntan cobros o procedimientos ─────────────────────────────────────

    public function test_la_global_no_ofrece_ni_timbra_cobros_de_otra_unidad(): void
    {
        $propio = $this->cobro($this->a);
        $ajeno = $this->cobro($this->b);

        $ofrecidos = collect($this->actingAs($this->recepcionA)
            ->getJson('/facturas/global/pendientes?branch_id='.$this->b->id.'&date='.now()->toDateString())
            ->assertOk()->json('payments'))->pluck('id')->all();
        $this->assertNotContains($ajeno->id, $ofrecidos);

        $this->actingAs($this->recepcionA)
            ->post('/facturas/global', ['payment_ids' => [$ajeno->id], 'date' => now()->toDateString()])
            ->assertForbidden();
        $this->assertDatabaseCount('invoices', 0);
        $this->assertNotNull($propio);
    }

    public function test_no_se_factura_el_cobro_de_otra_unidad_ni_se_crea_su_cliente(): void
    {
        $ajeno = $this->cobro($this->b);
        $clientes = Client::count();

        $this->actingAs($this->recepcionA)->post('/facturas/normal', [
            'payment_id' => $ajeno->id,
            'client' => ['legal_name' => 'NUEVO FICTICIO', 'tax_id' => 'BBB010101BBB', 'tax_system' => '601',
                'zip' => '31000', 'default_cfdi_use' => 'G03'],
        ])->assertForbidden();

        $this->assertSame($clientes, Client::count());
        $this->assertDatabaseCount('invoices', 0);
    }

    public function test_la_concentradora_no_lista_ni_cobra_procedimientos_de_otra_unidad(): void
    {
        $ajeno = $this->estudio($this->b);
        $propio = $this->estudio($this->a);

        $ids = collect($this->actingAs($this->recepcionA)
            ->getJson('/facturas/concentradora/pendientes?payer_id='.$ajeno->payer_id)
            ->assertOk()->json('studies'))->pluck('id')->all();
        $this->assertSame([$propio->id], $ids);

        $this->actingAs($this->recepcionA)->post('/facturas/concentradora', [
            'payer_id' => $ajeno->payer_id, 'study_ids' => [$ajeno->id], 'payment_method' => '03',
            'client_id' => $this->cliente->id,
        ])->assertForbidden();
        $this->assertFalse($ajeno->fresh()->payments()->exists());
    }

    // ── Cancelar CFDI ────────────────────────────────────────────────────────────────

    public function test_el_capturista_no_cancela_un_cfdi_ni_de_su_unidad(): void
    {
        $factura = $this->factura($this->a);

        $this->actingAs($this->usuario(UserRole::CAPTURISTA, $this->a))
            ->post("/facturas/{$factura->id}/cancelar", ['motive' => '02'])
            ->assertForbidden();

        $this->assertSame(Invoice::STATUS_STAMPED, $factura->fresh()->status);
    }

    public function test_admision_y_administracion_si_llegan_a_cancelar(): void
    {
        // Una factura en borrador: pasa la autorización y la rechaza el servicio («solo una
        // timbrada se cancela») sin hablar con el PAC. Lo que se prueba es que NO es 403.
        foreach ([$this->recepcionA, $this->usuario(UserRole::ADMINISTRATIVO, $this->a), $this->admin] as $u) {
            $borrador = $this->factura($this->a, Invoice::STATUS_DRAFT);
            $this->actingAs($u)->post("/facturas/{$borrador->id}/cancelar", ['motive' => '02'])
                ->assertRedirect()->assertSessionHasErrors('factura');
        }
    }
}
