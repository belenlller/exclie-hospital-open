<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Mail\InvoiceMail;
use App\Models\Client;
use App\Models\CompanyDocument;
use App\Models\Emisor;
use App\Models\Invoice;
use App\Models\Patient;
use App\Models\Setting;
use App\Models\Study;
use App\Models\User;
use App\Support\ClinicIdentity;
use Database\Seeders\ClinicIdentitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * IDENTIDAD DE LA CLÍNICA — el membrete es un DATO, no una constante.
 *
 * Qué destapó este paquete (28-ago-2026), y que ninguna prueba sostenía:
 *
 *  1. **Había DOS identidades compitiendo.** Configuración → «Datos de la empresa»
 *     escribía `Setting::company_*` que NINGÚN impreso leía; los impresos leían `Emisor`.
 *     El administrador corregía el domicilio y los documentos seguían saliendo con el
 *     domicilio DEMO del seeder. Eso es «no se visualiza bien».
 *  2. **El interior del domicilio se caía.** `emisores.num_int` existe y la pantalla de
 *     facturación lo captura, pero ni `print/layout` ni `pdf/clinical-layout` lo
 *     concatenaban: un «local 1» desaparecía de todos los impresos.
 *  3. **Las dos hojas membretadas decían cosas distintas.** La de navegador imprimía la
 *     licencia sanitaria COFEPRIS; la de dompdf no. Mismo establecimiento, dos pies.
 *  4. **Marcas AJENAS escritas a mano.** El diploma del cuadro de honor iba firmado
 *     «el RIS de origen» y los correos al paciente decían el nombre de otra clínica: otro sistema
 *     de la familia, no esta clínica.
 *
 * Y la regla que estas pruebas defienden hacia adelante: **ni un dato de marca en el
 * código.** Es la condición para que este árbol siga sirviendo como demo.
 */
class ClinicIdentityTest extends TestCase
{
    use RefreshDatabase;

