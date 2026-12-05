<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * F2 · IVA POR CONCEPTO y MODO DE COBRO por servicio. Solo aditiva.
 *
 *  · `materials.iva_rate` / `study_types.iva_rate`: EXCEPCIÓN por producto/servicio. NULL =
 *    manda la configuración (`App\Support\Iva`), que es lo normal.
 *  · `study_types.billing_mode`: `paquete` (precio de lista, como siempre) o `desglosada`
 *    (cuenta de insumos + medicamentos + cargos hospitalarios; el servicio va en $0).
 *  · `study_types.billing_mode_manual`: lo cambió una PERSONA. El seeder que enciende
 *    `desglosada` en los servicios con plantilla de cargos no toca los que tienen esta marca.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('materials', function (Blueprint $table) {
            if (! Schema::hasColumn('materials', 'iva_rate')) {
                $table->decimal('iva_rate', 5, 4)->nullable();
            }
        });

        Schema::table('study_types', function (Blueprint $table) {
            if (! Schema::hasColumn('study_types', 'iva_rate')) {
                $table->decimal('iva_rate', 5, 4)->nullable();
            }
            if (! Schema::hasColumn('study_types', 'billing_mode')) {
                $table->string('billing_mode', 12)->default('paquete');
            }
            if (! Schema::hasColumn('study_types', 'billing_mode_manual')) {
                $table->boolean('billing_mode_manual')->default(false);
            }
        });
    }

    public function down(): void
    {
        Schema::table('study_types', function (Blueprint $table) {
            $table->dropColumn(['iva_rate', 'billing_mode', 'billing_mode_manual']);
        });
        Schema::table('materials', function (Blueprint $table) {
            $table->dropColumn('iva_rate');
        });
    }
};
