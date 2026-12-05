<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ASISTENCIA — checadas crudas y el día derivado de ellas.
 *
 * ── La verdad de la asistencia son los EVENTOS ─────────────────────────────────
 * Mismo espíritu que «la verdad del cobro son los pagos» de la casa:
 * `attendance_events` es append-only y `attendance_days` se RECALCULA siempre desde
 * ellos. Corregir una checada nunca edita un evento: inserta uno `manual` con motivo
 * y deja AuditLog. Eso es justo lo que hace defendible el registro ante una
 * inspección — un renglón que se puede editar sin rastro no prueba nada.
 *
 * ── Por qué una tabla cruda con adaptadores encima ─────────────────────────────
 * El checador físico de la clínica todavía no se compra. Con los eventos crudos como
 * único punto de entrada, el kiosco web de hoy y el aparato de mañana escriben en el
 * mismo lugar: cambiar de hardware no obliga a rehacer el módulo.
 *
 *   kiosk  → tablet en el mostrador, el empleado teclea su PIN (ya cumple el art. 132)
 *   adms   → ZKTeco y similares empujan las checadas por HTTP (protocolo iclock)
 *   csv    → import de cualquier aparato que exporte algo
 *   manual → olvidos y fallas, siempre con motivo
 *
 * `event_uid` único hace la ingesta IDEMPOTENTE: los equipos ADMS reenvían lo ya
 * enviado cuando pierden la respuesta, y un CSV se vuelve a importar sin duplicar.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_devices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->string('nombre', 80);
            $table->string('tipo', 10);              // kiosk | adms | csv | manual
            $table->string('serial', 64)->nullable()->unique(); // SN del aparato (ADMS)
            $table->boolean('activo')->default(true);
            $table->dateTime('last_seen_at')->nullable();
            $table->timestamps();
        });

        /**
         * Mapeo empleado ↔ identificador DENTRO del aparato.
         *
         * ⚠️ Aquí NO se guarda biometría. La plantilla de huella/rostro vive en el
         * equipo; el sistema solo conoce el número con el que el aparato la nombra.
         * Guardar biometría propia la convierte en dato personal SENSIBLE (LFPDPPP)
         * y arrastra aviso de privacidad específico: no vale la pena.
         */
        Schema::create('employee_device_credentials', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->foreignId('device_id')->constrained('attendance_devices')->cascadeOnDelete();
            $table->string('external_id', 32);
            $table->timestamps();

            $table->unique(['device_id', 'external_id']);
        });

        Schema::create('attendance_events', function (Blueprint $table) {
            $table->id();
            // Nullable A PROPÓSITO: si el aparato manda un id que aún no está mapeado,
            // el evento NO se tira — queda huérfano y se adopta al crear la credencial.
            // Perder una checada es perder prueba de jornada.
            $table->foreignId('employee_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->foreignId('device_id')->nullable()->constrained('attendance_devices')->nullOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();

            $table->dateTime('occurred_at');
            $table->string('direction', 8)->default('unknown'); // in | out | unknown
            $table->string('source', 8);                        // kiosk | adms | csv | manual
            $table->string('event_uid', 120)->unique();
            $table->string('external_id', 32)->nullable();      // id crudo del aparato
            $table->string('motivo', 160)->nullable();          // obligatorio en manual
            $table->json('raw')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['employee_id', 'occurred_at']);
            $table->index(['branch_id', 'occurred_at']);
        });

        /**
         * DERIVADA. Se puede borrar entera y reconstruir desde los eventos; por eso
         * `calculated_at` y por eso nada escribe aquí a mano.
         */
        Schema::create('attendance_days', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->date('fecha');

            $table->dateTime('entrada')->nullable();
            $table->dateTime('salida')->nullable();
            $table->integer('minutos_trabajados')->default(0);
            $table->integer('minutos_extra')->default(0);
            $table->unsignedSmallInteger('retardo_min')->default(0);
            // ok | retardo | falta | incompleto | incidencia | descanso
            $table->string('status', 12)->default('ok');
            $table->foreignId('incidence_id')->nullable()->constrained('incidences')->nullOnDelete();
            $table->dateTime('calculated_at')->nullable();
            $table->timestamps();

            $table->unique(['employee_id', 'fecha']);
            $table->index(['branch_id', 'fecha']);
        });
    }

    public function down(): void
    {
        // Orden inverso de dependencias (SQLite reconstruye tablas al soltar FKs).
        Schema::dropIfExists('attendance_days');
        Schema::dropIfExists('attendance_events');
        Schema::dropIfExists('employee_device_credentials');
        Schema::dropIfExists('attendance_devices');
    }
};
