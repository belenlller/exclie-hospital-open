<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Informes médicos para aseguradoras: PDF oficial de la aseguradora llenado con datos capturados
 * por dictado (no desde una consulta ya estructurada — aquí Study es el procedimiento quirúrgico,
 * no una consulta ambulatoria con SOAP). Un Study puede generar varios informes (una aseguradora
 * distinta, o una regeneración corregida).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('study_insurance_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('study_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('aseguradora_key'); // AXA, MetLife, Chubb, Inbursa...
            $table->string('aseguradora_name');
            $table->string('pdf_path');
            $table->string('pdf_filename');
            $table->unsignedInteger('fields_total')->default(0);
            $table->unsignedInteger('fields_filled')->default(0);
            $table->string('ai_model')->nullable();
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->json('mapped_fields')->nullable(); // último set de valores usado (para regenerar/editar)
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('study_insurance_reports');
    }
};
