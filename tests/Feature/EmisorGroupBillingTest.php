<?php

namespace Tests\Feature;

use App\Domain\Billing\Services\InvoiceService;
use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Client;
use App\Models\Emisor;
use App\Models\Invoice;
use App\Models\Modality;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Payment;
use App\Models\PaymentCategory;
use App\Models\Setting;
use App\Models\Study;
use App\Models\StudyCost;
use App\Models\StudyType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * M4 · MULTI-RFC (28-ago-2026): una EMPRESA (grupo) factura con VARIOS RFC.
 *
 *  - La MADRE (`emisores.parent_id = NULL`) es el emisor por DEFAULT del grupo.
 *  - Los HIJOS son los RFC de cada médico; se eligen explícitamente al facturar y la
 *    compuerta vive en el SERVIDOR (un RFC inactivo se rechaza aunque el `<select>` lo
 *    ofrezca).
 *  - Cada RFC tiene sus propios datos fiscales y su propia organización de Facturapi:
 *    de ahí que el CSD sea por RFC.
 *
 * Cubre además la red de seguridad que nunca deja al sistema sin emisor por default.
 */
class EmisorGroupBillingTest extends TestCase
{
    use RefreshDatabase;

    private static int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        // `Setting` memoiza la tabla por PROCESO (static): con RefreshDatabase la BD se
        // revierte pero el cache no. Se limpia para que ViewAccess parta de cero.
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setAccessible(true);
        $prop->setValue(null, null);
    }

    // ---------------------------------------------------------------- helpers

    /**
     * Empresa madre + un RFC hijo (el del médico).
     *
     * La instalación ya trae su propia empresa madre (la deja la cadena de migraciones);
     * aquí se parte de cero para que el grupo bajo prueba sea el único.
     *
     * @return array{0: Emisor, 1: Emisor}
     */
    private function makeGrupo(): array
    {
        Emisor::query()->delete();

        $madre = Emisor::create([
            'name' => 'Hospital de Demostración',
            'rfc' => 'EKU9003173C9',
            'facturapi_organization_id' => 'org_madre',
            'default_sat_product_key' => '85121800',
            'default_sat_unit_key' => 'E48',
            'default_cfdi_use' => 'G03',
            'active' => true,
        ]);

        $hijo = Emisor::create([
            'parent_id' => $madre->id,
            'name' => 'Dra. Ana Sáenz Muñoz',
            'rfc' => 'SAMA800101AAA',
            'facturapi_organization_id' => 'org_hijo',
            'default_sat_product_key' => '85121800',
            'default_sat_unit_key' => 'E48',
            'default_cfdi_use' => 'G03',
            'active' => true,
        ]);

        return [$madre, $hijo];
    }

    private function branch(): Branch
    {
        return Branch::firstOrCreate(['name' => 'Unidad Principal']);
    }

    private function user(UserRole $role = UserRole::ADMIN): User
    {
        // Directo con forceCreate: `users` no tiene `email_verified_at`.
        return User::forceCreate([
            'name' => 'Usuario '.(++self::$seq),
            'email' => 'user'.self::$seq.'@his.test',
            'password' => bcrypt('secret'),
            'role' => $role,
            'active' => true,
            'branch_id' => $this->branch()->id,
        ]);
    }

    /** Cobro YA registrado del mes en curso, con un concepto facturable de $1,000 s/IVA. */
    private function makePayment(User $user): Payment
    {
        $modality = Modality::create(['name' => 'Cirugía', 'code' => 'QX'.(++self::$seq), 'active' => true]);
        $studyType = StudyType::create([
            'modality_id' => $modality->id,
            'name' => 'Procedimiento '.self::$seq,
            'active' => true,
        ]);
        $branch = $this->branch();
        $payer = Payer::create(['name' => 'Particular '.self::$seq]);
        $patient = Patient::create([
            'first_name' => 'Ana',
            'paternal_last_name' => 'López',
            'birth_date' => '1990-01-01',
            'gender' => 'F',
            'municipality' => 'CHIHUAHUA',
            'state' => 'CHIHUAHUA',
            'phone_primary' => '6251234567',
        ]);
        $study = Study::create([
            'patient_id' => $patient->id,
            'branch_id' => $branch->id,
            'payer_id' => $payer->id,
            'study_date' => now(),
        ]);
        StudyCost::create(['study_id' => $study->id, 'study_type_id' => $studyType->id, 'price' => 1000.0]);

        $payment = Payment::create([
            'branch_id' => $branch->id,
            'collected_by' => $user->id,
            'payment_method' => 'efectivo',
            'subtotal' => 1000.0,
            'tax' => 160.0,
            'discount_amount' => 0,
            'discount_type' => 'pesos',
            'total' => 1160.0,
        ]);
        $payment->studies()->attach($study->id);
        PaymentCategory::create([
            'payment_id' => $payment->id,
            'study_type_id' => $studyType->id,
            'amount' => 1000.0,
        ]);

        return $payment;
    }

    private function makeClient(User $user): Client
    {
        return Client::create([
            'legal_name' => 'PACIENTE DE PRUEBA',
            'tax_id' => 'XAXX010101000',
            'tax_system' => '616',
            'zip' => '31500',
            'default_cfdi_use' => 'G03',
            'created_by' => $user->id,
        ]);
    }

    /** Facturapi simulado: timbra sin salir a la red. */
    private function fakeFacturapi(): void
    {
        config(['services.facturapi.api_key' => 'sk_test']);
        Storage::fake('local');
        Http::fake([
            '*/invoices/*/xml' => Http::response('<cfdi/>', 200),
            '*/invoices/*/pdf' => Http::response('%PDF-1.4', 200),
            '*/customers*' => Http::response(['id' => 'cus_test'], 200),
            '*/invoices*' => Http::response([
                'id' => 'inv_test', 'uuid' => 'UUID-TEST-0001', 'folio_number' => 1, 'total' => 1160.0,
            ], 200),
        ]);
    }

    /** La migración que garantiza una empresa madre, invocable sobre el estado que arme el test. */
    private function runRootEmisorSafetyNet(): void
    {
        $migration = require database_path('migrations/2026_08_28_140010_ensure_root_emisor.php');
        $migration->up();
    }

    // ------------------------------------------------------- multi-RFC: modelo

    public function test_el_emisor_por_default_es_la_empresa_madre_no_un_rfc_hijo(): void
    {
        [$madre, $hijo] = $this->makeGrupo();

        // El hijo tiene id mayor: con el criterio viejo (`primer activo por id`) el default
        // seguiría siendo la madre por casualidad, pero si la madre se inactiva el default
        // NO puede caer en un RFC de médico. Por eso se filtra por raíz, no por id.
        $default = app(InvoiceService::class)->defaultEmisor();

        $this->assertSame($madre->id, $default->id);
        $this->assertTrue($default->isGroupParent());
        $this->assertNotSame($hijo->id, $default->id);
    }

    public function test_un_grupo_puede_tener_varios_rfc_y_se_pueden_agregar_mas_empresas(): void
    {
        [$madre, $hijo] = $this->makeGrupo();

        // Otra empresa (grupo) independiente: se pueden dar de alta libremente.
        $otraEmpresa = Emisor::create(['name' => 'Torre de Especialidades', 'active' => true]);

        $this->assertSame($madre->id, $hijo->groupId());
        $this->assertSame($madre->id, $madre->groupId());
        $this->assertTrue($hijo->inSameGroup($madre));
        $this->assertFalse($otraEmpresa->inSameGroup($madre));
        $this->assertCount(1, $madre->children()->get());
        $this->assertCount(2, Emisor::query()->roots()->get()); // dos empresas madre
    }

    /** El selector de facturación ofrece cada madre seguida de sus hijos ACTIVOS. */
    public function test_las_opciones_de_facturacion_traen_la_madre_primero_y_luego_sus_hijos(): void
    {
        [$madre, $hijo] = $this->makeGrupo();
        Emisor::create(['parent_id' => $madre->id, 'name' => 'RFC apagado', 'active' => false]);

        $options = Emisor::billingOptions();

        $this->assertSame([$madre->id, $hijo->id], array_column($options, 'id'));
        $this->assertTrue($options[0]['is_parent']);
        $this->assertFalse($options[1]['is_parent']);
        $this->assertSame($madre->name, $options[1]['group_name']);
    }

    // -------------------------------------------------- multi-RFC: facturación

    public function test_facturar_sin_elegir_rfc_usa_la_madre_del_grupo(): void
    {
        [$madre] = $this->makeGrupo();
        $this->fakeFacturapi();
        $user = $this->user();
        $payment = $this->makePayment($user);
        $client = $this->makeClient($user);

        $this->actingAs($user)->post(route('invoices.normal'), [
            'payment_id' => $payment->id,
            'client_id' => $client->id,
        ])->assertSessionHasNoErrors();

        $invoice = Invoice::firstOrFail();
        $this->assertSame($madre->id, $invoice->emisor_id);
        $this->assertSame(Invoice::STATUS_STAMPED, $invoice->status);
    }

    public function test_facturar_eligiendo_un_rfc_hijo_timbra_con_ese_rfc(): void
    {
        [$madre, $hijo] = $this->makeGrupo();
        $this->fakeFacturapi();
        $user = $this->user();
        $payment = $this->makePayment($user);
        $client = $this->makeClient($user);

        $this->actingAs($user)->post(route('invoices.normal'), [
            'payment_id' => $payment->id,
            'client_id' => $client->id,
            'emisor_id' => $hijo->id,   // el checkbox/selector del modal manda este id
        ])->assertSessionHasNoErrors();

        $invoice = Invoice::firstOrFail();
        $this->assertSame($hijo->id, $invoice->emisor_id);
        $this->assertNotSame($madre->id, $invoice->emisor_id);
    }

    /** La compuerta está en el servidor, no en el `<select>`. */
    public function test_no_se_puede_facturar_con_un_rfc_inactivo(): void
    {
        [, $hijo] = $this->makeGrupo();
        $hijo->update(['active' => false]);
        $this->fakeFacturapi();
        $user = $this->user();
        $payment = $this->makePayment($user);
        $client = $this->makeClient($user);

        $this->actingAs($user)->post(route('invoices.normal'), [
            'payment_id' => $payment->id,
            'client_id' => $client->id,
            'emisor_id' => $hijo->id,
        ])->assertSessionHasErrors('factura');

        $this->assertDatabaseCount('invoices', 0);
    }

    /** La factura global (público en general) también respeta el RFC elegido. */
    public function test_la_factura_global_tambien_se_puede_timbrar_con_un_rfc_hijo(): void
    {
        [, $hijo] = $this->makeGrupo();
        $this->fakeFacturapi();
        $user = $this->user();
        $payment = $this->makePayment($user);

        $this->actingAs($user)->post(route('invoices.global'), [
            'payment_ids' => [$payment->id],
            'date' => now()->toDateString(),
            'emisor_id' => $hijo->id,
        ])->assertSessionHasNoErrors();

        $invoice = Invoice::where('type', Invoice::TYPE_GLOBAL)->firstOrFail();
        $this->assertSame($hijo->id, $invoice->emisor_id);
    }

    // ------------------------------------------------------- altas y pantalla

    /** Alta de una empresa nueva (grupo) y de un RFC hijo desde /emisores. */
    public function test_admin_puede_crear_empresas_y_rfc_hijos(): void
    {
        $admin = $this->user();

        $this->actingAs($admin)->post(route('emisores.store'), ['name' => 'Empresa nueva'])
            ->assertSessionHasNoErrors();
        $empresa = Emisor::where('name', 'Empresa nueva')->firstOrFail();
        $this->assertNull($empresa->parent_id);

        $this->actingAs($admin)->post(route('emisores.store'), [
            'name' => 'Dr. Médico Socio',
            'parent_id' => $empresa->id,
        ])->assertSessionHasNoErrors();

        $hijo = Emisor::where('name', 'Dr. Médico Socio')->firstOrFail();
        $this->assertSame($empresa->id, $hijo->parent_id);
        $this->assertFalse($hijo->isGroupParent());
    }

    /** Un RFC hijo no puede colgar de otro hijo: la jerarquía es de UN nivel. */
    public function test_no_se_permite_anidar_un_rfc_hijo_bajo_otro_hijo(): void
    {
        [, $hijo] = $this->makeGrupo();

        $this->actingAs($this->user())->post(route('emisores.store'), [
            'name' => 'RFC anidado',
            'parent_id' => $hijo->id,
        ])->assertSessionHasErrors('emisor');

        $this->assertDatabaseMissing('emisores', ['name' => 'RFC anidado']);
    }

    /**
     * /emisores entrega los RFC ordenados por grupo: cada madre seguida de sus hijos, con
     * `parent_id` para que la pantalla los pueda agrupar.
     */
    public function test_la_pantalla_de_configuracion_lista_los_rfc_ordenados_por_grupo(): void
    {
        [$madre, $hijo] = $this->makeGrupo();

        $response = $this->actingAs($this->user())->get(route('emisores.index'));
        $response->assertOk();

        $emisores = collect($response->viewData('page')['props']['emisores']);
        $this->assertSame([$madre->id, $hijo->id], $emisores->pluck('id')->all());
        $this->assertNull($emisores->firstWhere('id', $madre->id)['parent_id']);
        $this->assertSame($madre->id, $emisores->firstWhere('id', $hijo->id)['parent_id']);
    }

    // ------------------------------------------------- empresa madre por default

    /**
     * La instalación arranca CON una empresa madre (la deja la cadena de migraciones), para que
     * la facturación no quede sin emisor por default.
     */
    public function test_la_instalacion_arranca_con_una_empresa_madre(): void
    {
        $madre = Emisor::query()->roots()->active()->orderBy('id')->first();
        $this->assertNotNull($madre, 'la instalación debe quedar con una empresa madre');
        $this->assertTrue($madre->isGroupParent());
        $this->assertSame('Hospital de Demostración', $madre->name);
    }

    /** Sin ninguna raíz, la red de seguridad siembra la madre de demostración, sin RFC inventado. */
    public function test_sin_empresa_madre_la_red_de_seguridad_siembra_una(): void
    {
        Emisor::query()->delete();

        $this->runRootEmisorSafetyNet();

        $madre = Emisor::query()->roots()->active()->orderBy('id')->first();
        $this->assertNotNull($madre, 'sin emisor por default la facturación queda muerta');
        $this->assertSame('Hospital de Demostración', $madre->name);
        $this->assertNull($madre->rfc, 'el RFC lo confirma el CSD, no se inventa');
    }

    /** La red de seguridad no toca al emisor que ya existe y es idempotente. */
    public function test_la_red_de_seguridad_respeta_al_emisor_existente_y_es_idempotente(): void
    {
        $madre = Emisor::query()->roots()->orderBy('id')->firstOrFail();
        $antes = $madre->only(['name', 'razon_social', 'active']);

        $this->runRootEmisorSafetyNet();
        $this->runRootEmisorSafetyNet();

        $this->assertSame(1, Emisor::count(), 'no debe duplicar ni borrar emisores propios');
        $this->assertSame($antes, $madre->fresh()->only(['name', 'razon_social', 'active']));
    }

    /**
     * up → down → up de la columna `parent_id` en SQLite: en el `down()` la FK se suelta
     * ANTES que la columna (misma llamada a Schema::table), que es lo que dispara la
     * reconstrucción de tabla de SQLite. Sin eso el rollback truena con
     * «unknown column parent_id in foreign key definition».
     */
    public function test_la_migracion_de_parent_id_revierte_y_vuelve_a_aplicarse(): void
    {
        $migration = require database_path('migrations/2026_08_28_140000_add_parent_id_to_emisores_table.php');

        $this->assertTrue(Schema::hasColumn('emisores', 'parent_id'));
        $filas = Emisor::count();

        $migration->down();
        $this->assertFalse(Schema::hasColumn('emisores', 'parent_id'));
        $this->assertSame($filas, Emisor::count(), 'el rollback no puede perder emisores');

        $migration->up();
        $this->assertTrue(Schema::hasColumn('emisores', 'parent_id'));

        // Y la columna vuelve a funcionar como jerarquía.
        [$madre, $hijo] = $this->makeGrupo();
        $this->assertSame($madre->id, $hijo->fresh()->parent_id);
    }
}
