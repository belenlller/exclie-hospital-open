<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Licencia sanitaria COFEPRIS en el pie de la hoja membretada.
 *
 * Los formatos impresos de un establecimiento de salud llevan en el pie de TODAS las hojas
 * «COFEPRIS Licencia Sanitaria No. …» junto al domicilio. Se guarda como DATO del emisor
 * (white label), nunca pre-impreso en código; cada instalación lo captura en Config.
 * Facturación o en Configuración → Datos de la empresa.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('emisores', 'licencia_sanitaria')) {
            Schema::table('emisores', function (Blueprint $table) {
                $table->string('licencia_sanitaria')->nullable()->after('telefono');
            });
        }

        // `telefono` era varchar(30) y un establecimiento puede tener DOS números: dos teléfonos
        // con lada y separador miden más de 30 y MySQL rechazaba el update. SQLite no valida
        // longitudes, así que en local no se veía. Se amplía a 60, igual que la validación.
        if (DB::connection()->getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE `emisores` MODIFY `telefono` VARCHAR(60) NULL');
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('emisores', 'licencia_sanitaria')) {
            Schema::table('emisores', function (Blueprint $table) {
                $table->dropColumn('licencia_sanitaria');
            });
        }
    }
};
