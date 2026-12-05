<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SOLICITUDES DE CREDENCIALIZACIÓN — el registro público de médicos, anestesiólogos y enfermería.
 *
 * ── DE DÓNDE SALE ────────────────────────────────────────────────────────────────────
 * el responsable del producto (08-sep-2026): los tres sistemas de la familia llevan un botón de
 * «Registro» en la pantalla de entrada, con tres formularios: Médicos, Médicos de anestesia y
 * Enfermeras. La base es la carta de credencialización de Enalta Medical Center: título y
 * cédulas (estatal y federal, de medicina general y de especialidad), diploma, certificado y
 * re-certificación del Consejo, fotografía, identificación, CURP, RFC, comprobante de domicilio,
 * currículum, póliza de responsabilidad civil (cobertura mínima $5,000,000 MXN) y datos
 * bancarios.
 *
 * ── POR QUÉ ES UNA TABLA APARTE Y NO `doctors` ───────────────────────────────────────
 * Dos razones, y las dos son de seguridad:
 *
 *  1. **Lo que entra por un formulario abierto a internet nace PENDIENTE, no activo.** Si el
 *     registro escribiera directamente en `doctors`, cualquiera podría darse de alta como
 *     cirujano y aparecer en la agenda esa misma tarde. La solicitud la revisa administración
 *     y sólo al aprobarla existe el médico en el catálogo. Ninguna cuenta de acceso se crea
 *     desde aquí, nunca: las cuentas las da el administrador.
 *  2. **La carta pide más de lo que el catálogo sabe guardar.** `doctors` tiene UNA cédula y UNA
 *     de especialidad; la carta distingue estatal y federal para cada una, y añade consejo,
 *     re-certificación y póliza con sus vigencias. Todo eso se conserva aquí completo, y al
 *     aprobar se vuelca al catálogo lo que cabe, sin tirar lo demás.
 *
 * Los datos bancarios y el RFC son datos personales sensibles de terceros: van al mismo régimen
 * que en `doctors` (ocultos en el modelo, vista `medicos.bancarios` para leerlos).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('credential_requests', function (Blueprint $table) {
            $table->id();
            // medico | anestesiologo | enfermeria — decide el formulario y a qué catálogo va.
            $table->string('kind', 20);
            // pendiente | aprobada | rechazada
            $table->string('status', 20)->default('pendiente');

            // ── Personales ──
            $table->string('name');
            $table->string('email');
            $table->string('phone', 40)->nullable();
            $table->string('curp', 18)->nullable();
            $table->string('rfc', 13)->nullable();
            $table->date('birth_date')->nullable();
            $table->text('address')->nullable();

            // ── Profesionales ──
            $table->string('specialty')->nullable();
            $table->string('university')->nullable();
            $table->string('cedula_federal', 30)->nullable();          // cédula federal profesional
            $table->string('cedula_estatal', 30)->nullable();          // cédula estatal profesional
            $table->string('cedula_especialidad_federal', 30)->nullable();
            $table->string('cedula_especialidad_estatal', 30)->nullable();
            $table->string('council')->nullable();                     // Consejo Mexicano de la especialidad
            $table->date('council_certified_on')->nullable();
            $table->date('council_expires_on')->nullable();
            $table->date('recertified_on')->nullable();
            $table->date('recert_expires_on')->nullable();

            // ── Póliza de responsabilidad civil ──
            $table->string('insurance_company')->nullable();
            $table->string('insurance_policy', 60)->nullable();
            $table->decimal('insurance_coverage', 14, 2)->nullable(); // MXN; la carta pide ≥ 5,000,000
            $table->date('insurance_expires_on')->nullable();

            // ── Bancarios (sensibles) ──
            $table->string('bank_name', 120)->nullable();
            $table->string('bank_clabe', 30)->nullable();
            $table->string('bank_account', 30)->nullable();
            $table->string('bank_holder')->nullable();

            // ── Trazabilidad ──
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('review_notes')->nullable();
            // A qué fila del catálogo dio lugar, si se aprobó.
            $table->foreignId('doctor_id')->nullable()->constrained('doctors')->nullOnDelete();
            $table->foreignId('nurse_id')->nullable()->constrained('nurses')->nullOnDelete();
            $table->foreignId('anesthesiologist_id')->nullable()->constrained('anesthesiologists')->nullOnDelete();

            $table->timestamps();

            $table->index(['status', 'kind']);
            $table->index('cedula_federal');
        });

        Schema::create('credential_request_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('credential_request_id')->constrained('credential_requests')->cascadeOnDelete();
            // Ver `CredentialRequestDocument::TYPES` — la lista de la carta.
            $table->string('type', 50);
            // frente | reverso | null — la carta pide «ambos lados» de títulos y cédulas.
            $table->string('side', 10)->nullable();
            $table->string('file_path');
            $table->string('original_name');
            $table->string('mime', 100)->nullable();
            $table->unsignedBigInteger('size_bytes')->default(0);
            $table->timestamps();

            $table->index(['credential_request_id', 'type']);
        });

        // El catálogo aprende la CURP (identificador estándar de una persona en México) y de qué
        // solicitud nació el médico, para poder volver a los documentos originales.
        Schema::table('doctors', function (Blueprint $table) {
            if (! Schema::hasColumn('doctors', 'curp')) {
                $table->string('curp', 18)->nullable()->after('professional_id');
            }
            if (! Schema::hasColumn('doctors', 'credential_request_id')) {
                $table->foreignId('credential_request_id')->nullable()->after('notes')
                    ->constrained('credential_requests')->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('doctors', function (Blueprint $table) {
            if (Schema::hasColumn('doctors', 'credential_request_id')) {
                $table->dropConstrainedForeignId('credential_request_id');
            }
            if (Schema::hasColumn('doctors', 'curp')) {
                $table->dropColumn('curp');
            }
        });
        Schema::dropIfExists('credential_request_documents');
        Schema::dropIfExists('credential_requests');
    }
};
