<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Liga el médico CREDENCIALIZADO (Menú → Médicos) con su cuenta del sistema (revisión de
 * seguridad 2026-11-25, firma H4).
 *
 * La cédula y la especialidad que salían en un documento firmado con e.firma las capturaba el
 * propio médico en su perfil: un médico general podía firmar una receta como psiquiatra con la
 * cédula de otro y la verificación pública la daba por auténtica. Ahora salen del expediente
 * credencializado, que administra el hospital, y para eso hace falta saber cuál es el de cada
 * cuenta.
 *
 * Solo AGREGA una columna nullable (nadie queda obligado y nada se reescribe). `nullOnDelete`:
 * dar de baja una cuenta no borra el expediente del médico. Único: una cuenta, un expediente.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('doctors') || Schema::hasColumn('doctors', 'user_id')) {
            return;
        }
        Schema::table('doctors', function (Blueprint $t) {
            $t->foreignId('user_id')->nullable()->unique()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('doctors') || ! Schema::hasColumn('doctors', 'user_id')) {
            return;
        }
        Schema::table('doctors', function (Blueprint $t) {
            $t->dropConstrainedForeignId('user_id');
        });
    }
};