    private static int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        // `Setting` memoiza la tabla por PROCESO: con RefreshDatabase la BD se revierte
        // pero el cache no, y la identidad quedaría pegada entre casos.
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setAccessible(true);
        $prop->setValue(null, null);
    }

    private function admin(): User
    {
        return User::forceCreate([
            'name' => 'Admin Identidad',
            'email' => 'identidad'.(++self::$seq).'@test.local',
            'password' => bcrypt('secret'),
            'role' => UserRole::ADMIN,
            'active' => true,
        ]);
    }

    /** Estudio mínimo: es la percha del impreso, no el objeto de la prueba. */
    private function study(): Study
    {
        $branchId = DB::table('branches')->insertGetId([
            'name' => 'Unidad Prueba', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $payerId = DB::table('payers')->insertGetId([
            'name' => 'Particular', 'active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $patient = Patient::forceCreate([
            'first_name' => 'Ana', 'paternal_last_name' => 'Pérez', 'maternal_last_name' => 'Ruiz',
            'gender' => 'Femenino', 'birth_date' => '1980-05-05', 'municipality' => 'Chihuahua',
            'phone_primary' => '6141234567',
        ]);

        return Study::forceCreate([
            'patient_id' => $patient->id,
            'branch_id' => $branchId,
            'payer_id' => $payerId,
            'study_date' => now(),
            'status' => \App\Enums\StudyStatus::GENERADO,
        ]);
    }

    /** Identidad comercial capturada en Configuración (sin tocar código). */
    private function capturarIdentidad(array $overrides = []): void
    {
        $datos = array_merge([
            'company_name' => 'Clínica de Prueba S.C.',
            'company_address_ref' => 'Plaza Ficticia',
            'company_street' => 'Calle Inventada #100, local 1',
            'company_colonia' => 'Valle Imaginario',
            'company_zip' => '00000',
            'company_city' => 'Chihuahua',
            'company_state' => 'Chih.',
            'company_phone' => '555 123 4567',
            'company_email' => 'contacto@clinica.test',
            'company_license' => 'LIC-TEST-0001',
        ], $overrides);

        foreach ($datos as $k => $v) {
            Setting::set($k, $v);
        }
    }

    // ── 1. El impreso toma la identidad de la CONFIGURACIÓN ───────────────

    public function test_el_impreso_toma_la_identidad_de_la_configuracion_y_no_del_emisor(): void
    {
        // El emisor fiscal dice OTRA cosa a propósito: si el impreso lo prefiriera al
        // ajuste de Configuración, aquí se vería el domicilio fiscal en el membrete.
        Emisor::create([
            'name' => 'Razón Social Fiscal SA de CV', 'rfc' => 'AAA010101AAA',
            'calle' => 'Domicilio Fiscal', 'num_ext' => '6103', 'colonia' => 'Otra Colonia',
            'municipio' => 'Chihuahua', 'estado' => 'Chihuahua', 'codigo_postal' => '00001',
            'active' => true,
        ]);
        $this->capturarIdentidad();

        $study = $this->study();
        $html = $this->actingAs($this->admin())
            ->get("/studies/{$study->id}/print/cirugia-segura")
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Clínica de Prueba S.C.', $html);
        $this->assertStringContainsString('Plaza Ficticia', $html);
        // El INTERIOR del domicilio: es justo lo que se perdía antes.
        $this->assertStringContainsString('local 1', $html);
        $this->assertStringContainsString('Col. Valle Imaginario', $html);
        $this->assertStringContainsString('C.P. 00000', $html);
        $this->assertStringContainsString('Tel. 555 123 4567', $html);
        $this->assertStringContainsString('LIC-TEST-0001', $html);

        // Y NO el domicilio fiscal: son dos identidades del mismo negocio.
        $this->assertStringNotContainsString('Domicilio Fiscal', $html);
        $this->assertStringNotContainsString('Razón Social Fiscal', $html);
    }

    public function test_cambiar_el_dato_en_configuracion_cambia_el_impreso(): void
    {
        $this->capturarIdentidad();
        $study = $this->study();
        $admin = $this->admin();

        $antes = $this->actingAs($admin)->get("/studies/{$study->id}/print/cirugia-segura")->getContent();
        $this->assertStringContainsString('Clínica de Prueba S.C.', $antes);

        // Se edita desde la PANTALLA, no tocando la BD a mano: se prueba el camino real.
        $this->actingAs($admin)->post('/configuracion/empresa', [
            'name' => 'Hospital Renombrado A.C.',
            'address_ref' => 'Torre Nueva',
            'street' => 'Otra Calle #200, interior 7',
            'colonia' => 'Centro',
            'zip' => '31000',
            'city' => 'Chihuahua',
            'state' => 'Chih.',
            'phone' => '614 000 0000',
            'license' => 'LIC-NUEVA-9',
        ])->assertRedirect();

        $despues = $this->actingAs($admin)->get("/studies/{$study->id}/print/cirugia-segura")->getContent();
        $this->assertStringContainsString('Hospital Renombrado A.C.', $despues);
        $this->assertStringContainsString('interior 7', $despues);
        $this->assertStringContainsString('LIC-NUEVA-9', $despues);
        // Lo viejo desapareció: si quedara, es que algo cachea la identidad de más.
        $this->assertStringNotContainsString('Clínica de Prueba S.C.', $despues);
        $this->assertStringNotContainsString('Plaza Ficticia', $despues);
    }

    public function test_sin_configuracion_el_membrete_cae_al_emisor_fiscal_con_su_interior(): void
    {
        // Instalación recién levantada: nadie capturó Configuración todavía. El membrete
        // no puede salir mudo — se cae al emisor, y ese respaldo TAMBIÉN debe traer
        // el interior del domicilio, que era la mitad que se perdía.
        // Se parte de cero: las migraciones dejan sembrado un emisor de esta instalación.
        Emisor::query()->delete();
        Emisor::create([
            'name' => 'Unidad Médica Respaldo', 'calle' => 'Av. Respaldo', 'num_ext' => '10',
            'num_int' => 'local 1', 'colonia' => 'Centro', 'municipio' => 'Chihuahua',
            'estado' => 'Chihuahua', 'codigo_postal' => '31000', 'telefono' => '614 111 1111',
            'licencia_sanitaria' => 'LIC-RESPALDO', 'active' => true,
        ]);

        $org = ClinicIdentity::current();

        $this->assertSame('Unidad Médica Respaldo', $org->name);
        $this->assertContains('Av. Respaldo 10, local 1', $org->addressLines);
        $this->assertSame('LIC-RESPALDO', $org->license);
    }

    // ── 2. Las DOS hojas membretadas dicen lo mismo ───────────────────────

    public function test_las_dos_hojas_membretadas_leen_la_misma_fuente(): void
    {
        foreach (['print/layout.blade.php', 'pdf/clinical-layout.blade.php'] as $rel) {
            $blade = file_get_contents(resource_path('views/'.$rel));

            $this->assertStringContainsString(
                'ClinicIdentity::current()',
                $blade,
                "{$rel} dejó de leer la fuente única de identidad.",
            );
            // La licencia sanitaria iba SOLO en la hoja de navegador: mismo
            // establecimiento, dos pies distintos según qué documento se imprimiera.
            $this->assertStringContainsString(
                'Licencia Sanitaria',
                $blade,
                "{$rel} no imprime la licencia sanitaria COFEPRIS del establecimiento.",
            );
        }
    }

    public function test_ningun_impreso_ni_correo_lleva_la_marca_escrita_en_el_codigo(): void
    {
        // si la marca del cliente queda en el código, este repo deja de poder
        // abrirse como demo. Se revisan los impresos y los correos que SALEN del sistema.
        $archivos = array_merge(
            glob(resource_path('views/print/*.blade.php')) ?: [],
            glob(resource_path('views/pdf/*.blade.php')) ?: [],
            glob(resource_path('views/emails/*.blade.php')) ?: [],
            glob(app_path('Mail/*.php')) ?: [],
        );
        $this->assertNotEmpty($archivos);

        // Marcas de clientes concretos que ya aparecieron quemadas aquí: se buscan por huella
        // (Tests\Support\ClientTraces), sin escribir la lista en claro.
        foreach ($archivos as $archivo) {
            $contenido = (string) file_get_contents($archivo);
            // Los comentarios explican POR QUÉ se quitó cada marca; lo que importa es
            // que no quede en el código que se ejecuta.
            $sinComentarios = (string) preg_replace(['/\{\{--.*?--\}\}/s', '/^\s*(\/\/|\*|\/\*).*$/m'], '', $contenido);

            $this->assertSame(
                [],
                \Tests\Support\ClientTraces::find($sinComentarios),
                basename($archivo).' trae la marca de un cliente escrita en el código: va por configuración.',
            );
        }
    }

    // ── 3. La identidad comercial se siembra; la FISCAL no se inventa ─────
    //
    // Adaptación de esta variante: el seeder siembra solo la identidad comercial (datos de
    // demostración) y deja el RFC y la razón social del emisor como estén: la identidad fiscal
    // la captura cada instalación con su Constancia de Situación Fiscal.

    public function test_el_seeder_siembra_la_identidad_comercial_y_no_inventa_la_fiscal(): void
    {
        $antes = Emisor::query()->roots()->orderBy('id')->first()?->only(['rfc', 'razon_social', 'regimen_fiscal']);

        $this->seed(ClinicIdentitySeeder::class);

        $madre = Emisor::query()->roots()->orderBy('id')->first();
        $this->assertSame($antes, $madre?->only(['rfc', 'razon_social', 'regimen_fiscal']), 'El seeder no toca la identidad fiscal.');
        $this->assertNull($madre?->facturapi_organization_id, 'El CSD no se inventa.');

        $org = ClinicIdentity::current();
        $this->assertSame(ClinicIdentitySeeder::NOMBRE_DEMO, $org->name);
        $this->assertContains('Av. Ficticia No. 100', $org->addressLines);
        $this->assertSame('555 000 0000', $org->phone);
        $this->assertNull($org->license, 'La licencia sanitaria no se inventa: NULL a propósito.');
    }

    public function test_el_seeder_es_idempotente_y_no_pisa_lo_que_capturo_la_clinica(): void
    {
        $this->seed(ClinicIdentitySeeder::class);

        // La clínica corrige un dato a mano en Configuración…
        Setting::set('company_phone', '614 999 8877');
        $madre = Emisor::query()->roots()->orderBy('id')->firstOrFail();
        $madre->update(['telefono' => '614 555 4433']);

        // …y el seeder vuelve a correr (ProductionBaseSeeder corre en CADA arranque).
        $this->seed(ClinicIdentitySeeder::class);
        $this->seed(ClinicIdentitySeeder::class);

        $this->assertSame('614 999 8877', Setting::get('company_phone'));
        $this->assertSame('614 555 4433', $madre->fresh()->telefono);
        // Y no duplicó la empresa madre.
        $this->assertSame(1, Emisor::query()->roots()->count());
    }

    // ── 4. Carga de documentos de la empresa ──────────────────────────────

    public function test_la_carga_de_documentos_guarda_y_lista(): void
    {
        $disk = (string) config('filesystems.uploads_disk', 'local');
        Storage::fake($disk);
        $admin = $this->admin();

        $this->actingAs($admin)->post('/configuracion/documentos', [
            'type' => 'csf',
            'name' => 'Constancia de situación fiscal 2026',
            'file' => UploadedFile::fake()->create('csf.pdf', 40, 'application/pdf'),
            'issued_on' => '2026-07-09',
        ])->assertRedirect();

        $doc = CompanyDocument::firstOrFail();
        $this->assertSame('csf', $doc->type);
        $this->assertSame('csf.pdf', $doc->original_name);
        $this->assertSame($admin->id, $doc->uploaded_by);
        // El archivo va al disco PRIVADO: la CSF trae RFC y domicilio fiscal.
        Storage::disk($disk)->assertExists($doc->file_path);

        // …y se LISTA en la pantalla (guardar sin listar no sirve de nada).
        $this->actingAs($admin)->get('/configuracion')
            ->assertInertia(fn ($page) => $page
                ->has('companyDocuments', 1)
                ->where('companyDocuments.0.name', 'Constancia de situación fiscal 2026')
                ->where('companyDocuments.0.type_label', 'Constancia de situación fiscal'));

        // Se descarga y se borra.
        $this->actingAs($admin)->get("/configuracion/documentos/{$doc->id}")->assertOk();
        $this->actingAs($admin)->delete("/configuracion/documentos/{$doc->id}")->assertRedirect();
        $this->assertSame(0, CompanyDocument::count());
        Storage::disk($disk)->assertMissing($doc->file_path);
    }

    public function test_solo_el_admin_carga_documentos_de_la_empresa(): void
    {
        Storage::fake((string) config('filesystems.uploads_disk', 'local'));

        $recepcion = User::forceCreate([
            'name' => 'Recepción', 'email' => 'recep'.(++self::$seq).'@test.local',
            'password' => bcrypt('secret'), 'role' => UserRole::RECEPCION, 'active' => true,
        ]);

        $this->actingAs($recepcion)->post('/configuracion/documentos', [
            'type' => 'licencia',
            'name' => 'Licencia',
            'file' => UploadedFile::fake()->create('lic.pdf', 10, 'application/pdf'),
        ])->assertForbidden();

        $this->assertSame(0, CompanyDocument::count());
    }

    // ── 5. Reenvío del CFDI con correo de salida configurable ─────────────

    public function test_el_reenvio_del_cfdi_sale_del_correo_configurado_y_no_de_una_constante(): void
    {
        Mail::fake();
        Setting::set('billing_from_email', 'facturacion@clinica.test');
        $this->capturarIdentidad();

        $client = Client::create([
            'legal_name' => 'CLIENTE PRUEBA', 'tax_id' => 'AAA010101AAA',
            'tax_system' => '601', 'zip' => '31000', 'email' => 'cliente@test.local',
            'default_cfdi_use' => 'G03',
        ]);
        $emisor = Emisor::create(['name' => 'Emisor Prueba', 'active' => true]);
        $branchId = DB::table('branches')->insertGetId([
            'name' => 'Unidad Factura', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $invoice = Invoice::forceCreate([
            'client_id' => $client->id,
            'emisor_id' => $emisor->id,
            'branch_id' => $branchId,
            'type' => Invoice::TYPE_NORMAL,
            'status' => Invoice::STATUS_STAMPED,
            'uuid' => 'UUID-PRUEBA-1',
            'total' => 1160.00,
            'facturapi_invoice_id' => 'fac_1',
            'pdf_path' => 'facturas/uuid.pdf',
            'xml_path' => 'facturas/uuid.xml',
        ]);

        $disk = (string) config('filesystems.uploads_disk', 'local');
        Storage::fake($disk);
        Storage::disk($disk)->put('facturas/uuid.pdf', '%PDF-1.4 prueba');
        Storage::disk($disk)->put('facturas/uuid.xml', '<cfdi:Comprobante/>');

        // «Reenviar» casi siempre es «mándasela a OTRO» (el contador del paciente).
        $this->actingAs($this->admin())
            ->post("/facturas/{$invoice->id}/email", ['email' => 'contador@otro.test'])
            ->assertRedirect();

        Mail::assertSent(InvoiceMail::class, function (InvoiceMail $mail) {
            $sobre = $mail->envelope();

            return $mail->hasTo('contador@otro.test')
                // La dirección de salida viene del AJUSTE, no de una constante.
                && $sobre->from?->address === 'facturacion@clinica.test'
                // El XML es el que vale ante el SAT: un reenvío sin XML obliga a pedirlo otra vez.
                && count($mail->files) === 2
                && array_key_exists('CFDI-UUID-PRUEBA-1.xml', $mail->files);
        });
    }

    public function test_el_reenvio_avisa_cuando_no_hay_a_quien_enviar(): void
    {
        Mail::fake();
        $client = Client::create([
            'legal_name' => 'SIN CORREO', 'tax_id' => 'AAA010101AAA',
            'tax_system' => '601', 'zip' => '31000', 'default_cfdi_use' => 'G03',
        ]);
        $branchId = DB::table('branches')->insertGetId([
            'name' => 'Unidad Factura', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $emisor = Emisor::create(['name' => 'Emisor Prueba', 'active' => true]);
        $invoice = Invoice::forceCreate([
            'client_id' => $client->id, 'emisor_id' => $emisor->id, 'branch_id' => $branchId,
            'type' => Invoice::TYPE_NORMAL,
            'status' => Invoice::STATUS_STAMPED, 'total' => 100,
            'facturapi_invoice_id' => 'fac_2',
        ]);

        $this->actingAs($this->admin())
            ->post("/facturas/{$invoice->id}/email")
            ->assertSessionHasErrors('factura');

        Mail::assertNothingSent();
    }

    // ── 6. La pantalla y el backend no se separan ─────────────────────────
    //
    // Lección cara del 28-ago: Inventarios respondía perfecto en el servidor y la
    // pantalla estaba rota porque no declaraba los props que le mandaban. Aquí se
    // agregaron props (`letterhead`, `fiscal`, `companyDocuments`…) y una tarjeta
    // nueva: este caso LEE el .vue para que no vuelva a pasar.

    public function test_la_pantalla_de_configuracion_declara_lo_que_su_plantilla_usa(): void
    {
        $path = resource_path('js/Pages/Settings.vue');
        $this->assertFileExists($path);
        $vue = file_get_contents($path);

        // `Settings.vue` es `<script setup>` ARRIBA y plantilla abajo: se corta al cierre.
        $corte = strpos($vue, '</script>');
        $this->assertNotFalse($corte, 'Settings.vue perdió su bloque <script setup>.');
        $script = substr($vue, 0, $corte);
        $template = substr($vue, $corte);

        // 1. Lo que sirve SettingsController::index tiene que estar DECLARADO como prop.
        foreach (['letterhead', 'fiscal', 'companyDocuments', 'companyDocumentTypes'] as $prop) {
            $this->assertStringContainsString($prop, $template, "La plantilla dejó de usar `{$prop}`.");
            $this->assertMatchesRegularExpression(
                '/^\s{2}'.$prop.':/m',
                $script,
                "Settings.vue usa `{$prop}` en la plantilla pero no lo declara como prop: llega del backend y se tira.",
            );
        }

        // 2. Cada helper que la plantilla invoca tiene que existir en el script.
        foreach (['saveDocument', 'deleteDocument', 'saveCompany'] as $helper) {
            $this->assertStringContainsString($helper, $template, "La plantilla dejó de usar `{$helper}`.");
            $this->assertMatchesRegularExpression(
                '/(function\s+'.$helper.'\s*\(|const\s+'.$helper.'\s*=)/',
                $script,
                "Settings.vue llama a `{$helper}` en la plantilla y no lo define en el script.",
            );
        }

        // 3. Los campos del domicilio ESTRUCTURADO tienen que estar en el formulario: si
        //    alguien vuelve al campo libre único, el interior se pierde otra vez.
        foreach (['address_ref', 'street', 'colonia', 'zip', 'city', 'state', 'license', 'billing_from_email'] as $campo) {
            $this->assertStringContainsString(
                'companyForm.'.$campo,
                $template,
                "El formulario de empresa perdió el campo `{$campo}`.",
            );
            $this->assertStringContainsString($campo.':', $script, "`companyForm` no inicializa `{$campo}`.");
        }
    }

    public function test_la_pantalla_de_facturas_tiene_boton_para_reenviar(): void
    {
        // La ruta `POST /facturas/{id}/email` existía desde el paquete de facturación y
        // NINGÚN botón la llamaba: backend correcto, pantalla sin la función pedida.
        $vue = file_get_contents(resource_path('js/Pages/Invoices.vue'));

        $this->assertStringContainsString('resendInvoice', $vue);
        $this->assertStringContainsString('/email', $vue);
        $this->assertStringContainsString('billingFromEmail', $vue);
    }
}
