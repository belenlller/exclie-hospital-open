<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Liga el personal quirúrgico con el médico CREDENCIALIZADO.
 *
 * La clínica lleva dos padrones de médicos que no se hablan:
 *  · `doctors`  — Menú → Médicos: expediente credencializado (cédula de especialidad, consejo,
 *                 vigencia de certificación, documentos en PDF, datos fiscales y bancarios).
 *  · `surgeons` / `anesthesiologists` — el equipo que AgendaQX asigna a una cirugía.
 * En la clínica el cirujano de la agenda y el único médico credencializado eran **personas
 * distintas**, así que ninguna cirugía podía enseñar la cédula de quien la realizó.
 *
 * Esta columna NO fusiona los padrones ni obliga a nadie: es nullable, y el catálogo quirúrgico
 * sigue funcionando solo (tiene su propio `professional_id` y su firma). Lo que habilita es que
 * quien SÍ esté credencializado quede apuntado a su expediente, para que la vigencia de la
 * certificación se pueda exigir donde importa: al programar y al firmar.
 */
return new class extends Migration
{
    private const TABLAS = ['surgeons', 'anesthesiologists', 'nurses'];

    public function up(): void
    {
        foreach (self::TABLAS as $tabla) {
            if (! Schema::hasTable($tabla) || Schema::hasColumn($tabla, 'doctor_id')) {
                continue;
            }
            Schema::table($tabla, function (Blueprint $t) {
                // nullOnDelete: dar de baja un expediente credencializado no borra al miembro
                // del equipo quirúrgico ni rompe las cirugías históricas que lo referencian.
                $t->foreignId('doctor_id')->nullable()->after('user_id')
                    ->constrained('doctors')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLAS as $tabla) {
            if (! Schema::hasTable($tabla) || ! Schema::hasColumn($tabla, 'doctor_id')) {
                continue;
            }
            Schema::table($tabla, function (Blueprint $t) {
                $t->dropConstrainedForeignId('doctor_id');
            });
        }
    }
};
