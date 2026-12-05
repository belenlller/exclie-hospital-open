<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AGENDAS DE CONSULTORIO (recorrido con el personal, 19-oct-2026).
 *
 * La clínica renta consultorios (hasta 10) a médicos: unos operan y tienen consultorio, otros
 * operan sin consultorio y otros —dermatólogos— tienen consultorio y no operan. Un consultorio
 * puede compartirse entre varios médicos. Recepción necesita saber qué médico tiene cita en
 * cada consultorio y que no se encimen entre sí ni con las cirugías del mismo médico.
 *
 * La cita SOLO APARTA HORARIO (la consulta en sí la llevan en otro sistema): no crea estudio,
 * no cobra. Por eso es una tabla propia y no un `study`.
 *
 * `users.default_agenda`: cada usuario elige la agenda con la que abre «Agendas»
 * («qx», «consultorio:3», «consultorios», «todas»).
 *
 * Aditiva: tablas nuevas + dos columnas nullable/default.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('consulting_rooms')) {
            Schema::create('consulting_rooms', function (Blueprint $table) {
                $table->id();
                $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
                $table->string('name', 80);
                $table->string('code', 20)->nullable();
                $table->string('color', 9)->nullable();
                $table->unsignedInteger('sort_order')->default(0);
                $table->boolean('active')->default(true);
                $table->string('notes')->nullable();
                $table->timestamp('retired_at')->nullable(); // baja de 3 niveles (destroyCatalog)
                $table->timestamps();
                $table->unique(['branch_id', 'name']);
            });
        }

        if (! Schema::hasTable('consulting_room_doctor')) {
            Schema::create('consulting_room_doctor', function (Blueprint $table) {
                $table->id();
                $table->foreignId('consulting_room_id')->constrained('consulting_rooms')->cascadeOnDelete();
                $table->foreignId('doctor_id')->constrained('doctors')->cascadeOnDelete();
                $table->timestamps();
                $table->unique(['consulting_room_id', 'doctor_id']);
            });
        }

        if (! Schema::hasColumn('doctors', 'has_office')) {
            Schema::table('doctors', function (Blueprint $table) {
                $table->boolean('has_office')->default(false)->after('active');
            });
        }

        if (! Schema::hasTable('appointments')) {
            Schema::create('appointments', function (Blueprint $table) {
                $table->id();
                $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
                $table->foreignId('consulting_room_id')->constrained('consulting_rooms')->restrictOnDelete();
                $table->foreignId('doctor_id')->constrained('doctors')->restrictOnDelete();
                // Paciente del expediente cuando lo hay; si no, nombre y teléfono de contacto
                // (la cita solo aparta el horario: no obliga a abrir expediente).
                $table->foreignId('patient_id')->nullable()->constrained('patients')->nullOnDelete();
                $table->string('contact_name', 160)->nullable();
                $table->string('contact_phone', 30)->nullable();
                $table->string('reason', 255)->nullable();
                $table->dateTime('starts_at');
                $table->dateTime('ends_at');
                $table->string('status', 20)->default('programada'); // programada|confirmada|llego|no_asistio|cancelada
                $table->string('cancellation_reason', 255)->nullable();
                $table->text('notes')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->index(['consulting_room_id', 'starts_at']);
                $table->index(['doctor_id', 'starts_at']);
                $table->index('starts_at');
            });
        }

        if (! Schema::hasColumn('users', 'default_agenda')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('default_agenda', 40)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'default_agenda')) {
            Schema::table('users', fn (Blueprint $t) => $t->dropColumn('default_agenda'));
        }
        Schema::dropIfExists('appointments');
        if (Schema::hasColumn('doctors', 'has_office')) {
            Schema::table('doctors', fn (Blueprint $t) => $t->dropColumn('has_office'));
        }
        Schema::dropIfExists('consulting_room_doctor');
        Schema::dropIfExists('consulting_rooms');
    }
};
