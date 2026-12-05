<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * INTERCONSULTAS (desarrollo nuevo; no existe en ningún producto de
 * la familia): solicitud de valoración por otra especialidad sobre un episodio
 * (Study), transversal a urgencias/hospitalización/consulta externa porque
 * todas cuelgan del mismo troncal. Ciclo: solicitada → en_atencion → respondida
 * (o cancelada). La RESPUESTA es una ClinicalNote tipo 'interconsulta'
 * finalizada (NOM-004: nota firmada e inmutable), no un campo suelto.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('interconsultations', function (Blueprint $table) {
            $table->id();
            // Hija clínica del episodio (mismo criterio que notas/implantes).
            $table->foreignId('study_id')->constrained('studies')->cascadeOnDelete();
            $table->foreignId('patient_id')->constrained('patients')->cascadeOnDelete();
            $table->string('specialty', 120);                 // especialidad solicitada
            $table->string('priority', 15)->default('ordinaria'); // ordinaria|urgente
            $table->string('status', 20)->default('solicitada');  // solicitada|en_atencion|respondida|cancelada
            $table->string('reason', 500);                    // pregunta clínica / motivo
            $table->text('summary')->nullable();              // resumen clínico para el interconsultante
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            // La respuesta vive como nota NOM-004; aquí solo la referencia.
            $table->foreignId('response_note_id')->nullable()->constrained('clinical_notes')->nullOnDelete();
            $table->dateTime('requested_at');
            $table->dateTime('attended_at')->nullable();      // cuándo la tomó el interconsultante
            $table->dateTime('responded_at')->nullable();
            $table->string('cancel_reason', 255)->nullable();
            $table->timestamps();

            $table->index(['status', 'priority', 'requested_at']);
            $table->index(['assigned_to', 'status']);
            $table->index(['study_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('interconsultations');
    }
};
