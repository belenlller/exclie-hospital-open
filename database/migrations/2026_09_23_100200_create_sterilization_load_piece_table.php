<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Qué piezas iban dentro de cada carga de esterilización.
 *
 * El CEYE de la clínica ya registraba la carga —autoclave, ciclo, indicadores— y a
 * qué procedimiento sirvió (`sterilization_load_study`), pero NO qué instrumental
 * iba adentro. Sin eso no se puede responder «¿cuántos ciclos lleva la pinza
 * A-007?» ni, lo que importa en una auditoría, «esta carga salió NO CONFORME,
 * ¿qué piezas hay que reprocesar?».
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('sterilization_load_piece')) {
            return;
        }

        Schema::create('sterilization_load_piece', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sterilization_load_id')->constrained('sterilization_loads')->cascadeOnDelete();
            $table->foreignId('material_piece_id')->constrained('material_pieces')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['sterilization_load_id', 'material_piece_id'], 'ster_load_piece_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sterilization_load_piece');
    }
};
