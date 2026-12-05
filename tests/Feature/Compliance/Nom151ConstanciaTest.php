<?php

namespace Tests\Feature\Compliance;

use App\Domain\Signing\Services\Nom151Stamper;
use App\Models\IssuedDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * NOM-151 (opcional, apagada por defecto): constancia RFC 3161 del PSC. Se usa una TSA de PRUEBA generada con openssl en
 * cada corrida (sin red): Http::fake responde como el PSC firmando la petición con esa TSA.
 */
class Nom151ConstanciaTest extends TestCase
{
    use EfirmaTestContext;
    use RefreshDatabase;

    private string $tsaDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpEfirma();
        $this->tsaDir = sys_get_temp_dir().'/his-tsa-test-'.bin2hex(random_bytes(4));
        mkdir($this->tsaDir, 0700);
        $this->run_(['openssl', 'req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-keyout', "{$this->tsaDir}/tsa.key", '-out', "{$this->tsaDir}/tsa.crt",
            '-days', '30', '-subj', '/CN=TSA de prueba', '-addext', 'extendedKeyUsage=critical,timeStamping']);
        file_put_contents("{$this->tsaDir}/serial", "01\n");
        file_put_contents("{$this->tsaDir}/tsa.cnf", "[ tsa_config ]\nserial = {$this->tsaDir}/serial\nsigner_cert = {$this->tsaDir}/tsa.crt\n"
            ."signer_key = {$this->tsaDir}/tsa.key\nsigner_digest = sha256\ndefault_policy = 1.2.3.4.1\ndigests = sha256\n"
            ."accuracy = secs:1\ness_cert_id_chain = no\ness_cert_id_alg = sha256\n");
    }

    protected function tearDown(): void
    {
        foreach (["{$this->tsaDir}/demo", $this->tsaDir] as $dir) {
            array_map('unlink', glob("{$dir}/*") ?: []);
            @rmdir($dir);
        }
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function run_(array $cmd): string
    {
        $p = new Process($cmd);
        $p->mustRun();

        return $p->getOutput();
    }

    private function configurePsc(bool $withCa = true): void
    {
        config(['signing.nom151' => [
            'driver' => 'rfc3161', 'provider' => 'PSC de prueba', 'tsa_url' => 'https://psc.test/tsa',
            'auth_header' => 'Authorization: Bearer prueba', 'ca_file' => $withCa ? "{$this->tsaDir}/tsa.crt" : null, 'timeout' => 5,
        ]]);
    }

    private function enablePsc(bool $withCa = true): void
    {
        $this->configurePsc($withCa);
        Http::fake(['psc.test/*' => function (Request $request) {
            file_put_contents("{$this->tsaDir}/req.tsq", $request->body());
            $this->run_(['openssl', 'ts', '-reply', '-queryfile', "{$this->tsaDir}/req.tsq", '-config', "{$this->tsaDir}/tsa.cnf",
                '-section', 'tsa_config', '-out', "{$this->tsaDir}/resp.tsr"]);

            return Http::response(file_get_contents("{$this->tsaDir}/resp.tsr"), 200, ['Content-Type' => 'application/timestamp-reply']);
        }]);
    }

    private function issue(): IssuedDocument
    {
        $cookie = $this->unlock();
        $this->signing($cookie)->postJson(route('signed-documents.sign', ['receta', $this->prescription([$this->rx('Paracetamol')])->id]))->assertOk();

        return IssuedDocument::sole();
    }

    public function test_apagado_por_defecto_no_llama_al_psc_y_no_cambia_la_verificacion(): void
    {
        $this->assertSame('none', config('signing.nom151.driver'));
        Http::fake();
        $doc = $this->issue()->fresh();

        $this->assertNull($doc->nom151_status);
        Http::assertNothingSent();
        $this->get('/v/'.$doc->verification_token)->assertOk()->assertDontSee('NOM-151');
        $this->get('/v/'.$doc->verification_token.'/constancia-nom151.tsr')->assertNotFound();
        $this->artisan('signing:nom151-stamp')->expectsOutputToContain('sin PSC configurado')->assertSuccessful();
    }

    public function test_con_psc_se_obtiene_la_constancia_y_se_muestra_en_la_verificacion(): void
    {
        $this->enablePsc();
        $doc = $this->issue()->fresh();

        $this->assertSame(Nom151Stamper::STAMPED, $doc->nom151_status);
        $this->assertSame('PSC de prueba', $doc->nom151_provider);
        $this->assertTrue(app(Nom151Stamper::class)->verify($doc));
        Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'Bearer prueba')
            && $r->hasHeader('Content-Type', 'application/timestamp-query'));

        $this->get('/v/'.$doc->verification_token)->assertOk()->assertSee('Constancia de conservación NOM-151: PSC de prueba');
        $this->get('/v/'.$doc->verification_token.'/constancia-nom151.tsr')->assertOk()->assertHeader('Content-Type', 'application/timestamp-reply');

        // Una constancia de OTRO mensaje de datos no ampara a este documento.
        $other = clone $doc;
        $other->signature = 'otro-sello';
        $this->configurePsc(withCa: false);
        $this->assertFalse(app(Nom151Stamper::class)->verify($other));
    }

    /**
     * Revisión de seguridad 2026-11-25 (firma H9): con `rfc3161` sin la CA del PSC no se comprobaba
     * la firma del PSC ni al sellar ni al mostrar (bastaba que la huella coincidiera), y una URL
     * http encendía el sellado igual.
     */
    public function test_sin_la_ca_del_psc_no_se_enciende_ni_se_da_por_verificada(): void
    {
        $this->enablePsc();
        $doc = $this->issue()->fresh();
        $this->assertTrue(app(Nom151Stamper::class)->verify($doc));

        $this->configurePsc(withCa: false);
        $this->assertFalse(app(Nom151Stamper::class)->enabled());
        $this->assertFalse(app(Nom151Stamper::class)->verify($doc), 'la huella sola no prueba quién selló');

        $this->configurePsc();
        config(['signing.nom151.tsa_url' => 'http://psc.test/tsa']);
        $this->assertFalse(app(Nom151Stamper::class)->enabled(), 'sin https no se enciende');
    }

    public function test_modo_demostracion_se_rotula_como_tal(): void
    {
        config(['signing.nom151.driver' => 'demo', 'signing.nom151.demo_dir' => "{$this->tsaDir}/demo"]);
        Http::fake();
        $this->artisan('signing:nom151-demo-tsa')->assertSuccessful();
        $doc = $this->issue()->fresh();

        Http::assertNothingSent();
        $this->assertSame(Nom151Stamper::DEMO_PROVIDER, $doc->nom151_provider);
        $this->get('/v/'.$doc->verification_token)->assertOk()->assertSee('demostración')
            ->assertSee('No es una constancia NOM-151')->assertDontSee('Constancia de conservación NOM-151');
    }

    public function test_psc_caido_no_frena_la_firma_y_el_comando_reintenta_el_rezago(): void
    {
        $this->configurePsc();
        Http::fake(['psc.test/*' => Http::response('no disponible', 503)]);
        $doc = $this->issue()->fresh();
        $this->assertSame(Nom151Stamper::FAILED, $doc->nom151_status, 'la firma se emite aunque el PSC falle');

        $this->swap(\Illuminate\Http\Client\Factory::class, new \Illuminate\Http\Client\Factory);
        Http::clearResolvedInstances();
        $this->enablePsc();
        $this->artisan('signing:nom151-stamp')->expectsOutputToContain('1 documentos procesados')->assertSuccessful();
        $this->assertSame(Nom151Stamper::STAMPED, $doc->fresh()->nom151_status);
    }
}
