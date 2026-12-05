<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Clasificación "Paciente: Particular / Convenio / Aseguradora" de la Hoja Médica Quirúrgica A.
 * Vive en el catálogo de Convenios y Dependencias (payers), no repetida por nota — una sola fuente
 * de verdad por convenio. Ver BETA-TEST-SONNET5.md.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payers', function (Blueprint $table) {
            $table->string('category')->default('convenio')->after('name');
        });

        // "Público en General" es pago de bolsillo del paciente, no un convenio ni aseguradora.
        DB::table('payers')->where('name', 'Público en General')->update(['category' => 'particular']);
    }

    public function down(): void
    {
        Schema::table('payers', function (Blueprint $table) {
            $table->dropColumn('category');
        });
    }
};
