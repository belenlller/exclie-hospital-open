<?php

namespace Tests\Feature\Security;

use App\Domain\Signing\Services\SigningDemo;
use App\Support\DemoQuickAccess;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * Manuales del sistema (revisión de seguridad 2026-11-23): SIN CREDENCIALES Y SIN DECIR QUE VIVE EN
 * GOOGLE.
 *
 * Los `manual.json` del 20-oct imprimían la contraseña del certificado de demostración de la
 * e.firma y los correos de las cuentas de prueba, y explicaban que «el sistema vive en los
 * servidores de Google» y que el primer acceso «tarda hasta un minuto en encender». Desde
 * noviembre corre en un servidor propio que no se apaga. El manual lo lee cualquier usuario con
 * sesión y se descarga en PDF: no debe llevar llaves de nada.
 */
class ManualsWithoutCredentialsTest extends TestCase
{
    public function test_ningun_manual_lleva_credenciales_ni_afirmaciones_de_google(): void
    {
        $prohibido = array_merge(
            [SigningDemo::PASSWORD, 'servidores de Google', 'servidor de Google', 'primer arranque', 'en encender'],
            array_keys(DemoQuickAccess::CUENTAS),
        );

        $hallazgos = [];
        foreach (Finder::create()->files()->in(resource_path('manuales'))->name('manual.json') as $archivo) {
            $texto = $archivo->getContents();
            foreach ($prohibido as $cadena) {
                if (mb_stripos($texto, $cadena) !== false) {
                    $hallazgos[] = $archivo->getRelativePathname().': «'.$cadena.'»';
                }
            }
            // Ningún correo electrónico escrito en un manual.
            if (preg_match('/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/', $texto, $m)) {
                $hallazgos[] = $archivo->getRelativePathname().': correo «'.$m[0].'»';
            }
        }

        $this->assertSame([], $hallazgos);
    }
}
