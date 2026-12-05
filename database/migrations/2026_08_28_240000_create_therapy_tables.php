<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * TERAPIAS DE REHABILITACIÓN (especificación de la clínica, §3, decisiones de producto 2026-08-28).
 *
 * DÓNDE VIVEN Y POR QUÉ. La terapia NO es un módulo aparte ni un padrón paralelo: la
 * paciente de rehabilitación es la MISMA paciente post-quirúrgica de la clínica, así que la
 * sesión cuelga del PROCEDIMIENTO que la originó (`studies`) y se captura en una pestaña más
 * de Procedimientos. Por eso `study_id` es obligatorio: una sesión suelta, sin expediente al
 * cual pertenecer, es justo el padrón paralelo que se decidió NO construir.
 *
 * `patient_id` se guarda además del `study_id` aunque sea derivable. No es redundancia
 * decorativa: el reporte semanal cuenta PACIENTES DISTINTAS por rango, y resolverlo con un
 * join al expediente en cada corte es caro y frágil. Es el mismo criterio que ya usa
 * `followups` (2026_07_23_120000), que también lleva las dos llaves.
 *
 * `scheduled_at` es DATETIME (no date): la agenda necesita la hora. La hora se formatea en el
 * SERVIDOR — el cliente nunca reinterpreta zonas.
 *
 * `attended_at` (nullable) es lo que convierte una cita en ASISTENCIA. El reporte semanal
 * dice «cuántas pacientes asistieron», no «cuántas estaban citadas»: son dos números
 * distintos y confundirlos infla el reporte con las que faltaron.
 *
 * Guardas de `hasTable`/`hasColumn`: varias ventanas trabajan sobre este repo a la vez y una
 * migración que revienta a medias deja la base inservible.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Catálogo de tipos de terapia. Editable desde Catálogos: qué terapias da la casa es
        // dato del cliente, no código (misma regla que el resto de los catálogos).
        if (! Schema::hasTable('therapy_types')) {
            Schema::create('therapy_types', function (Blueprint $table) {
                $table->id();
                // Longitudes explícitas: SQLite local no las valida, MySQL en prod sí.
                $table->string('name', 80)->unique();
                $table->string('description', 255)->nullable();
                // Duración típica: precarga la agenda, no la restringe.
                $table->unsignedSmallInteger('default_minutes')->default(45);
                $table->unsignedInteger('sort')->default(0);
                $table->boolean('active')->default(true);
                // `retired_at` lo usa el borrado en 3 niveles de CatalogController::destroyCatalog.
                $table->timestamp('retired_at')->nullable();
                $table->timestamps();
            });
        }

        // Sesiones. La tabla hija se crea DESPUÉS del catálogo: la FK necesita a la madre.
        if (! Schema::hasTable('therapy_sessions')) {
            Schema::create('therapy_sessions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('study_id')->constrained('studies')->cascadeOnDelete();
                $table->foreignId('patient_id')->constrained('patients')->cascadeOnDelete();
                // restrict: un tipo de terapia con sesiones históricas no se borra, se da de baja.
                $table->foreignId('therapy_type_id')->constrained('therapy_types')->restrictOnDelete();
                $table->unsignedSmallInteger('session_number')->default(1);
                $table->dateTime('scheduled_at');
                $table->timestamp('attended_at')->nullable();
                $table->text('notes')->nullable();
                // Quién dio la terapia y quién capturó: NOM-004 pide autoría en la nota.
                $table->foreignId('therapist_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                // El reporte semanal barre por rango de `scheduled_at` y separa asistidas de
                // no asistidas: el índice compuesto sirve exactamente a esa consulta.
                $table->index(['scheduled_at', 'attended_at']);
                $table->index(['study_id', 'scheduled_at']);
            });
        }
    }

    public function down(): void
    {
        // La hija primero: `therapy_sessions` tiene la FK hacia `therapy_types`.
        Schema::dropIfExists('therapy_sessions');
        Schema::dropIfExists('therapy_types');
    }
};
