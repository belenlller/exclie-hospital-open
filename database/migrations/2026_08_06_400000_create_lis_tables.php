<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LIS portado del proyecto LIS (esquema ya verificado):
 * analitos con vocabulario LOINC/UCUM, rangos de referencia por edad/sexo, y
 * resultados con VERSIONADO INMUTABLE (una sola versión vigente por
 * (study_id, analyte_id) vía índice único con `is_current` NULLABLE — MySQL
 * admite múltiples NULL, un solo `true`). La bandera fuera-de-rango NUNCA se
 * persiste: se deriva en lectura (Analyte::flagFor) con el sexo/edad capturados
 * al momento de medir.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('analytes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('study_type_id')->constrained('study_types')->restrictOnDelete();
            $table->string('name');
            $table->string('code')->nullable();
            $table->string('loinc_code')->nullable();   // interoperabilidad NOM-024/SIRES
            $table->string('unit_ucum')->nullable();    // unidad en notación UCUM
            $table->unsignedTinyInteger('decimals')->default(2);
            $table->boolean('active')->default(true);
            $table->timestamps();

            $table->index('study_type_id');
        });

        Schema::create('reference_ranges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('analyte_id')->constrained('analytes')->restrictOnDelete();
            $table->enum('sex', ['M', 'F', 'any'])->default('any');
            $table->unsignedInteger('age_min_days')->nullable(); // null = extremo abierto
            $table->unsignedInteger('age_max_days')->nullable();
            $table->decimal('low', 12, 4)->nullable();           // null = sin cota inferior
            $table->decimal('high', 12, 4)->nullable();          // null = sin cota superior
            $table->string('unit_ucum')->nullable();
            $table->date('effective_from')->nullable();          // vigencia versionable
            $table->date('effective_to')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();

            $table->index('analyte_id');
        });

        Schema::create('results', function (Blueprint $table) {
            $table->id();
            $table->foreignId('study_id')->constrained('studies')->cascadeOnDelete();
            $table->foreignId('analyte_id')->constrained('analytes')->restrictOnDelete();
            $table->foreignId('entered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('value_num', 18, 6)->nullable();
            $table->string('value_text')->nullable();
            $table->string('unit_ucum')->nullable();             // snapshot del catálogo al capturar
            $table->enum('sex', ['M', 'F', 'any'])->default('any'); // snapshot del expediente al medir
            $table->unsignedInteger('age_days')->nullable();
            $table->dateTime('measured_at')->nullable();
            $table->string('notes', 1000)->nullable();
            // NULLABLE a propósito: la unicidad solo aplica a la versión vigente
            // (true); las selladas quedan NULL (nunca false).
            $table->boolean('is_current')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['study_id', 'analyte_id', 'is_current']);
            $table->index('study_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('results');
        Schema::dropIfExists('reference_ranges');
        Schema::dropIfExists('analytes');
    }
};
