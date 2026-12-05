<?php

namespace Tests\Feature\Compliance;

use App\Domain\Signing\Services\CanonicalJson;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\IssuedDocument;
use App\Models\SigningCertificate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * M5 (revisión de seguridad 2026-11-23): LA VERIFICACIÓN PÚBLICA SIGUE COMPROBANDO EL SELLO, PERO
 * YA NO PUBLICA LA CADENA ORIGINAL.
 *
 * `/v/{token}/sello.txt` entregaba la cadena original completa (nombre del paciente, contexto y
 * contenido clínico) a cualquiera con el enlace del QR, mientras la página de verificación solo
 * enseña iniciales. Se prueba que:
 *  · el archivo público ya no trae datos personales ni la cadena;
 *  · con lo que SÍ es público (huella, sello y certificado) se comprueba criptográficamente que la
 *    e.firma firmó esa huella, sin consultar al sistema (NOM-151/NOM-004: el papel sigue siendo
 *    verificable);
 *  · la cadena completa la obtiene el personal con permiso sobre el expediente, con bitácora.
 */
class PublicSealWithoutPersonalDataTest extends TestCase
{
    use EfirmaTestContext;
    use RefreshDatabase;

    private IssuedDocument $doc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpEfirma();

        $cookie = $this->unlock();
        $rx = $this->prescription([$this->rx('Paracetamol')]);
        $this->signing($cookie)->postJson(route('signed-documents.sign', ['receta', $rx->id]))->assertOk();
        $this->doc = IssuedDocument::sole();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function selloPublico(): string
    {
        return $this->get('/v/'.$this->doc->verification_token.'/sello.txt')
            ->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow')->getContent();
    }

    public function test_el_sello_publico_no_trae_la_cadena_ni_datos_del_paciente(): void
    {
        $texto = $this->selloPublico();

        $this->assertStringNotContainsString(CanonicalJson::PREFIX, $texto);
        $this->assertStringNotContainsString($this->doc->canonical_string, $texto);
        foreach (['Ana', 'Pérez', 'Ruiz', '1977-02-26', 'Paracetamol'] as $dato) {
            $this->assertStringNotContainsString($dato, $texto, "El sello público volvió a llevar «{$dato}»");
        }
        $this->assertStringContainsString($this->doc->content_sha256, $texto);
        $this->assertStringContainsString($this->doc->signature, $texto);
    }

    public function test_con_lo_publico_se_comprueba_el_sello_sin_la_cadena(): void
    {
        $texto = $this->selloPublico();
        preg_match('/^sha256_cadena_original: ([0-9a-f]{64})$/m', $texto, $huella);
        preg_match("/^sello:\n([A-Za-z0-9+\\/=]+)$/m", $texto, $sello);
        $this->assertNotEmpty($huella, 'Falta la huella en el sello público');
        $this->assertNotEmpty($sello, 'Falta el sello en el sello público');

        // El certificado también es público.
        $der = $this->get('/v/'.$this->doc->verification_token.'/certificado.cer')->assertOk()->getContent();
        $pem = "-----BEGIN CERTIFICATE-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END CERTIFICATE-----\n";
        $llave = openssl_pkey_get_public($pem);
        $this->assertNotFalse($llave);

        // RSA PKCS#1 v1.5: al abrir el sello con la llave pública queda el DigestInfo, que termina
        // en la huella SHA-256. Es lo mismo que hace `openssl pkeyutl -verify -pkeyopt digest:sha256`.
        $this->assertTrue(openssl_public_decrypt(base64_decode($sello[1]), $digestInfo, $llave));
        $this->assertSame(hex2bin($huella[1]), substr($digestInfo, -32));

        // Y esa huella es la de la cadena que guarda el sistema (quien tenga el documento la recalcula).
        $this->assertSame($huella[1], hash('sha256', $this->doc->canonical_string));
        $this->assertSame($this->doc->certificate_serial, SigningCertificate::sole()->serial_number);
    }

    public function test_la_pagina_publica_sigue_diciendo_autentico_y_ofrece_sello_y_huella(): void
    {
        $this->get('/v/'.$this->doc->verification_token)->assertOk()
            ->assertSee('Documento auténtico y vigente')->assertSee('Descargar sello y huella')
            ->assertDontSee('Ana Pérez');
    }

    public function test_la_cadena_completa_es_para_el_personal_con_permiso_y_queda_en_bitacora(): void
    {
        $this->actingAs($this->doctor)->get(route('signed-documents.canonical', $this->doc))
            ->assertOk()->assertSee($this->doc->canonical_string, false)->assertSee('Ana', false);
        $this->assertTrue(AuditLog::where('action', 'SIGNED_DOCUMENT_CANONICAL_VIEW')
            ->where('model_id', $this->doc->id)->where('user_id', $this->doctor->id)->exists());
    }

    public function test_sin_sesion_o_sin_permiso_sobre_el_expediente_no_hay_cadena(): void
    {
        // El setUp firmó con sesión del médico: se olvida para pedir como invitado.
        $this->app['auth']->forgetGuards();
        $this->get(route('signed-documents.canonical', $this->doc))->assertRedirect();

        $otraUnidad = DB::table('branches')->insertGetId(['name' => 'Otra unidad', 'created_at' => now(), 'updated_at' => now()]);
        $ajeno = $this->user(UserRole::RECEPCION, $otraUnidad);
        $this->actingAs($ajeno)->get(route('signed-documents.canonical', $this->doc))->assertNotFound();
    }
}
