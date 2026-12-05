<?php

namespace Tests\Feature\Security;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * B1 (revisión de seguridad 2026-11-23): PERMISSIONS-POLICY Y CSP CON NONCE.
 *
 * No había ni una ni otra. Aquí se prueba: Permissions-Policy deja micrófono y cámara solo al
 * propio origen (dictado y foto de identificación); la CSP sale en modo reporte por omisión y
 * efectiva con `app.csp_enforce`; los scripts no admiten `unsafe-inline` ni `unsafe-eval`; cada
 * respuesta lleva un nonce nuevo; y en el HTML real (con el build de Vite) todo `<script>`
 * ejecutable lleva ese nonce. Lo que NO se prueba aquí es el navegador: por eso la CSP queda en
 * modo reporte hasta revisarla en uno.
 */
class ContentSecurityPolicyTest extends TestCase
{
    use RefreshDatabase;

    private function nonceDe(string $politica): string
    {
        $this->assertMatchesRegularExpression("/script-src 'self' 'nonce-([A-Za-z0-9+\\/=]+)'/", $politica);
        preg_match("/'nonce-([A-Za-z0-9+\\/=]+)'/", $politica, $m);

        return $m[1];
    }

    public function test_permissions_policy_deja_microfono_y_camara_solo_al_propio_origen(): void
    {
        $politica = $this->get('/login')->assertOk()->headers->get('Permissions-Policy');

        $this->assertStringContainsString('microphone=(self)', $politica);
        $this->assertStringContainsString('camera=(self)', $politica);
        $this->assertStringContainsString('geolocation=()', $politica);
        $this->assertStringContainsString('payment=()', $politica);
    }

    public function test_por_omision_la_csp_sale_en_modo_reporte_y_sin_inline_para_scripts(): void
    {
        config(['app.csp_enforce' => false]);
        $res = $this->get('/login')->assertOk();

        $this->assertFalse($res->headers->has('Content-Security-Policy'));
        $politica = (string) $res->headers->get('Content-Security-Policy-Report-Only');
        $this->nonceDe($politica);
        preg_match('/script-src [^;]+/', $politica, $script);
        $this->assertStringNotContainsString('unsafe-inline', $script[0]);
        $this->assertStringNotContainsString('unsafe-eval', $script[0]);
        $this->assertStringContainsString("object-src 'self'", $politica);
        $this->assertStringContainsString("frame-ancestors 'self'", $politica);
    }

    public function test_con_la_bandera_la_csp_es_efectiva(): void
    {
        config(['app.csp_enforce' => true]);
        $res = $this->get('/login')->assertOk();

        $this->assertTrue($res->headers->has('Content-Security-Policy'));
        $this->assertFalse($res->headers->has('Content-Security-Policy-Report-Only'));
    }

    public function test_cada_respuesta_lleva_un_nonce_nuevo(): void
    {
        $uno = $this->nonceDe((string) $this->get('/login')->headers->get('Content-Security-Policy-Report-Only'));
        $dos = $this->nonceDe((string) $this->get('/login')->headers->get('Content-Security-Policy-Report-Only'));

        $this->assertNotSame($uno, $dos);
    }

    public function test_en_el_html_real_cada_script_ejecutable_lleva_el_nonce_de_la_cabecera(): void
    {
        if (! is_file(public_path('build/manifest.json'))) {
            $this->markTestSkipped('Sin build de Vite (npm run build) no hay HTML real que revisar.');
        }
        $this->withVite();

        $res = $this->get('/login')->assertOk();
        $nonce = $this->nonceDe((string) $res->headers->get('Content-Security-Policy-Report-Only'));
        preg_match_all('/<script\b[^>]*>/i', $res->getContent(), $tags);

        $ejecutables = array_filter($tags[0], fn ($t) => ! str_contains($t, 'application/json'));
        $this->assertNotEmpty($ejecutables, 'El login debería traer al menos el script de Vite y el de Ziggy');
        foreach ($ejecutables as $tag) {
            $this->assertStringContainsString('nonce="'.$nonce.'"', $tag, "Script sin el nonce de la petición: {$tag}");
        }
        // Las hojas y precargas de Vite también lo llevan.
        preg_match_all('/<link\b[^>]*(modulepreload|stylesheet)[^>]*>/i', $res->getContent(), $links);
        foreach ($links[0] as $link) {
            $this->assertStringContainsString('nonce="'.$nonce.'"', $link);
        }
    }

    public function test_ninguna_vista_trae_scripts_o_manejadores_en_linea_sin_nonce(): void
    {
        $sinNonce = [];
        foreach (Finder::create()->files()->in(resource_path('views'))->name('*.blade.php') as $vista) {
            $codigo = $vista->getContents();
            if (preg_match('/\son(click|load|change|submit|input|error)\s*=/i', $codigo)) {
                $sinNonce[] = $vista->getRelativePathname().' (manejador en línea)';
            }
            preg_match_all('/<script\b[^>]*>/i', $codigo, $tags);
            foreach ($tags[0] as $tag) {
                if (! str_contains($tag, 'nonce=') && ! str_contains($tag, 'application/json') && ! str_contains($tag, ' src=')) {
                    $sinNonce[] = $vista->getRelativePathname().' '.$tag;
                }
            }
        }

        $this->assertSame([], $sinNonce);
    }
}
