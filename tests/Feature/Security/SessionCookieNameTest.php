<?php

namespace Tests\Feature\Security;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Revisión de seguridad 2026-11-23: LA COOKIE DE SESIÓN NO LLEVA LA MARCA.
 *
 * Se llamaba como `APP_NAME` en minúsculas con guiones, y en esta instalación APP_NAME es el nombre
 * del hospital: cada respuesta lo anunciaba. Marca blanca: nombre neutro, el mismo en cualquier
 * hospital.
 */
class SessionCookieNameTest extends TestCase
{
    use RefreshDatabase;

    /** Evalúa config/session.php con APP_NAME de hospital y sin SESSION_COOKIE en el entorno. */
    private function nombreConAppName(string $appName): string
    {
        $guardado = [];
        foreach (['APP_NAME' => $appName, 'SESSION_COOKIE' => null] as $k => $v) {
            $guardado[$k] = [getenv($k), $_ENV[$k] ?? null, $_SERVER[$k] ?? null];
            if ($v === null) {
                putenv($k);
                unset($_ENV[$k], $_SERVER[$k]);
            } else {
                putenv("{$k}={$v}");
                $_ENV[$k] = $_SERVER[$k] = $v;
            }
        }
        try {
            return (require config_path('session.php'))['cookie'];
        } finally {
            foreach ($guardado as $k => [$env, $e, $s]) {
                $env === false ? putenv($k) : putenv("{$k}={$env}");
                if ($e === null) {
                    unset($_ENV[$k]);
                } else {
                    $_ENV[$k] = $e;
                }
                if ($s === null) {
                    unset($_SERVER[$k]);
                } else {
                    $_SERVER[$k] = $s;
                }
            }
        }
    }

    public function test_el_nombre_no_se_deriva_del_nombre_del_hospital(): void
    {
        $nombre = $this->nombreConAppName('Hospital Ficticio del Norte');

        $this->assertSame('his_session', $nombre);
        $this->assertSame($nombre, $this->nombreConAppName('Otra Clínica'), 'Debe ser el mismo en cualquier instalación');
    }

    public function test_la_respuesta_pone_la_cookie_con_el_nombre_neutro(): void
    {
        config(['session.cookie' => $this->nombreConAppName('Hospital Ficticio del Norte')]);

        $this->get('/login')->assertOk()->assertCookie('his_session');
    }
}
