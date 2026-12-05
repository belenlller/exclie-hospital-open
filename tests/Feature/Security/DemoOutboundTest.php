<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Mail\InvoiceMail;
use App\Models\AiWallet;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Client;
use App\Models\Emisor;
use App\Models\Invoice;
use App\Models\Setting;
use App\Models\User;
use App\Support\ClinicMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * A3 (revisión de seguridad 2026-11-23): LO QUE SALE DE LA DEMO QUEDA CONTENIDO.
 *
 * Con los accesos rápidos, cualquiera en internet entra a la demo como Administrador o Admisión.
 * Dentro hay datos ficticios; lo que sale cuesta de verdad: el reenvío del CFDI aceptaba
 * cualquier destinatario y la IA se paga por llamada. Se prueba que una cuenta de demostración
 * solo escribe a los destinos permitidos y tiene cupo de IA, y que una cuenta real sigue igual.
 */
class DemoOutboundTest extends TestCase
{
    use RefreshDatabase;

    private Branch $unidad;

    protected function setUp(): void
    {
        parent::setUp();
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setAccessible(true);
        $prop->setValue(null, null);

        $this->unidad = Branch::factory()->create(['name' => 'Unidad de prueba']);
        config(['demo.mail_allowed' => [], 'demo.ai_per_ip_hour' => 20, 'demo.ai_per_day' => 150]);
    }

    private function cuenta(bool $demo): User
    {
        static $n = 0;

        return User::forceCreate([
            'name' => $demo ? 'Cuenta de demostración' : 'Cuenta real ficticia',
            'email' => ($demo ? 'demo' : 'real').(++$n).'@ejemplo.test',
            'password' => bcrypt('secreto-ficticio'),
            'role' => UserRole::ADMIN,
            'branch_id' => $this->unidad->id,
            'is_demo' => $demo,
            'active' => true,
        ]);
    }

    private function facturaTimbrada(): Invoice
    {
        $client = Client::create([
            'legal_name' => 'CLIENTE FICTICIO', 'tax_id' => 'AAA010101AAA',
            'tax_system' => '601', 'zip' => '31000', 'email' => 'cliente@ejemplo.test',
            'default_cfdi_use' => 'G03',
        ]);
        $disk = (string) config('filesystems.uploads_disk', 'local');
        Storage::fake($disk);
        Storage::disk($disk)->put('facturas/f.pdf', '%PDF-1.4 prueba');
        Storage::disk($disk)->put('facturas/f.xml', '<cfdi:Comprobante/>');

        return Invoice::forceCreate([
            'client_id' => $client->id,
            'emisor_id' => Emisor::create(['name' => 'Emisor ficticio', 'active' => true])->id,
            'branch_id' => $this->unidad->id,
            'type' => Invoice::TYPE_NORMAL,
            'status' => Invoice::STATUS_STAMPED,
            'uuid' => 'UUID-FICTICIO-1',
            'total' => 116,
            'facturapi_invoice_id' => 'fac_ficticio',
            'pdf_path' => 'facturas/f.pdf',
            'xml_path' => 'facturas/f.xml',
        ]);
    }

    // ── Reenvío del CFDI ───────────────────────────────────────────────────────────

    public function test_una_cuenta_demo_no_reenvia_el_cfdi_a_un_correo_cualquiera(): void
    {
        Mail::fake();
        $factura = $this->facturaTimbrada();

        $this->actingAs($this->cuenta(true))
            ->post("/facturas/{$factura->id}/email", ['email' => 'quien-sea@otro.test'])
            ->assertSessionHasErrors('factura');

        Mail::assertNothingSent();
    }

    public function test_una_cuenta_demo_si_escribe_a_un_destino_permitido(): void
    {
        Mail::fake();
        config(['demo.mail_allowed' => ['exclie.test']]);
        $factura = $this->facturaTimbrada();

        $this->actingAs($this->cuenta(true))
            ->post("/facturas/{$factura->id}/email", ['email' => 'demo@exclie.test'])
            ->assertSessionHasNoErrors();

        Mail::assertSent(InvoiceMail::class, fn (InvoiceMail $m) => $m->hasTo('demo@exclie.test'));
    }

