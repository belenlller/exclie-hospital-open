<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * bitácora de EMISIÓN de impresos: cada hoja membretada que sale del sistema recibe un
 * código opaco (no el id secuencial del procedimiento, que se adivina) y un QR que lo verifica.
 *
 * Append-only como `audit_log`: sin FK al paciente (la emisión debe sobrevivir a su borrado) y el
 * emisor con `nullOnDelete`. Migración ADITIVA: tabla nueva, no toca datos existentes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('printed_documents', function (Blueprint $table) {
            $table->id();
            $table->string('code', 16)->unique();
            $table->string('document_type', 120);
            $table->string('route_name', 120)->nullable();
            $table->string('path', 255)->nullable();
            $table->char('content_hash', 64);
            $table->foreignId('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('issued_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('printed_documents');
    }
};
