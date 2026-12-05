<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/**
 * Cabeceras de seguridad globales del grupo `web` (SGSI).
 * Corre por fuera de los middleware de ruta: NO pisa lo que ya puso uno más específico
 * (p. ej. `PortalSecurityHeaders` fija `Referrer-Policy: no-referrer` en el portal).
 *
 * B1 (revisión de seguridad 2026-11-23):
 *  · Permissions-Policy: micrófono y cámara solo para este mismo origen (dictado por voz y foto de la
 *    identificación); geolocalización, pagos, USB y captura de pantalla apagados.
 *  · CSP con nonce: los `<script>` que pinta Vite, la de Ziggy (`@routes`) y la del impreso llevan
 *    el nonce de la petición; nada de `unsafe-inline` ni `unsafe-eval` para scripts. Estilos con
 *    `unsafe-inline` a propósito: los impresos, la verificación pública y los tooltips de echarts
 *    usan `style="…"`. Sale como `Content-Security-Policy-Report-Only` mientras no se compruebe en
 *    un navegador que no bloquea nada; `CSP_ENFORCE=true` la vuelve efectiva sin tocar código.
 */
class SecurityHeaders
{
    private const HEADERS = [
        'Strict-Transport-Security' => 'max-age=31536000; includeSubDomains',
        'X-Content-Type-Options' => 'nosniff',
        'X-Frame-Options' => 'SAMEORIGIN',
        'Referrer-Policy' => 'strict-origin-when-cross-origin',
        'Permissions-Policy' => 'camera=(self), microphone=(self), geolocation=(), payment=(), usb=(), display-capture=()',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        // Nonce de esta petición: Vite lo pone en sus etiquetas y las vistas lo leen con Vite::cspNonce().
        $nonce = Vite::useCspNonce();

        $response = $next($request);

        foreach (self::HEADERS as $name => $value) {
            // No pisar una cabecera que el controlador o un middleware de ruta fijó a propósito.
            if (! $response->headers->has($name)) {
                $response->headers->set($name, $value);
            }
        }

        // Con el servidor de desarrollo de Vite (hot) los recursos vienen de otro puerto: sin CSP.
        if (! Vite::isRunningHot()
            && ! $response->headers->has('Content-Security-Policy')
            && ! $response->headers->has('Content-Security-Policy-Report-Only')) {
            $cabecera = config('app.csp_enforce') ? 'Content-Security-Policy' : 'Content-Security-Policy-Report-Only';
            $response->headers->set($cabecera, self::politica($nonce));
        }

        // Defensa en profundidad: la imagen ya trae expose_php=Off.
        $response->headers->remove('X-Powered-By');
        header_remove('X-Powered-By');

        return $response;
    }

    /** La política, en una línea. Todo sale del mismo origen; nada de terceros. */
    public static function politica(string $nonce): string
    {
        return implode('; ', [
            "default-src 'self'",
            "script-src 'self' 'nonce-{$nonce}'",
            "style-src 'self' 'unsafe-inline'",
            "img-src 'self' data: blob:",
            "font-src 'self' data:",
            "connect-src 'self'",
            "media-src 'self' data: blob:",
            // El formulario oficial de la aseguradora se muestra con <embed> (mismo origen).
            "object-src 'self'",
            "frame-src 'self' blob:",
            "worker-src 'self' blob:",
            "frame-ancestors 'self'",
            "base-uri 'self'",
            "form-action 'self'",
        ]);
    }
}
