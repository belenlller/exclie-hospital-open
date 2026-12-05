<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Solicitud de Estudio Histopatológico + trazabilidad de la muestra (etiqueta de patología).
 * No existía ningún módulo para esto (confirmado: grep "histopatolog" sin resultados antes de
 * esta migración). Vinculado al procedimiento (Study), igual que Implantes/Fotografías clínicas.
 * Ver BETA-TEST-SONNET5.md.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pathology_studies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('study_id')->constrained('studies')->cascadeOnDelete();
            $table->foreignId('patient_id')->constrained('patients')->cascadeOnDelete();
            $table->string('pathologist_name')->nullable();    // Médico Patólogo (texto libre)
            $table->text('diagnosis')->nullable();
            $table->string('specimen')->nullable();             // Espécimen / Pieza
            $table->text('observations')->nullable();
            $table->date('sample_date')->nullable();            // Fecha de toma de muestra
            $table->string('type')->nullable();                 // transoperatorio | definitivo
            $table->string('status')->default('solicitado');    // solicitado | en_proceso | resultado_recibido
            $table->text('result')->nullable();                 // resultado, cuando llega
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('registered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['study_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pathology_studies');
    }
};
