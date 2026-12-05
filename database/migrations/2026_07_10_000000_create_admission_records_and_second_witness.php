<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Faltantes detectados en la auditoría COFEPRIS/NOM (jul-2026):
 * - admission_records: Hoja de Ingreso/Admisión (NOM-004 §7-8 + NOM-026: adulto responsable
 *   que acompaña al egreso ambulatorio). Una por procedimiento (study).
 * - consent_forms.witness2: la NOM-004 §10.1.1 exige DOS testigos en las cartas de
 *   consentimiento informado (hoy solo se captura uno).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admission_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('study_id')->unique()->constrained('studies')->cascadeOnDelete();
            $table->foreignId('patient_id')->constrained('patients')->cascadeOnDelete();
            $table->dateTime('admitted_at')->nullable();
            $table->string('admission_type', 20)->nullable();      // programada / urgencia
            $table->string('service')->nullable();                 // ej. Cirugía ambulatoria
            $table->string('referring_doctor')->nullable();        // médico que refiere (si aplica)
            // Responsable legal / representante (NOM-004 §5.9)
            $table->string('responsible_name')->nullable();
            $table->string('responsible_relationship')->nullable();
            $table->string('responsible_phone', 30)->nullable();
            // Adulto responsable que acompaña al paciente al egreso (NOM-026 CMA)
            $table->string('companion_name')->nullable();
            $table->string('companion_phone', 30)->nullable();
            // Contacto de emergencia
            $table->string('emergency_contact_name')->nullable();
            $table->string('emergency_contact_phone', 30)->nullable();
            $table->text('belongings')->nullable();                // pertenencias / objetos de valor
            $table->text('observations')->nullable();
            // Entrega de documentos al ingreso (verificación sanitaria)
            $table->boolean('rights_card_given')->default(false);  // Carta de Derechos de los Pacientes
            $table->boolean('privacy_notice_given')->default(false); // Aviso de Privacidad (LFPDPPP)
            $table->foreignId('admitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('finalized_at')->nullable();          // finalizada = inmutable (NOM-004)
            $table->timestamps();
        });

        Schema::table('consent_forms', function (Blueprint $table) {
            $table->string('witness2')->nullable()->after('witness');
        });
    }

    public function down(): void
    {
        Schema::table('consent_forms', function (Blueprint $table) {
            $table->dropColumn('witness2');
        });
        Schema::dropIfExists('admission_records');
    }
};
