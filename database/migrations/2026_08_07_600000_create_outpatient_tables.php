<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * CONSULTA EXTERNA: consultorios (catálogo white-label), tipos de cita
 * y CITAS con el ciclo completo habitual de un HIS (tipo de cita, estado, hora de
 * llegada, tiempo de espera, colectivo/convenio y observaciones). Al pasar a
 * consulta, la cita se convierte en episodio (Study con servicio de la modalidad
 * CON), reusando expediente, notas NOM-004, recetas, laboratorios y cobro.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('consulting_rooms', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80)->unique();      // "Consultorio 101"
            $table->string('specialty', 120)->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::create('appointment_types', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80)->unique();      // Primera vez / Subsecuente / Control post-Qx
            $table->unsignedSmallInteger('duration_min')->default(30);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::create('appointments', function (Blueprint $table) {
            $table->id();
            // La cita es dato clínico-administrativo del paciente.
            $table->foreignId('patient_id')->constrained('patients')->cascadeOnDelete();
            // Catálogos: nunca en cascada — un consultorio/tipo en uso no se borra.
            $table->foreignId('consulting_room_id')->constrained('consulting_rooms')->restrictOnDelete();
            $table->foreignId('appointment_type_id')->constrained('appointment_types')->restrictOnDelete();
            $table->foreignId('attending_id')->nullable()->constrained('users')->nullOnDelete(); // médico
            $table->foreignId('payer_id')->nullable()->constrained('payers')->restrictOnDelete(); // colectivo/convenio
            $table->foreignId('study_id')->nullable()->constrained('studies')->nullOnDelete();    // episodio al atender
            $table->string('status', 20)->default('programada'); // programada|confirmada|espera|consulta|atendida|no_acudio|cancelada
            $table->dateTime('scheduled_at');
            $table->unsignedSmallInteger('duration_min')->default(30);
            $table->dateTime('arrived_at')->nullable();   // hora de llegada
            $table->dateTime('started_at')->nullable();   // inicio de consulta → espera = started-arrived
            $table->dateTime('finished_at')->nullable();
            $table->string('reason', 500)->nullable();       // motivo de consulta
            $table->string('observations', 1000)->nullable();
            $table->string('cancel_reason', 255)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['scheduled_at', 'status']);
            $table->index(['consulting_room_id', 'scheduled_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('appointments');
        Schema::dropIfExists('appointment_types');
        Schema::dropIfExists('consulting_rooms');
    }
};
