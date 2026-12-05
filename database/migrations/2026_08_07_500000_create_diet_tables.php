<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * DIETAS (porte del módulo de Nutrición del Exclie EMR, adaptado a
 * hospital): catálogo de dietas hospitalarias (white label, configurable por
 * hospital) y ÓRDENES de dieta ligadas al episodio (Study). El cambio de dieta
 * es una orden nueva (la previa se finaliza), nunca edición de la anterior —
 * el historial de indicaciones dietéticas forma parte del expediente (NOM-004).
 * El plan por tiempos de comida (meal_plan) hereda el concepto de slots del
 * EMR (desayuno/colación/comida/cena) sin arrastrar sus 6 tablas de planes
 * semanales ambulatorios, que no aplican a la orden hospitalaria.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('diet_types', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120)->unique();
            $table->string('description', 500)->nullable();
            $table->text('default_indications')->nullable(); // se precargan al asignar
            $table->boolean('is_npo')->default(false);       // ayuno: cocina NO prepara charola
            $table->json('tags')->nullable();                // ["post-qx","diabetes"] — herencia EMR
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::create('diet_orders', function (Blueprint $table) {
            $table->id();
            // Hijo clínico del procedimiento (mismo criterio que implantes/notas).
            $table->foreignId('study_id')->constrained('studies')->cascadeOnDelete();
            $table->foreignId('patient_id')->constrained('patients')->cascadeOnDelete();
            // Catálogo: nunca en cascada — una dieta en uso no se borra.
            $table->foreignId('diet_type_id')->constrained('diet_types')->restrictOnDelete();
            $table->string('status', 20)->default('activa'); // activa|suspendida|finalizada
            $table->string('restrictions', 255)->nullable(); // "sin irritantes, sin lácteos"
            $table->text('indications')->nullable();         // instrucciones a cocina/paciente
            $table->json('meal_plan')->nullable();           // slots por tiempo de comida
            $table->dateTime('starts_at');
            $table->dateTime('ends_at')->nullable();
            $table->string('suspend_reason', 255)->nullable();
            $table->foreignId('ordered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['study_id', 'status']);
            $table->index(['status', 'starts_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('diet_orders');
        Schema::dropIfExists('diet_types');
    }
};
