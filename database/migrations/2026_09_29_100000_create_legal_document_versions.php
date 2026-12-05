<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M-010 (LFPDPPP) — versiones inmutables de los documentos legales.
 *
 * `legal_documents.content` se sobrescribía en la misma fila al editar el Aviso de Privacidad:
 * quedaba el número de versión, pero no QUÉ decía la versión que la paciente recibió. Aquí cada
 * versión es una fila append-only (el modelo prohíbe update/delete) y la Hoja de Ingreso apunta
 * a la versión exacta del Aviso y de la Carta de Derechos que se entregaron.
 *
 * Aditiva: tabla nueva + dos columnas nullable. Backfill = la versión vigente de cada documento.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('legal_document_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('legal_document_id')->constrained('legal_documents')->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->string('title');
            $table->longText('content');
            $table->char('content_hash', 64); // SHA-256 del cuerpo: reconciliar impreso ↔ aceptado
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();
            $table->unique(['legal_document_id', 'version']);
        });

        Schema::table('admission_records', function (Blueprint $table) {
            $table->foreignId('privacy_notice_version_id')->nullable()->after('privacy_notice_given')
                ->constrained('legal_document_versions')->restrictOnDelete();
            $table->foreignId('rights_card_version_id')->nullable()->after('rights_card_given')
                ->constrained('legal_document_versions')->restrictOnDelete();
        });

        foreach (DB::table('legal_documents')->get() as $doc) {
            DB::table('legal_document_versions')->insert([
                'legal_document_id' => $doc->id,
                'version' => $doc->version,
                'title' => $doc->title,
                'content' => $doc->content,
                'content_hash' => hash('sha256', $doc->content),
                'created_at' => $doc->updated_at ?? now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('admission_records', function (Blueprint $table) {
            $table->dropConstrainedForeignId('privacy_notice_version_id');
            $table->dropConstrainedForeignId('rights_card_version_id');
        });
        Schema::dropIfExists('legal_document_versions');
    }
};
