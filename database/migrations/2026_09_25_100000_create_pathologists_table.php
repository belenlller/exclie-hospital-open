<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Catálogo de MÉDICOS PATÓLOGOS (directorio de la clínica, 25-sep-2026).
 *
 * Antes el patólogo era texto libre en Histopatología: cada quien lo escribía distinto y no
 * había dónde consultar su teléfono. El campo `pathology_studies.pathologist_name` SE QUEDA
 * (es lo que se imprime y lo que ya está capturado); la pantalla ahora lo sugiere desde este
 * catálogo. Sin FK nueva a propósito: el estudio histopatológico es documento clínico y lo
 * impreso no debe cambiar si mañana se depura el catálogo.
 *
 * Aditiva y reejecutable.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pathologists')) {
            return;
        }

        Schema::create('pathologists', function (Blueprint $table) {
            $table->id();
            $table->string('name', 160);
            $table->string('phone', 40)->nullable();
            $table->string('notes', 500)->nullable();
            $table->boolean('active')->default(true);
            $table->timestamp('retired_at')->nullable();
            $table->timestamps();
            $table->index('active');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pathologists');
    }
};