    public function test_una_cuenta_real_reenvia_a_quien_sea_como_siempre(): void
    {
        Mail::fake();
        $factura = $this->facturaTimbrada();

        $this->actingAs($this->cuenta(false))
            ->post("/facturas/{$factura->id}/email", ['email' => 'contador@otro.test'])
            ->assertSessionHasNoErrors();

        Mail::assertSent(InvoiceMail::class, fn (InvoiceMail $m) => $m->hasTo('contador@otro.test'));
    }

    // ── Red de seguridad: cualquier correo disparado por una cuenta demo ─────────────

    private function enviados(): int
    {
        return Mail::mailer('array')->getSymfonyTransport()->messages()->count();
    }

    public function test_cualquier_correo_que_dispare_una_cuenta_demo_no_sale_y_queda_asentado(): void
    {
        config(['mail.default' => 'array']);
        $demo = $this->cuenta(true);
        $this->actingAs($demo);

        Mail::raw('Texto ficticio', fn ($m) => $m->to('paciente@otro.test')->subject('Prueba'));

        $this->assertSame(0, $this->enviados());
        $this->assertTrue(AuditLog::where('user_id', $demo->id)->where('action', 'DEMO_MAIL_BLOCKED')->exists());
    }

    public function test_la_red_deja_pasar_destinos_permitidos_cuentas_reales_y_bases_reales(): void
    {
        config(['mail.default' => 'array', 'demo.mail_allowed' => ['exclie.test']]);

        $this->actingAs($this->cuenta(true));
        Mail::raw('Texto ficticio', fn ($m) => $m->to('demo@exclie.test')->subject('Permitido'));
        $this->assertSame(1, $this->enviados());

        $this->actingAs($this->cuenta(false));
        Mail::raw('Texto ficticio', fn ($m) => $m->to('alguien@otro.test')->subject('Cuenta real'));
        $this->assertSame(2, $this->enviados());

        // Con la base en datos reales la cuenta demo ni siquiera sigue dentro; la red
        // no estorba a nadie en uso real.
        Setting::set(ClinicMode::AJUSTE, true);
        $this->actingAs($this->cuenta(true));
        Mail::raw('Texto ficticio', fn ($m) => $m->to('alguien@otro.test')->subject('Base real'));
        $this->assertSame(3, $this->enviados());
    }

    // ── Cupo de IA ─────────────────────────────────────────────────────────────────

    private function conSaldo(): void
    {
        AiWallet::create(['branch_id' => null, 'balance' => 1000, 'grace_limit' => 0]);
    }

    public function test_una_cuenta_demo_tiene_cupo_de_ia_por_ip(): void
    {
        $this->conSaldo();
        config(['demo.ai_per_ip_hour' => 2]);
        $demo = $this->cuenta(true);

        // Sin audio, el controlador rechaza la petición sin llamar a la IA (`assertInvalid`): solo
        // interesa que pasó el portero.
        $this->actingAs($demo)->postJson('/ai/dictate-form', [])->assertInvalid('audio');
        $this->actingAs($demo)->postJson('/ai/dictate-form', [])->assertInvalid('audio');
        $this->actingAs($demo)->postJson('/ai/dictate-form', [])
            ->assertStatus(429)->assertJsonPath('error', fn ($e) => str_contains($e, 'demostración'));
    }

    public function test_el_cupo_diario_de_la_demo_se_comparte_entre_ips(): void
    {
        $this->conSaldo();
        config(['demo.ai_per_day' => 1]);
        $demo = $this->cuenta(true);

        $this->actingAs($demo)->withServerVariables(['REMOTE_ADDR' => '203.0.113.1'])
            ->postJson('/ai/dictate-form', [])->assertInvalid('audio');
        $this->actingAs($demo)->withServerVariables(['REMOTE_ADDR' => '203.0.113.2'])
            ->postJson('/ai/dictate-form', [])->assertStatus(429);
    }

    public function test_con_cupo_cero_la_demo_no_usa_ia_y_una_cuenta_real_no_tiene_cupo(): void
    {
        $this->conSaldo();
        config(['demo.ai_per_ip_hour' => 0]);

        $this->actingAs($this->cuenta(true))->postJson('/ai/dictate-form', [])->assertStatus(429);

        $real = $this->cuenta(false);
        for ($i = 0; $i < 3; $i++) {
            $this->actingAs($real)->postJson('/ai/dictate-form', [])->assertInvalid('audio');
        }
    }
}
