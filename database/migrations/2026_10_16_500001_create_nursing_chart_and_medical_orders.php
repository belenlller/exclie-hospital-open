<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * F3c — formatos de enfermería, notas médicas e indicaciones (papel de la clínica, p. 8-26).
 *
 * Por qué tablas hijas y no más JSON en `nursing_records`: lo que el papel captura como SERIE
 * (signos vitales cada dos horas, ingresos/egresos por turno, sondas que se instalan y se
 * retiran, soluciones que se inician y terminan, indicaciones que se dan, se aplican y se
 * suspenden) se escribe a lo largo del día por personas distintas. Un renglón por evento deja
 * a cada uno con su autor y su hora, permite sumar en SQL (balance de líquidos) y que la
 * corrección sea ANULAR el renglón con motivo — nunca editarlo ni borrarlo (NOM-004).
 *
 * Lo que es UNA hoja por momento (registro trans-operatorio, corta estancia, encabezado del
 * kárdex, nota postquirúrgica) se queda como JSON/columnas en su registro: no hay serie que sumar.
 *
 * Solo aditiva: tablas nuevas y columnas nullable.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Gráfica horaria del Registro Clínico de Enfermería (p. 12).
        Schema::create('nursing_vital_signs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('study_id')->constrained('studies')->cascadeOnDelete();
            $table->dateTime('taken_at');
            $table->unsignedSmallInteger('fc')->nullable();          // lpm
            $table->decimal('temp', 4, 1)->nullable();               // °C
            $table->unsignedSmallInteger('ta_sys')->nullable();      // mmHg
            $table->unsignedSmallInteger('ta_dia')->nullable();
            $table->unsignedSmallInteger('fr')->nullable();          // rpm
            $table->unsignedSmallInteger('spo2')->nullable();        // %
            $table->unsignedSmallInteger('glucose')->nullable();     // glicemia capilar mg/dL (dextrostix)
            $table->decimal('weight', 5, 2)->nullable();             // kg
            $table->decimal('height', 4, 2)->nullable();             // m
            $table->unsignedTinyInteger('pain')->nullable();         // EVA 0-10
            $table->string('pain_area')->nullable();
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('void_reason')->nullable();
            $table->timestamps();
            $table->index(['study_id', 'taken_at']);
        });

        // Control de líquidos por turno (TM/TV/TN): un renglón por ingreso o egreso.
        Schema::create('nursing_fluid_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('study_id')->constrained('studies')->cascadeOnDelete();
            $table->dateTime('recorded_at');
            $table->string('shift', 2);            // TM | TV | TN
            $table->string('direction', 8);        // ingreso | egreso
            $table->string('category', 32);        // ver NursingFluidEntry::CATEGORIES
            $table->unsignedInteger('volume_ml');
            $table->string('notes')->nullable();
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('void_reason')->nullable();
            $table->timestamps();
            $table->index(['study_id', 'recorded_at']);
        });

        // Sondas y catéteres: se instalan y se retiran (el retiro es el único cambio permitido).
        Schema::create('nursing_devices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('study_id')->constrained('studies')->cascadeOnDelete();
            $table->string('kind', 10);                    // sonda | cateter
            $table->string('description')->nullable();     // p. ej. «Foley», «periférico»
            $table->date('installed_on')->nullable();
            $table->string('caliber', 30)->nullable();
            $table->string('balloon', 30)->nullable();     // sonda: globo (ml)
            $table->string('puncture_site')->nullable();   // catéter: sitio de punción
            $table->date('removed_on')->nullable();
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('removed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('void_reason')->nullable();
            $table->timestamps();
        });

        // Soluciones parenterales y hemoderivados (p. 12 y sección «Soluciones» del kárdex p. 13).
        Schema::create('nursing_solutions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('study_id')->constrained('studies')->cascadeOnDelete();
            $table->string('kind', 12);                    // solucion | hemoderivado
            $table->string('prescription');
            $table->string('dose')->nullable();
            $table->dateTime('started_at')->nullable();
            $table->dateTime('ended_at')->nullable();
            $table->string('schedule')->nullable();
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('void_reason')->nullable();
            $table->timestamps();
        });

        // Hoja de indicaciones médicas intrahospitalarias (p. 25). Documento clínico: el texto
        // de la indicación no se edita ni se borra; se SUSPENDE con motivo y autor.
        Schema::create('medical_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('study_id')->constrained('studies')->cascadeOnDelete();
            $table->foreignId('patient_id')->constrained('patients')->cascadeOnDelete();
            $table->dateTime('ordered_at');
            $table->text('body');
            $table->foreignId('ordered_by')->constrained('users')->restrictOnDelete();
            // Instantánea de quién indicó (nombre y cédula al momento de firmar): el impreso no
            // cambia si después se corrige el usuario.
            $table->string('doctor_name');
            $table->string('doctor_license', 40)->nullable();
            $table->timestamp('acknowledged_at')->nullable();
            $table->foreignId('acknowledged_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('applied_at')->nullable();
            $table->foreignId('applied_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('application_note')->nullable();
            $table->timestamp('suspended_at')->nullable();
            $table->foreignId('suspended_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('suspension_reason')->nullable();
            $table->timestamps();
            $table->index(['study_id', 'ordered_at']);
        });

        // Kárdex (p. 13): signos vitales del encabezado (FC, FR, Temp, TA, SatO2, dextrostix).
        Schema::table('nursing_kardexes', function (Blueprint $table) {
            $table->json('vitals')->nullable()->after('formula');
        });

        // Enfermería en corta estancia + time-out (p. 18).
        Schema::table('nursing_records', function (Blueprint $table) {
            $table->json('short_stay')->nullable()->after('intraop');
        });

        // Nota postquirúrgica (p. 21): lo que la nota Qx no tenía.
        Schema::table('surgical_notes', function (Blueprint $table) {
            $table->string('surgery_urgency', 12)->nullable();     // programada | urgencia
            $table->json('vitals')->nullable();
            $table->boolean('instrument_count_complete')->nullable();
            $table->string('instrument_count_detail')->nullable();
            $table->boolean('trans_studies')->nullable();
            $table->string('trans_studies_detail')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('surgical_notes', function (Blueprint $table) {
            $table->dropColumn(['surgery_urgency', 'vitals', 'instrument_count_complete',
                'instrument_count_detail', 'trans_studies', 'trans_studies_detail']);
        });
        Schema::table('nursing_records', function (Blueprint $table) {
            $table->dropColumn('short_stay');
        });
        Schema::table('nursing_kardexes', function (Blueprint $table) {
            $table->dropColumn('vitals');
        });
        Schema::dropIfExists('medical_orders');
        Schema::dropIfExists('nursing_solutions');
        Schema::dropIfExists('nursing_devices');
        Schema::dropIfExists('nursing_fluid_entries');
        Schema::dropIfExists('nursing_vital_signs');
    }
};
