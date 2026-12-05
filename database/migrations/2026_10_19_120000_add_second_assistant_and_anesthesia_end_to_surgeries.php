<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Correcciones del 19-oct-2026 (recorrido con el personal):
 *  - «Solo se puede agregar un ayudante; hay casos en que son dos» → 2º ayudante en la cirugía
 *    (la nota quirúrgica ya lo tenía: `surgical_notes.second_assistant_surgeon_id`).
 *  - El formato trans-operatorio pide TÉRMINO DE ANESTESIA y no había dónde guardarlo: el impreso
 *    lo dejaba siempre en blanco.
 * Aditiva: dos columnas nullable.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('surgeries', function (Blueprint $table) {
            if (! Schema::hasColumn('surgeries', 'second_assistant_surgeon_id')) {
                $table->foreignId('second_assistant_surgeon_id')->nullable()->after('assistant_surgeon_id')
                    ->constrained('surgeons')->nullOnDelete();
            }
            if (! Schema::hasColumn('surgeries', 'anesthesia_end')) {
                $table->dateTime('anesthesia_end')->nullable()->after('closure_at');
            }
        });
    }

    public function down(): void
    {
        Schema::table('surgeries', function (Blueprint $table) {
            if (Schema::hasColumn('surgeries', 'second_assistant_surgeon_id')) {
                $table->dropConstrainedForeignId('second_assistant_surgeon_id');
            }
            if (Schema::hasColumn('surgeries', 'anesthesia_end')) {
                $table->dropColumn('anesthesia_end');
            }
        });
    }
};
