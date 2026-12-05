<?php

namespace Database\Seeders;

use App\Models\Emisor;
use Illuminate\Database\Seeder;

/**
 * Emisor de CFDI de DEMOSTRACIÓN (= organización de Facturapi). Idempotente (firstOrCreate por nombre).
 * El RFC se completa cuando se suba/lea el CSD; la llave secreta vive fuera del repositorio, en el
 * gestor de secretos de la instalación (`secret_key_ref`), NUNCA aquí. El facturapi_organization_id
 * es el de la organización creada en el panel de Facturapi.
 */
class BillingEmisorSeeder extends Seeder
{
    public function run(): void
    {
        Emisor::firstOrCreate(
            ['name' => 'Hospital de Demostración'],
            [
                // Domicilio/contacto del membrete (editable en Config. Facturación). Demo.
                'calle' => 'Av. Ficticia',
                'num_ext' => '100',
                'colonia' => 'Centro',
                'municipio' => 'Ciudad Ejemplo',
                'estado' => 'Estado Ejemplo',
                'codigo_postal' => '00000',
                'telefono' => '555 000 0000',
                'email' => 'contacto@hospital-demo.test',
                // Fiscal: se completa al subir el CSD; la llave vive fuera del repositorio.
                'secret_key_ref' => 'EXCLIE_HIS_FACTURAPI_KEY',
                'default_sat_product_key' => '85121800',   // Servicios de diagnóstico/salud
                'default_sat_unit_key' => 'E48',           // Unidad de servicio
                'default_cfdi_use' => 'G03',               // Gastos en general
                'series' => 'DEMO',
                'active' => true,
            ],
        );
    }
}
