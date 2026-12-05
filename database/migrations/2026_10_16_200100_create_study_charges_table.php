<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * F2 · CUENTA DESGLOSADA del procedimiento: un renglón por insumo, medicamento o cargo
 * hospitalario que se le cobra a la paciente.
 *
 * Todo lo que define el dinero es SNAPSHOT al cargar (descripción, precio sin IVA, tasa): si
 * mañana cambia el catálogo, la cuenta de hoy no se mueve. Un renglón NO se borra: se ANULA
 * con motivo (`voided_*`). Por eso `study_id` es restrict: un estudio con cuenta no se borra.
 * Los catálogos de origen son nullOnDelete porque el snapshot ya guarda lo necesario.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('study_charges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('study_id')->constrained('studies')->restrictOnDelete();
            $table->string('kind', 20); // insumo | medicamento | cargo_hospitalario | otro
            $table->foreignId('material_id')->nullable()->constrained('materials')->nullOnDelete();
            $table->foreignId('hospital_charge_id')->nullable()->constrained('hospital_charges')->nullOnDelete();
            $table->string('description', 255);
            $table->decimal('quantity', 10, 2);
            $table->decimal('unit_price', 12, 2); // sin IVA
            $table->decimal('iva_rate', 5, 4);
            $table->string('source', 20); // consumo | plantilla | manual
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('void_reason', 255)->nullable();
            $table->timestamps();

            $table->index(['study_id', 'voided_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('study_charges');
    }
};
