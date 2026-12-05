<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Trazabilidad de implantes/prótesis (contrapropuesta §6 · tecnovigilancia COFEPRIS):
 * número de serie + lote + caducidad por dispositivo, vinculado al procedimiento (expediente).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('implants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('study_id')->constrained('studies')->cascadeOnDelete();
            $table->foreignId('patient_id')->constrained('patients')->cascadeOnDelete();
            $table->string('description');                 // nombre del implante/prótesis
            $table->string('brand')->nullable();           // marca/fabricante
            $table->string('model')->nullable();           // modelo/referencia
            $table->string('serial_number')->nullable();   // número de serie (único por pieza)
            $table->string('lot_number')->nullable();      // lote
            $table->date('expiry_date')->nullable();       // caducidad
            $table->string('laterality')->nullable();      // izquierdo/derecho/bilateral/NA
            $table->unsignedInteger('quantity')->default(1);
            $table->string('notes', 500)->nullable();
            $table->foreignId('registered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['study_id']);
            $table->index('serial_number');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('implants');
    }
};
