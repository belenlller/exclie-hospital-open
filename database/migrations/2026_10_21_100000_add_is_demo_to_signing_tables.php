<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Modo demostración de la e.firma. ADITIVA: marca el certificado de demostración y los documentos emitidos con él
 * (o en modo demo) para que el impreso y la verificación pública nunca los presenten como reales.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('signing_certificates', 'is_demo')) {
            Schema::table('signing_certificates', fn (Blueprint $table) => $table->boolean('is_demo')->default(false)->after('provider'));
        }
        if (! Schema::hasColumn('issued_documents', 'is_demo')) {
            Schema::table('issued_documents', fn (Blueprint $table) => $table->boolean('is_demo')->default(false)->after('type'));
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('issued_documents', 'is_demo')) {
            Schema::table('issued_documents', fn (Blueprint $table) => $table->dropColumn('is_demo'));
        }
        if (Schema::hasColumn('signing_certificates', 'is_demo')) {
            Schema::table('signing_certificates', fn (Blueprint $table) => $table->dropColumn('is_demo'));
        }
    }
};
