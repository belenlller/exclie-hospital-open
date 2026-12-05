<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Red de seguridad: la instalación nunca se queda sin EMPRESA MADRE.
 *
 * Sin emisor raíz truena `InvoiceService::defaultEmisor()` y con él toda la facturación. Si al
 * llegar aquí no hay ninguna raíz, se siembra la empresa madre de DEMOSTRACIÓN con los mismos
 * datos ficticios de `2026_07_01_000000_seed_demo_emisor` (RFC y régimen fiscal quedan NULL:
 * los confirma el CSD en /emisores).
 *
 * IDEMPOTENTE: correrla dos veces no hace nada la segunda vez. No borra ni modifica emisores
 * existentes.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('emisores')) {
            return;
        }

        $hasParent = Schema::hasColumn('emisores', 'parent_id');

        $hayMadre = $hasParent
            ? DB::table('emisores')->whereNull('parent_id')->exists()
            : DB::table('emisores')->exists();

        if ($hayMadre) {
            return;
        }

        DB::table('emisores')->insert(array_merge($hasParent ? ['parent_id' => null] : [], [
            'name' => 'Hospital de Demostración',
            'razon_social' => 'HOSPITAL DE DEMOSTRACION',
            'rfc' => null,
            'calle' => 'Av. Ficticia',
            'num_ext' => '100',
            'colonia' => 'Centro',
            'municipio' => 'Ciudad Ejemplo',
            'estado' => 'Estado Ejemplo',
            'codigo_postal' => '00000',
            'pais' => 'MEX',
            'email' => 'contacto@hospital-demo.test',
            'default_sat_product_key' => '85121800',
            'default_sat_unit_key' => 'E48',
            'default_cfdi_use' => 'G03',
            'series' => 'DEMO',
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]));
    }

    /** Sin vuelta atrás: la empresa madre puede tener facturas emitidas. */
    public function down(): void
    {
        // no-op
    }
};
