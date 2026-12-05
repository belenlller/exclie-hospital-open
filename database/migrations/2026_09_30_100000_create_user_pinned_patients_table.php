<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * M-006 (2ª parte) — Pacientes fijados por usuario ("Seguimientos activos").
 *
 * El pin es del PROFESIONAL, no de la clínica: cada usuario ve solo los suyos
 * (ownership por `user_id`). Estado ligero de seguimiento (Crítico/Observación/
 * Estable/Nuevo) para el atajo global del header.
 *
 * FKs en cascada a propósito: un pin es estado de interfaz, no dato clínico ni de
 * catálogo. Al borrarse el usuario o el paciente sus pines desaparecen; la bitácora
 * (`audit_log`) no depende de esta tabla.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_pinned_patients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('patient_id')->constrained()->cascadeOnDelete();
            // Nivel de seguimiento; se valida server-side contra la lista cerrada del modelo.
            $table->string('status')->default('Nuevo');
            $table->text('reason')->nullable();
            $table->integer('sort_order')->default(0);
            $table->timestamps();

            // Un usuario no fija dos veces al mismo paciente.
            $table->unique(['user_id', 'patient_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_pinned_patients');
    }
};
