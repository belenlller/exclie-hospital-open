<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * toda respuesta lleva HSTS, nosniff, anti-framing y Referrer-Policy,
 * tanto en la pantalla pública de login como en una ruta autenticada y en un 404.
 */
class SecurityHeadersTest extends TestCase
{
    use RefreshDatabase;

    private function assertSecurityHeaders($response): void
    {
        $hsts = $response->headers->get('Strict-Transport-Security');
        $this->assertNotNull($hsts, 'Falta Strict-Transport-Security');
        preg_match('/max-age=(\d+)/', $hsts, $m);
        $this->assertGreaterThanOrEqual(31536000, (int) ($m[1] ?? 0));

        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
    }

    public function test_login_publico_lleva_cabeceras_de_seguridad(): void
    {
        $response = $this->get('/login');

        $response->assertOk();
        $this->assertSecurityHeaders($response);
    }

    public function test_ruta_autenticada_lleva_cabeceras_de_seguridad(): void
    {
        $user = User::forceCreate([
            'name' => 'Test Admin',
            'email' => 'm011@test.local',
            'password' => bcrypt('secret'),
            'role' => UserRole::ADMIN,
            'active' => true,
        ]);

        $response = $this->actingAs($user)->get('/dashboard');

        $this->assertLessThan(500, $response->status());
        $this->assertSecurityHeaders($response);
    }

    public function test_pagina_de_error_lleva_cabeceras_de_seguridad(): void
    {
        $response = $this->get('/ruta-que-no-existe-m011');

        $response->assertNotFound();
        $this->assertSecurityHeaders($response);
    }
}
