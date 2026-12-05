<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * MÓDULO DE PERSONAL — expediente laboral, horarios e incidencias.
 *
 * Lo exige la ley antes que el negocio: el art. 132 de la LFT reformado (DOF
 * 3-mar-2026, armonizada abr-2026) obliga al REGISTRO ELECTRÓNICO DE JORNADA
 * —hora de inicio y de fin— entregable a la autoridad cuando lo pida. La clínica
 * tiene personal REAL: quirófano, enfermería, CEYE, recepción e intendencia. Ese
 * registro no se sostiene en una libreta.
 *
 * ── Por qué `employees` es entidad propia y no columnas en `users` ──────────────
 * Hay empleados SIN login (intendencia, camillería, circulante) y usuarios SIN
 * relación laboral (médicos externos, dependencias). Meter lo laboral en `users`
 * obligaría a inventar cuentas que nadie usa y a marcar como empleados a quienes no
 * lo son. `employees.user_id` nullable+UNIQUE resuelve los dos mundos.
 *
 * ── Sin salario en v1 ──────────────────────────────────────────────────────────
 * La nómina queda fuera de alcance. El modelo deja el hueco: cuando se decida, la
 * columna llega en una migración aditiva sin mover nada de lo de aquí.
 *
 * ⚠️ NSS/CURP/RFC son DATOS PERSONALES: mismo cuidado que la PHI del expediente.
 * No van a logs ni a seeders demo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employees', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            // Un usuario del sistema es, a lo sumo, UN empleado.
            $table->foreignId('user_id')->nullable()->unique()->constrained('users')->nullOnDelete();

            $table->string('nombre', 120);
            $table->string('puesto', 80);
            // PIN del kiosco: 4 dígitos, propio del empleado. NO se reusa el PIN de
            // cobro de la casa: hay empleados sin cuenta, y identificar a quien COBRA
            // y a quien CHECA son cosas distintas que no deben quedar atadas.
            $table->string('pin', 4)->nullable()->unique();

            $table->string('nss', 11)->nullable();
            $table->string('curp', 18)->nullable();
            $table->string('rfc', 13)->nullable();

            $table->date('fecha_ingreso');
            // Baja LÓGICA: el expediente NO se borra. El historial de asistencia es
            // prueba de jornada y tiene que sobrevivir a la salida de la persona.
            $table->date('fecha_baja')->nullable();
            $table->string('motivo_baja', 160)->nullable();
            // Se guarda para la prohibición de horas extra a menores de 18 (art. 175 LFT).
            $table->date('fecha_nacimiento')->nullable();

            $table->boolean('activo')->default(true);
            $table->text('notas')->nullable();
            $table->timestamps();

            $table->index(['branch_id', 'activo']);
        });

        // ── Horarios ────────────────────────────────────────────────────────────
        Schema::create('schedule_templates', function (Blueprint $table) {
            $table->id();
            $table->string('nombre', 80);
            // null = plantilla global, reutilizable en cualquier unidad.
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->boolean('activo')->default(true);
            $table->timestamps();
        });

        Schema::create('schedule_template_days', function (Blueprint $table) {
            $table->id();
            $table->foreignId('template_id')->constrained('schedule_templates')->cascadeOnDelete();
            // 0 = domingo … 6 = sábado (mismo criterio que Carbon::dayOfWeek).
            $table->unsignedTinyInteger('weekday');
            $table->time('entrada');
            $table->time('salida');
            $table->unsignedSmallInteger('descanso_min')->default(0);
            $table->timestamps();

            $table->unique(['template_id', 'weekday']);
        });

        /**
         * Asignación CON VIGENCIA: cambiar de horario no pisa el anterior, abre uno
         * nuevo. Sin historial, recalcular un mes pasado usaría el horario de hoy y
         * el reporte a la autoridad mentiría.
         */
        Schema::create('employee_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->foreignId('template_id')->constrained('schedule_templates')->restrictOnDelete();
            $table->date('vigente_desde');
            $table->date('vigente_hasta')->nullable(); // null = vigente
            $table->timestamps();

            $table->index(['employee_id', 'vigente_desde']);
        });

        // ── Incidencias ─────────────────────────────────────────────────────────
        Schema::create('incidence_types', function (Blueprint $table) {
            $table->id();
            $table->string('nombre', 60)->unique();
            // Pagada: cuenta como jornada para efectos del registro, aunque no se labore.
            $table->boolean('pagada')->default(true);
            $table->boolean('activo')->default(true);
            $table->timestamps();
        });

        Schema::create('incidences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->foreignId('type_id')->constrained('incidence_types')->restrictOnDelete();
            $table->date('desde');
            $table->date('hasta');
            $table->string('folio', 40)->nullable();   // p. ej. folio de incapacidad IMSS
            $table->string('notas', 200)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['employee_id', 'desde', 'hasta']);
        });
    }

    public function down(): void
    {
        // Orden inverso de dependencias. En SQLite la FK se suelta ANTES que la
        // tabla apuntada para que la reconstrucción no reviente (misma lección de
        // `2026_08_28_140000_add_parent_id_to_emisores_table`).
        Schema::dropIfExists('incidences');
        Schema::dropIfExists('incidence_types');
        Schema::dropIfExists('employee_schedules');
        Schema::dropIfExists('schedule_template_days');
        Schema::dropIfExists('schedule_templates');
        Schema::dropIfExists('employees');
    }
};
