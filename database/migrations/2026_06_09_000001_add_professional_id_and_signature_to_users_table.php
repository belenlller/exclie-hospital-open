<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Migración ADITIVA: cédula profesional y firma digital del médico que interpreta.
 *
 * En el legacy la firma vive en Usuarios.FIRMA (imagen en public/imagenes/Firmasdigitales/<id>/)
 * y el PDF de interpretación la estampa junto al nombre del médico. Este sistema replica eso en `users`
 * (el firmante es el usuario radiólogo/médico, no el médico tratante de `doctors`, que ya tiene
 * su propia `professional_id` desde 2026_06_03_000008).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Cédula profesional del médico (se imprime bajo su nombre en el PDF de resultados).
            $table->string('professional_id', 50)->nullable()->after('pin');
            // Ruta (disco 'public') de la imagen de la firma autógrafa digitalizada.
            $table->string('signature_path')->nullable()->after('professional_id');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['professional_id', 'signature_path']);
        });
    }
};
