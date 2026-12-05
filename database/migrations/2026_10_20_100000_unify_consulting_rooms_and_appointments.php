<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * UNA SOLA cita de consultorio para los dos módulos que la usan (sync con el HIS base 2026-10-20).
 *
 * Este hospital ya tenía `consulting_rooms` / `appointments` desde la CONSULTA EXTERNA
 * (`2026_08_07_600000_create_outpatient_tables`: ciclo completo de la cita, llegada, espera y
 * conversión a episodio). El HIS base agregó el 19-oct las AGENDAS DE CONSULTORIO
 * (`2026_10_19_130000_create_consulting_rooms_and_appointments`) con las MISMAS tablas pero
 * otra forma: unidad, médico del padrón (`doctors`), contacto sin expediente e intervalo
 * `starts_at`/`ends_at`. Esa migración se salta las tablas que ya existen (`hasTable`), así
 * que aquí se agrega lo que le falta a la tabla de este hospital para que ambos módulos
 * lean y escriban la misma cita (y los choques de agenda vean las dos).
 *
 * ADITIVA e idempotente: columnas nuevas nullable con guardas. Lo único que no es una
 * columna nueva es RELAJAR a NULL `patient_id` y `appointment_type_id` (la cita de Agendas
 * puede apartar horario con solo un nombre de contacto y sin tipo de cita): no borra ni
 * reescribe nada. El relleno de `starts_at`/`ends_at` sale de `scheduled_at`+`duration_min`.
 * El modelo `Appointment` mantiene ambos pares sincronizados de aquí en adelante.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('consulting_rooms') || ! Schema::hasTable('appointments')) {
            return;
        }

        $this->roomColumns();
        $this->appointmentColumns();
        $this->relaxRequiredColumns();
        $this->backfill();
    }

    private function roomColumns(): void
    {
        if (! Schema::hasColumn('consulting_rooms', 'branch_id')) {
            Schema::table('consulting_rooms', function (Blueprint $table) {
                $table->foreignId('branch_id')->nullable()->after('id')->constrained('branches')->restrictOnDelete();
            });
        }
        foreach ([
            'code' => fn (Blueprint $t) => $t->string('code', 20)->nullable(),
            'color' => fn (Blueprint $t) => $t->string('color', 9)->nullable(),
            'notes' => fn (Blueprint $t) => $t->string('notes')->nullable(),
            'retired_at' => fn (Blueprint $t) => $t->timestamp('retired_at')->nullable(),
        ] as $column => $define) {
            if (! Schema::hasColumn('consulting_rooms', $column)) {
                Schema::table('consulting_rooms', $define);
            }
        }
    }

    private function appointmentColumns(): void
    {
        if (! Schema::hasColumn('appointments', 'branch_id')) {
            Schema::table('appointments', function (Blueprint $table) {
                $table->foreignId('branch_id')->nullable()->after('id')->constrained('branches')->restrictOnDelete();
            });
        }
        if (! Schema::hasColumn('appointments', 'doctor_id')) {
            Schema::table('appointments', function (Blueprint $table) {
                $table->foreignId('doctor_id')->nullable()->after('consulting_room_id')->constrained('doctors')->restrictOnDelete();
            });
        }
        foreach ([
            'contact_name' => fn (Blueprint $t) => $t->string('contact_name', 160)->nullable(),
            'contact_phone' => fn (Blueprint $t) => $t->string('contact_phone', 30)->nullable(),
            'starts_at' => fn (Blueprint $t) => $t->dateTime('starts_at')->nullable(),
            'ends_at' => fn (Blueprint $t) => $t->dateTime('ends_at')->nullable(),
            'cancellation_reason' => fn (Blueprint $t) => $t->string('cancellation_reason', 255)->nullable(),
            'notes' => fn (Blueprint $t) => $t->text('notes')->nullable(),
        ] as $column => $define) {
            if (! Schema::hasColumn('appointments', $column)) {
                Schema::table('appointments', $define);
            }
        }

        foreach ([
            'appointments_consulting_room_id_starts_at_index' => ['consulting_room_id', 'starts_at'],
            'appointments_doctor_id_starts_at_index' => ['doctor_id', 'starts_at'],
            'appointments_starts_at_index' => ['starts_at'],
        ] as $name => $columns) {
            if (! Schema::hasIndex('appointments', $name)) {
                Schema::table('appointments', fn (Blueprint $t) => $t->index($columns, $name));
            }
        }
    }

    private function relaxRequiredColumns(): void
    {
        Schema::table('appointments', function (Blueprint $table) {
            $table->unsignedBigInteger('patient_id')->nullable()->change();
            $table->unsignedBigInteger('appointment_type_id')->nullable()->change();
        });
    }

    private function backfill(): void
    {
        DB::table('appointments')->whereNull('starts_at')->orderBy('id')
            ->each(function ($a) {
                $start = \Carbon\Carbon::parse($a->scheduled_at);
                DB::table('appointments')->where('id', $a->id)->update([
                    'starts_at' => $start,
                    'ends_at' => (clone $start)->addMinutes((int) ($a->duration_min ?: 30)),
                ]);
            });

        // Unidad: solo si no hay ambigüedad (una sola unidad que no sea de demostración),
        // mismo criterio que `2026_09_04_130000_assign_clinic_unit_to_users_without_one`.
        $reales = DB::table('branches')->where('name', 'not like', '%*@')->pluck('id');
        if ($reales->count() === 1) {
            DB::table('consulting_rooms')->whereNull('branch_id')->update(['branch_id' => $reales->first()]);
        }
        DB::table('appointments')->whereNull('branch_id')->orderBy('id')
            ->each(function ($a) {
                $branch = DB::table('consulting_rooms')->where('id', $a->consulting_room_id)->value('branch_id');
                if ($branch) {
                    DB::table('appointments')->where('id', $a->id)->update(['branch_id' => $branch]);
                }
            });
    }

    /**
     * No se revierte: las columnas pueden traer citas de Agendas que solo existen en ellas, y
     * volver `patient_id` a NOT NULL fallaría con cualquier cita de contacto.
     */
    public function down(): void {}
};
