<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Solicitudes ARCO (LFPDPPP arts. 22-29): Acceso, Rectificación, Cancelación y Oposición
 * sobre datos personales. Registro auditable del ejercicio de derechos del titular.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('arco_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('patient_id')->nullable()->constrained('patients')->nullOnDelete();
            $table->string('requester_name');                 // titular o representante
            $table->string('requester_contact')->nullable();  // correo/teléfono para responder
            $table->string('type');                           // acceso|rectificacion|cancelacion|oposicion
            $table->text('details')->nullable();              // descripción de la solicitud
            $table->string('status')->default('recibida');    // recibida|en_proceso|resuelta|rechazada
            $table->text('resolution_notes')->nullable();
            $table->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('arco_requests');
    }
};
