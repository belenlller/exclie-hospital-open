<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Decisión del responsable del producto 2026-08-13 (tab "Indicaciones"): la hoja se usa DURANTE el internamiento,
 * no solo al alta, y los médicos indican también las soluciones parenterales (sueros).
 *
 * - `solutions`: renglones de soluciones IV [{solution, volume, rate, duration, additives,
 *   instructions}], paralelos a los `items` de medicamentos.
 * - `is_discharge`: la Hoja de Indicaciones al Alta deja de ser implícita — solo aplica cuando
 *   el médico presiona el botón "Alta" (y el impreso solo la incluye entonces).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('prescriptions', function (Blueprint $table) {
            $table->json('solutions')->nullable()->after('items');
            $table->boolean('is_discharge')->default(false)->after('discharge_instructions');
        });
    }

    public function down(): void
    {
        Schema::table('prescriptions', function (Blueprint $table) {
            $table->dropColumn(['solutions', 'is_discharge']);
        });
    }
};
