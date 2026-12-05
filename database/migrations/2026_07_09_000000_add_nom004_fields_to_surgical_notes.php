<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Campos faltantes en Notas Qx detectados al comparar contra los formatos físicos de la clínica
 * (Hoja Médica Quirúrgica A/B): clasificación de herida, factores de riesgo, segundo ayudante.
 * Ver BETA-TEST-SONNET5.md.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('surgical_notes', function (Blueprint $table) {
            $table->string('wound_classification')->nullable()->after('procedure_description');
            // Tabaquismo/alcoholismo: factores de riesgo capturados en la nota pre-quirúrgica.
            $table->boolean('smoking')->default(false)->after('wound_classification');
            $table->boolean('alcoholism')->default(false)->after('smoking');
            // Segundo ayudante: la Hoja Médica Quirúrgica B distingue "1er ayudante" y "2do Ayudante".
            $table->foreignId('second_assistant_surgeon_id')->nullable()->after('assistant_surgeon_id')
                ->constrained('surgeons')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('surgical_notes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('second_assistant_surgeon_id');
            $table->dropColumn(['wound_classification', 'smoking', 'alcoholism']);
        });
    }
};
