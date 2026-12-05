<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * DOCUMENTOS DE LA EMPRESA (Configuración → §3 de la spec de la clínica).
 *
 * Constancia de situación fiscal, carátula de cuenta bancaria, licencias y permisos.
 * Hoy esos papeles viven en el correo de alguien: cuando el SAT, COFEPRIS o un proveedor
 * los pide, se buscan a mano y nadie sabe si el que se manda es el vigente.
 *
 * NO es `compliance_items`: ese es el checklist COFEPRIS con vigencias y estatus, y guarda
 * una REFERENCIA de texto (`doc_ref`), no el archivo. Aquí vive el ARCHIVO de la empresa.
 * NO es `legal_documents`: esos son textos legales versionados que firma el paciente.
 *
 * `expires_on` existe porque una licencia vencida es exactamente el hallazgo que una
 * revisión levanta primero, y un archivo sin fecha de vigencia no avisa.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('company_documents')) {
            return;
        }

        Schema::create('company_documents', function (Blueprint $table) {
            $table->id();
            // csf | bancario | licencia | permiso | otro. Texto y no enum: la siguiente
            // clínica traerá un tipo de papel que aquí no existe, y un enum obliga a migrar.
            $table->string('type', 30)->default('otro');
            $table->string('name');
            $table->string('file_path');
            $table->string('original_name')->nullable();
            $table->string('mime', 120)->nullable();
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->date('issued_on')->nullable();
            $table->date('expires_on')->nullable();
            $table->text('notes')->nullable();
            // El usuario puede borrarse; el documento y su rastro no deben irse con él.
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            // La pantalla lista por tipo y ordena por vigencia: el índice es el de esa consulta.
            $table->index(['type', 'expires_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('company_documents');
    }
};
