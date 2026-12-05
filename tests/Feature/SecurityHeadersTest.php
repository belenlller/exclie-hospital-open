<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Cabeceras de seguridad globales. Blinda el middleware `SecurityHeaders`
 * y que no pise las cabeceras más estrictas del portal de la paciente (`portal.secure`).
 */
class SecurityHeadersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_login_sirve_las_cabeceras_de_seguridad(): void
    {
        $response = $this->get('https://localhost/login');

        $response->assertOk();
        $this->assertStringStartsWith('max-age=31536000', (string) $response->headers->get('Strict-Transport-Security'));
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->assertHeaderMissing('X-Powered-By');
    }

    /**
     * En este despliegue HSTS sale también por http (decisión M-011, ver SecurityHeaders): el
     * navegador la ignora ahí y en Cloud Run todo llega por https. Lo que sí se exige es el resto.
     */
    public function test_por_http_tambien_salen_las_cabeceras(): void
    {
        $this->get('http://localhost/login')
            ->assertOk()
            ->assertHeader('Strict-Transport-Security')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_portal_conserva_su_referrer_policy(): void
    {
        $this->get('https://localhost/resultados')
            ->assertOk()
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN');
    }
}
