<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Portal del paciente: auto-registro (pre-registro) que Admisión valida.
 *
 *  · `patient_users`: la CUENTA del paciente en el portal (guard `patient`). No es un usuario
 *    del personal ni da acceso a nada del sistema.
 *  · `patient_registrations`: lo que el paciente captura (ficha de identificación, domicilio,
 *    responsable, facturación, cuestionario de historia clínica). Es un PRE-REGISTRO: no entra
 *    al expediente hasta que Admisión lo revisa y lo vincula (crea o une a un `patients`).
 *  · `patient_registration_files`: estudios y análisis que sube el paciente (disco privado).
 *
 * Solo aditiva. Al vincular, `patient_id` apunta al expediente; si el expediente se borrara,
 * el pre-registro queda (nullOnDelete) como constancia de lo que la persona declaró.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('patient_users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->rememberToken();
            $table->timestamp('last_login_at')->nullable();
            $table->timestamps();
        });

        Schema::create('patient_registrations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('patient_user_id')->unique()->constrained('patient_users')->cascadeOnDelete();
            $table->string('status', 20)->default('borrador')->index(); // borrador / enviado / vinculado / rechazado

            // Ficha de identificación (formato de la clínica p. 1).
            $table->string('first_name', 100)->nullable();
            $table->string('paternal_last_name', 100)->nullable();
            $table->string('maternal_last_name', 100)->nullable();
            $table->date('birth_date')->nullable();
            $table->string('gender', 1)->nullable();
            $table->string('curp', 18)->nullable()->index();
            $table->string('civil_status', 50)->nullable();
            $table->string('occupation', 150)->nullable();
            $table->string('education', 100)->nullable();
            $table->string('religion', 100)->nullable();
            $table->string('blood_type', 3)->nullable();

            // Domicilio y contacto.
            $table->string('phone_primary', 20)->nullable();
            $table->string('phone_secondary', 20)->nullable();
            $table->string('email')->nullable();
            $table->string('street')->nullable();
            $table->string('ext_number', 20)->nullable();
            $table->string('int_number', 20)->nullable();
            $table->string('neighborhood', 150)->nullable();
            $table->string('zip', 5)->nullable();
            $table->string('municipality', 100)->nullable();
            $table->string('state', 100)->nullable();

            // Responsable familiar y contacto de emergencia.
            $table->string('responsible_relationship', 60)->nullable();
            $table->string('responsible_name')->nullable();
            $table->string('responsible_phone', 20)->nullable();
            $table->string('responsible_address', 500)->nullable();
            $table->string('emergency_contact_name')->nullable();
            $table->string('emergency_contact_phone', 20)->nullable();

            // Facturación (opcional).
            $table->boolean('wants_invoice')->default(false);
            $table->string('tax_id', 13)->nullable();
            $table->string('legal_name')->nullable();
            $table->string('tax_system', 8)->nullable();
            $table->string('tax_zip', 5)->nullable();
            $table->string('cfdi_use', 8)->nullable();

            // Cuestionario clínico: mismas llaves que la historia clínica (NOTE_SCHEMAS).
            $table->json('questionnaire')->nullable();
            $table->json('allergies')->nullable();          // [{substance, reaction}]
            $table->text('current_medications')->nullable();
            $table->decimal('weight_kg', 5, 1)->nullable();
            $table->unsignedSmallInteger('height_cm')->nullable();

            // Consentimiento LFPDPPP (datos sensibles): versión del aviso y momento.
            $table->unsignedInteger('privacy_notice_version')->nullable();
            $table->timestamp('privacy_accepted_at')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent')->nullable();

            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('patient_id')->nullable()->constrained('patients')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('review_notes')->nullable();
            $table->timestamps();
        });

        Schema::create('patient_registration_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('patient_registration_id')->constrained('patient_registrations')->cascadeOnDelete();
            $table->string('kind', 20);                   // laboratorio / imagen / otro
            $table->string('title');
            $table->string('file_path');
            $table->string('original_name')->nullable();
            $table->string('mime')->nullable();
            $table->unsignedBigInteger('size')->default(0);
            // Copia en el expediente una vez vinculado (Admisión ya validó a la persona).
            $table->foreignId('clinical_file_id')->nullable()->constrained('clinical_files')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('patient_registration_files');
        Schema::dropIfExists('patient_registrations');
        Schema::dropIfExists('patient_users');
    }
};
