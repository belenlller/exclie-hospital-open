<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Gestión de laboratorios/estudios preoperatorios (NOM-026: valoración con estudios
 * previos; gestión documental de resultados externos) y campos NOM-006 faltantes
 * en el registro de anestesia (técnica, premedicación, líquidos, complicaciones).
 */
return new class extends Migration
{
    public function up(): void
    {
        // Solicitud de estudios (una o más por procedimiento).
        Schema::create('lab_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('study_id')->constrained('studies')->cascadeOnDelete();
            $table->foreignId('patient_id')->constrained('patients')->cascadeOnDelete();
            $table->foreignId('ordered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 20)->default('solicitado'); // solicitado / parcial / completo
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        // Renglones de la solicitud: un estudio por renglón, con resultado documental
        // (PDF adjunto en clinical_files) y/o valores clave capturados.
        Schema::create('lab_order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lab_order_id')->constrained('lab_orders')->cascadeOnDelete();
            $table->string('test_key', 40);              // llave del catálogo (bh, qs, …) u 'otro'
            $table->string('test_name');
            $table->string('loinc', 20)->nullable();     // código LOINC (interoperabilidad NOM-024/FHIR)
            $table->string('status', 20)->default('pendiente'); // pendiente / cargado
            $table->foreignId('clinical_file_id')->nullable()->constrained('clinical_files')->nullOnDelete();
            // Valores clave capturados: [{label, value, unit, ref_low, ref_high, abnormal}]
            $table->json('values')->nullable();
            $table->boolean('has_abnormal')->default(false);
            $table->dateTime('resulted_at')->nullable();
            $table->timestamps();

            $table->index(['lab_order_id', 'status']);
        });

        // NOM-006: técnica anestésica, premedicación, balance de líquidos y complicaciones.
        Schema::table('anesthesia_records', function (Blueprint $table) {
            $table->string('technique')->nullable()->after('pre_assessment');   // general balanceada / regional / sedación…
            $table->text('premedication')->nullable()->after('technique');      // medicación preanestésica indicada
            $table->unsignedInteger('fluids_ml')->nullable()->after('trans_events');     // líquidos administrados
            $table->unsignedInteger('blood_loss_ml')->nullable()->after('fluids_ml');    // sangrado estimado
            $table->unsignedInteger('urine_ml')->nullable()->after('blood_loss_ml');     // uresis
            $table->text('complications')->nullable()->after('post_notes');    // complicaciones postanestésicas
        });
    }

    public function down(): void
    {
        Schema::table('anesthesia_records', function (Blueprint $table) {
            $table->dropColumn(['technique', 'premedication', 'fluids_ml', 'blood_loss_ml', 'urine_ml', 'complications']);
        });
        Schema::dropIfExists('lab_order_items');
        Schema::dropIfExists('lab_orders');
    }
};
