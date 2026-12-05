<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * La cita de consulta externa nombra su SERVICIO.
 *
 * En este hospital la «agenda estándar» no es un `Agenda.vue` radiológico: es la
 * CONSULTA EXTERNA (`appointments` por consultorio). Hasta hoy la cita solo tenía
 * `appointment_type_id` (Primera vez / Subsecuente…) y el servicio cobrable se
 * ADIVINABA por nombre al pasar a consulta:
 *
 *     StudyType::where('name', 'Consulta externa primera vez')…   ← frágil
 *
 * Con `study_type_id` la recepcionista elige el servicio del catálogo al agendar,
 * el servidor verifica que sea de CONSULTORIO (`is_qx = false`) y el episodio nace
 * con el servicio correcto: precio, insumos y cobro dejan de depender de un rótulo.
 * Nullable: las citas existentes siguen cayendo al camino por nombre.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('appointments', function (Blueprint $table) {
            // Catálogo en uso: nunca en cascada — un servicio agendado no se borra.
            $table->foreignId('study_type_id')->nullable()->after('appointment_type_id')
                ->constrained('study_types')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('appointments', function (Blueprint $table) {
            if (! Schema::hasColumn('appointments', 'study_type_id')) {
                return;
            }
            // La FK se suelta ANTES que la columna: en SQLite, un `drop column`
            // a secas revienta con «unknown column in foreign key definition»
            // (la restricción sigue apuntando a la columna que se va).
            // `dropConstrainedForeignId` emite dropForeign y luego dropColumn.
            $table->dropConstrainedForeignId('study_type_id');
        });
    }
};
