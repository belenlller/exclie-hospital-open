<?php

namespace Database\Seeders;

use App\Models\Setting;
use Illuminate\Database\Seeder;

/**
 * IDENTIDAD DE LA INSTALACIÓN, sembrada como DATO (white label).
 *
 *  · COMERCIAL (`Setting::company_*`): la que va en los membretes de todos los impresos
 *    (la lee `App\Support\ClinicIdentity`, con el Emisor fiscal de respaldo por campo).
 *  · FISCAL (`Emisor` madre): aquí NO se toca. RFC, razón social y licencia sanitaria se
 *    capturan en Config. Facturación con la Constancia de Situación Fiscal de cada
 *    instalación. No se inventan.
 *
 * Pueden ser el MISMO contribuyente con DOS domicilios y DOS nombres distintos, y por eso
 * viven en dos lugares: la marca comercial no es la razón social, y el domicilio donde se
 * atiende no tiene por qué ser el domicilio fiscal declarado ante el SAT.
 *
 * DATOS DE DEMOSTRACIÓN. Todo lo de abajo es ficticio y se nota a propósito: «Hospital de
 * Demostración», calles y colonias de ejemplo y teléfono 555 000 0000. Cada instalación
 * captura los suyos en Configuración → Datos de la empresa; este seeder nunca los pisa.
 *
 * 🔴 POR QUÉ ES UN SEEDER Y NO CÓDIGO. La marca de cada instalación entra por datos y sale
 * por datos: ningún impreso lleva un nombre escrito en el código.
 *
 * IDEMPOTENTE POR LÍNEA. Cada ajuste se escribe SOLO si está vacío o si todavía trae un valor
 * de relleno. Re-ejecutarlo nunca pisa lo que el hospital haya corregido a mano en Configuración.
 *
 * ⚠️ EL CSD NO SE INVENTA. `.cer`/`.key` y su contraseña no están aquí ni en ningún commit:
 * se suben en Config. Facturación cuando el contador los entregue.
 */
class ClinicIdentitySeeder extends Seeder
{
    /** Nombre comercial de demostración (también lo usa la migración que siembra el emisor). */
    public const NOMBRE_DEMO = 'Hospital de Demostración';

    /** Valores de relleno de versiones anteriores que este seeder PUEDE reemplazar. */
    private const PLACEHOLDERS = [
        'Av. Ejemplo 123', 'Ciudad Demo', '000 000 0000',
    ];

    /** Domicilio en texto libre que sembraban ProductionBaseSeeder / DatabaseSeeder. */
    private const LEGACY_ADDRESS = 'Plaza Ejemplo, Av. Ficticia #100, local 1, Col. Centro, C.P. 00000, Ciudad Ejemplo, Estado Ejemplo';

    public function run(): void
    {
        $this->setIfBlank('company_name', self::NOMBRE_DEMO);
        $this->setIfBlank('company_street', 'Av. Ficticia No. 100');
        $this->setIfBlank('company_colonia', 'Centro');
        $this->setIfBlank('company_zip', '00000');
        $this->setIfBlank('company_city', 'Ciudad Ejemplo');
        $this->setIfBlank('company_state', 'Estado Ejemplo');
        $this->setIfBlank('company_phone', '555 000 0000');

        // El texto libre viejo queda obsoleto en cuanto hay domicilio estructurado: si trae lo
        // que sembró el chasis, se limpia para que no compita con el estructurado.
        $legacy = trim((string) Setting::get('company_address', ''));
        if ($legacy === self::LEGACY_ADDRESS || in_array($legacy, self::PLACEHOLDERS, true)) {
            Setting::set('company_address', '');
        }
    }

    /** Escribe el ajuste solo si hoy está vacío o trae un valor de relleno. */
    private function setIfBlank(string $key, string $value): void
    {
        $current = trim((string) Setting::get($key, ''));
        if ($current === '' || in_array($current, self::PLACEHOLDERS, true)) {
            Setting::set($key, $value);
        }
    }
}
