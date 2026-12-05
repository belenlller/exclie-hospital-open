<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Con qué certificado se firmó la CANCELACIÓN de un documento (revisión de seguridad 2026-11-25,
 * firma H13). La cancelación se firma con la e.firma de quien cancela, pero no quedaba cuál: sin
 * eso nadie podía comprobar esa firma. Solo AGREGA una columna nullable; las cancelaciones
 * anteriores quedan sin dato (no se inventa).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('issued_documents') || Schema::hasColumn('issued_documents', 'cancellation_certificate_id')) {
            return;
        }
        Schema::table('issued_documents', function (Blueprint $t) {
            $t->foreignId('cancellation_certificate_id')->nullable()->constrained('signing_certificates')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('issued_documents') || ! Schema::hasColumn('issued_documents', 'cancellation_certificate_id')) {
            return;
        }
        Schema::table('issued_documents', function (Blueprint $t) {
            $t->dropConstrainedForeignId('cancellation_certificate_id');
        });
    }
};
