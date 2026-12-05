<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * URGENCIAS con TRIAGE de 5 niveles (código de colores tipo
 * Manchester/Triage MX: 1 rojo inmediato … 5 azul no urgente). La visita es el
 * registro de llegada; el triage le asigna nivel/color y tiempo objetivo; la
 * atención puede terminar en alta o CONVERTIRSE en procedimiento del sistema
 * (study_id) con cama/área de Urgencias (BedAssignment) — así el flujo entra al
 * expediente, cobro y hospitalización existentes sin duplicar nada.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('emergency_visits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('patient_id')->constrained('patients')->restrictOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->dateTime('arrived_at');
            $table->string('chief_complaint', 500);                 // motivo de consulta
            $table->unsignedTinyInteger('triage_level')->nullable(); // 1..5; null = sin triage aún
            $table->dateTime('triage_at')->nullable();
            $table->foreignId('triage_by')->nullable()->constrained('users')->nullOnDelete();
            // Signos vitales del triage (texto corto: se capturan como se dictan).
            $table->string('vital_ta', 20)->nullable();   // tensión arterial (ej. 120/80)
            $table->unsignedSmallInteger('vital_fc')->nullable();   // frecuencia cardiaca
            $table->unsignedSmallInteger('vital_fr')->nullable();   // frecuencia respiratoria
            $table->decimal('vital_temp', 4, 1)->nullable();        // temperatura °C
            $table->unsignedTinyInteger('vital_spo2')->nullable();  // saturación %
            $table->string('status', 20)->default('espera');        // espera|atencion|observacion|ingreso|alta
            $table->foreignId('attended_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('attention_started_at')->nullable();
            $table->dateTime('discharged_at')->nullable();
            // Conversión a procedimiento/hospitalización (flujo existente del HIS).
            $table->foreignId('study_id')->nullable()->constrained('studies')->nullOnDelete();
            $table->string('notes', 1000)->nullable();
            $table->timestamps();

            $table->index(['arrived_at', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('emergency_visits');
    }
};
