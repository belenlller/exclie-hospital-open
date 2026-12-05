<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Emisor de DEMOSTRACIÓN (membrete + CFDI) para que una instalación nueva tenga empresa madre.
 *
 * Datos ficticios y evidentes: cada instalación los sustituye en Config. Facturación (RFC, CSD,
 * domicilio fiscal) y en Configuración → Datos de la empresa (membrete). `ClinicIdentitySeeder`
 * completa lo que falte sin pisar lo capturado.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('emisores')->exists()) {
            return;
        }

        DB::table('emisores')->insert([
            'name' => 'Hospital de Demostración',
            'razon_social' => 'HOSPITAL DE DEMOSTRACION',
            'calle' => 'Av. Ficticia',
            'num_ext' => '100',
            'colonia' => 'Centro',
            'municipio' => 'Ciudad Ejemplo',
            'estado' => 'Estado Ejemplo',
            'codigo_postal' => '00000',
            'pais' => 'MEX',
            'telefono' => '555 000 0000',
            'email' => 'contacto@hospital-demo.test',
            'series' => 'DEMO',
            'active' => true,
            'default_sat_product_key' => '85121800',
            'default_sat_unit_key' => 'E48',
            'default_cfdi_use' => 'G03',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        // No se borra: puede tener facturas emitidas.
    }
};
