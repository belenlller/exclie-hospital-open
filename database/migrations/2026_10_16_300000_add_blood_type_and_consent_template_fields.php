<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Formatos de la clínica (F3a, oct-2026) — solo columnas nuevas, todas nullable (aditiva):
 * - patients.blood_type: la Ficha de Identificación de la clínica pide «Tipo de sangre / RH»
 *   y el expediente no lo tenía (se imprimía vacío).
 * - admission_records.responsible_address: la ficha pide el domicilio del responsable
 *   familiar; el responsable vive en la Hoja de Ingreso (nombre/parentesco/teléfono).
 * - consent_forms.details: campos del consentimiento de procedimiento invasivo de la clínica
 *   (electiva/urgente, diagnóstico previo, procedimiento proyectado, riesgos, beneficios,
 *   alternativas, «Yo ___»).
 * - consent_forms.template_version_id: la versión EXACTA de la plantilla (Doc. Legales) que
 *   se copió al crear el consentimiento. El texto ya vive copiado en `content`; esto solo deja
 *   la traza de qué versión era (mismo patrón que la Hoja de Ingreso con el Aviso).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('patients', function (Blueprint $table) {
            $table->string('blood_type', 5)->nullable();
        });

        Schema::table('admission_records', function (Blueprint $table) {
            $table->string('responsible_address', 255)->nullable();
        });

        Schema::table('consent_forms', function (Blueprint $table) {
            $table->json('details')->nullable();
            $table->foreignId('template_version_id')->nullable()
                ->constrained('legal_document_versions')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('consent_forms', function (Blueprint $table) {
            $table->dropConstrainedForeignId('template_version_id');
            $table->dropColumn('details');
        });
        Schema::table('admission_records', function (Blueprint $table) {
            $table->dropColumn('responsible_address');
        });
        Schema::table('patients', function (Blueprint $table) {
            $table->dropColumn('blood_type');
        });
    }
};
