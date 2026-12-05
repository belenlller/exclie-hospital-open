<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * INTENTOS DEL SEGUNDO FACTOR, POR ENLACE (revisión de seguridad 2026-11-23, M6). Solo aditiva.
 *
 * El portal de resultados contaba los intentos fallidos de la fecha de nacimiento en la SESIÓN, y
 * volver a abrir el enlace la reiniciaba en cero: con el enlace en la mano, cinco intentos cada
 * vez, sin fin. El contador pasa al propio enlace (`result_tokens`), donde reabrirlo no lo toca.
 *
 * Agrega una columna con valor por omisión; no borra ni renombra nada. Idempotente.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('result_tokens', 'failed_attempts')) {
            return;
        }

        Schema::table('result_tokens', function (Blueprint $table) {
            $table->unsignedTinyInteger('failed_attempts')->default(0)->after('used_at');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('result_tokens', 'failed_attempts')) {
            Schema::table('result_tokens', function (Blueprint $table) {
                $table->dropColumn('failed_attempts');
            });
        }
    }
};
