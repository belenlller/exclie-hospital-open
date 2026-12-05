<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Documentos clínicos emitidos con e.firma del SAT (Cumplimiento 2026). ADITIVA: solo tablas nuevas
 * y columnas nullable en `users` (datos legales del médico, RAM arts. 64-65) y `emisores` (CLUES).
 *
 * FKs: la e.firma, los documentos emitidos y la bitácora NUNCA se borran en cascada (valor
 * probatorio, NOM-024). Si el paciente se borra, el documento conserva su snapshot firmado.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // `professional_id` (cédula profesional) ya existe desde 2026-06-09.
            $table->string('rfc', 13)->nullable();
            $table->string('curp', 18)->nullable();
            $table->string('specialty')->nullable();
            $table->string('specialty_license', 30)->nullable();
            // Institución que expidió el título (RAM art. 64).
            $table->string('degree_institution')->nullable();
        });

        Schema::table('emisores', function (Blueprint $table) {
            // Clave Única de Establecimientos de Salud: se imprime en los documentos firmados.
            $table->string('clues', 20)->nullable();
        });

        Schema::create('signing_certificates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('provider', 20)->default('sat_efirma');
            $table->string('serial_number', 64);
            $table->text('issuer_dn');
            $table->string('subject_rfc', 13);
            $table->string('subject_curp', 18)->nullable();
            $table->string('subject_name')->nullable();
            $table->dateTime('valid_from');
            $table->dateTime('valid_to');
            $table->binary('cer_der');
            $table->char('cer_sha256', 64);
            // .key tal como la entregó el SAT (PKCS#8 cifrada con la contraseña del médico) dentro de un sobre
            // XChaCha20-Poly1305 cuya llave (DEK) va envuelta por Cloud KMS. Nadie puede usarla sin la contraseña.
            $table->binary('key_ciphertext');
            $table->binary('key_nonce');
            $table->binary('dek_wrapped');
            $table->string('kek_ref');
            $table->string('revocation_status', 12)->default('unknown');
            $table->dateTime('revocation_checked_at')->nullable();
            $table->dateTime('revocation_unknown_since')->nullable();
            $table->string('status', 12)->default('active');
            $table->string('consent_version', 20);
            $table->dateTime('consent_accepted_at');
            $table->string('consent_ip', 45)->nullable();
            $table->timestamps();
            $table->index(['user_id', 'status']);
        });

        Schema::create('signing_unlocks', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('certificate_id')->constrained('signing_certificates')->restrictOnDelete();
            $table->char('session_hash', 64);
            $table->binary('sealed_key');
            $table->binary('nonce');
            $table->dateTime('expires_at');
            $table->dateTime('revoked_at')->nullable();
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->timestamps();
            $table->index(['user_id', 'expires_at']);
        });

        Schema::create('document_folio_counters', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('series', 10);
            $table->unsignedBigInteger('next_value')->default(1);
            $table->timestamps();
            $table->unique(['user_id', 'series']);
        });

        Schema::create('issued_documents', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('verification_token', 32)->unique();
            $table->foreignId('emisor_id')->nullable()->constrained('emisores')->nullOnDelete();
            $table->foreignId('issuer_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('patient_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('study_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type', 30);
            $table->nullableMorphs('source');
            $table->string('series', 10);
            $table->unsignedBigInteger('folio');
            $table->string('folio_display', 40);
            $table->unsignedSmallInteger('schema_version')->default(1);
            $table->longText('snapshot');
            $table->longText('canonical_string');
            $table->char('content_sha256', 64);
            $table->text('signature');
            $table->string('signature_alg', 30)->default('RSA-SHA256-PKCS1v15');
            $table->foreignId('certificate_id')->constrained('signing_certificates')->restrictOnDelete();
            $table->string('certificate_serial', 64);
            $table->dateTime('issued_at');
            $table->string('status', 12)->default('issued');
            $table->dateTime('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('cancellation_reason')->nullable();
            $table->text('cancellation_signature')->nullable();
            $table->foreignId('replaces_id')->nullable()->constrained('issued_documents')->nullOnDelete();
            $table->foreignId('replaced_by_id')->nullable()->constrained('issued_documents')->nullOnDelete();
            // El paciente se queda copia de todo MENOS de las notas médicas (decisión del responsable del producto, 2026-10-19).
            $table->boolean('patient_visible')->default(true);
            // Constancia de conservación NOM-151 (PSC), opcional.
            $table->string('nom151_status', 20)->nullable();
            $table->string('nom151_provider', 60)->nullable();
            $table->binary('nom151_receipt')->nullable();
            $table->dateTime('nom151_at')->nullable();
            $table->timestamps();
            $table->unique(['issuer_user_id', 'series', 'folio']);
            $table->index(['patient_id', 'type']);
        });

        Schema::create('signing_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('certificate_id')->nullable()->constrained('signing_certificates')->nullOnDelete();
            $table->uuid('unlock_id')->nullable();
            $table->foreignId('issued_document_id')->nullable()->constrained('issued_documents')->nullOnDelete();
            $table->string('event', 30);
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->json('meta')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['user_id', 'event']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('signing_events');
        Schema::dropIfExists('issued_documents');
        Schema::dropIfExists('document_folio_counters');
        Schema::dropIfExists('signing_unlocks');
        Schema::dropIfExists('signing_certificates');
        Schema::table('emisores', fn (Blueprint $table) => $table->dropColumn('clues'));
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['rfc', 'curp', 'specialty', 'specialty_license', 'degree_institution']));
    }
};
