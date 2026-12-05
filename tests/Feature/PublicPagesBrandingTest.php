<?php

namespace Tests\Feature;

use App\Models\Emisor;
use App\Models\PrintedDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Lo que ve un EXTERNO al escanear un QR (/impreso/{code}, /v/{token}) lleva la identidad del establecimiento —
 * banda institucional con su logo, nombre y domicilio desde datos (ClinicIdentity) — y respeta el interruptor
 * de marca: en el despliegue sin marca no aparece ni el logo ni el nombre del cliente.
 */
class PublicPagesBrandingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Setting memoiza la tabla por PROCESO: con RefreshDatabase la BD se revierte pero el cache no.
        (new \ReflectionProperty(\App\Models\Setting::class, 'cache'))->setValue(null, null);
    }

    private function emisor(): void
    {
        Emisor::query()->delete();
        Emisor::forceCreate(['name' => 'Hospital Demo del Norte', 'calle' => 'Av. Prueba', 'num_ext' => '100',
            'municipio' => 'Chihuahua', 'estado' => 'Chihuahua', 'codigo_postal' => '31000', 'active' => true]);
    }

    public function test_la_verificacion_de_impresos_lleva_la_identidad_del_establecimiento(): void
    {
        $this->emisor();
        $doc = PrintedDocument::forceCreate(['code' => 'ABCDEFGHJKMN', 'document_type' => 'Nota de egreso', 'path' => '/x',
            'content_hash' => hash('sha256', 'x'), 'issued_at' => now()]);

        $res = $this->get(route('prints.verify', $doc->code))->assertOk();
        // El nombre y el domicilio salen de ClinicIdentity (Configuración, con el emisor de respaldo campo a campo).
        $org = \App\Support\ClinicIdentity::current();
        $res->assertSee('class="pub-band"', false)->assertSee($org->name)->assertSee($org->addressLines[0] ?? '')
            ->assertSee('Documento emitido por el sistema');
        if ($logo = \App\Support\Brand::url('logo_dark')) {
            $res->assertSee($logo, false);
        }

        $this->get(route('prints.verify', 'ZZZZZZZZZZZZ'))->assertNotFound()->assertSee('Folio no encontrado')->assertSee('class="pub-band"', false);
    }

    public function test_sin_marca_m009_la_pagina_publica_no_trae_logo_ni_nombre_del_cliente(): void
    {
        config(['app.demo_hide_branding' => true]);
        $this->emisor();
        $doc = PrintedDocument::forceCreate(['code' => 'ABCDEFGHJKMN', 'document_type' => 'Nota', 'path' => '/x',
            'content_hash' => hash('sha256', 'x'), 'issued_at' => now()]);

        $html = $this->get(route('prints.verify', $doc->code))->assertOk()->getContent();
        $this->assertSame([], \Tests\Support\ClientTraces::find($html));
        $this->assertStringNotContainsString('Hospital Demo del Norte', $html);
        $this->assertStringContainsString(e(config('brand.product')), $html);
    }
}
