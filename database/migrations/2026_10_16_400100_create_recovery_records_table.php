<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Registro de recuperación post-anestésica (UCPA), formatos de la clínica p.15-16:
 * signos por horario, serie de Aldrete (entrada · 30 · 60 · 90 · 120 · salida) con dolor
 * EVA, acceso venoso, sondas/drenajes, nota de enfermería y nota anestésica con su firma, y la
 * autorización de egreso de recuperación.
 *
 * Tabla propia (no columnas en anesthesia_records) porque tiene OTRO ciclo de vida: la llena
 * enfermería de recuperación después de que el anestesiólogo cerró la hoja trans-operatoria, y
 * se finaliza (y sella) al autorizar el egreso, no al terminar la cirugía.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recovery_records', function (Blueprint $table) {
            $table->id();
            // Dato clínico del procedimiento: misma regla que anesthesia_records.
            $table->foreignId('study_id')->unique()->constrained('studies')->cascadeOnDelete();
            // clasico (coloración) | modificado (SpO₂). La clínica usa el clásico.
            $table->string('aldrete_version', 12)->default('clasico');
            $table->string('room', 30)->nullable();
            $table->string('arrival_time', 5)->nullable();          // hora de ingreso al área
            $table->json('venous_access')->nullable();               // {site, gauge, installed_on}
            $table->string('foley', 120)->nullable();
            $table->string('drain_type', 120)->nullable();
            // Serie por intervalo: [{moment, t, actividad, respiracion, circulacion, conciencia,
            // coloracion|saturacion, total, eva, spo2, fc, ta_sys, ta_dia, fr, temp, drain_ml}]
            $table->json('intervals')->nullable();
            $table->text('nursing_note')->nullable();
            $table->foreignId('nursing_signed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('nursing_signed_at')->nullable();
            $table->text('anesthesia_note')->nullable();
            $table->foreignId('anesthesia_signed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('anesthesia_signed_at')->nullable();
            // Autorización de egreso de recuperación. El umbral se guarda con el registro: si
            // mañana cambia el ajuste, el expediente conserva contra qué se calificó.
            $table->string('discharge_authorized_name', 150)->nullable();
            $table->foreignId('discharge_authorized_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('discharge_authorized_at')->nullable();
            $table->unsignedTinyInteger('discharge_score')->nullable();
            $table->unsignedTinyInteger('discharge_min_score')->nullable();
            $table->text('discharge_override_reason')->nullable();
            $table->dateTime('finalized_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recovery_records');
    }
};
