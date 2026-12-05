<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * BANCO DE SANGRE (versión servicio transfusional): inventario de
 * hemocomponentes (unidades con grupo/Rh, caducidad y estado) y SOLICITUDES de
 * transfusión ligadas a paciente/procedimiento. El flujo clínico completo
 * (pruebas cruzadas, reacciones) queda fuera del alcance demo; el estado de la
 * unidad y de la solicitud modelan el ciclo esencial: disponible → reservada →
 * transfundida (o caducada).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('blood_units', function (Blueprint $table) {
            $table->id();
            $table->string('component', 30);            // eritrocitos|plasma|plaquetas|crioprecipitado
            $table->string('blood_type', 5);            // A+, O-, AB+…
            $table->string('donor_code', 40)->nullable(); // folio del donador (anonimizado)
            $table->date('collected_at');
            $table->date('expires_at');
            $table->string('status', 20)->default('disponible'); // disponible|reservada|transfundida|caducada
            $table->foreignId('transfusion_request_id')->nullable(); // reserva (FK lógica, se declara abajo)
            $table->string('notes')->nullable();
            $table->timestamps();

            $table->index(['component', 'blood_type', 'status']);
        });

        Schema::create('transfusion_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('patient_id')->constrained('patients')->restrictOnDelete();
            $table->foreignId('study_id')->nullable()->constrained('studies')->nullOnDelete();
            $table->string('component', 30);
            $table->string('blood_type', 5);
            $table->unsignedTinyInteger('units_requested')->default(1);
            $table->string('urgency', 20)->default('programada'); // programada|urgente|inmediata
            $table->string('reason', 500);                        // indicación clínica
            $table->string('status', 20)->default('solicitada');  // solicitada|reservada|transfundida|cancelada
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('transfused_at')->nullable();
            $table->string('notes', 1000)->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
        });

        Schema::table('blood_units', function (Blueprint $table) {
            $table->foreign('transfusion_request_id')->references('id')->on('transfusion_requests')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('blood_units', function (Blueprint $table) {
            $table->dropForeign(['transfusion_request_id']);
        });
        Schema::dropIfExists('transfusion_requests');
        Schema::dropIfExists('blood_units');
    }
};
