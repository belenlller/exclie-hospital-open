<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * BITÁCORA BIOMÉDICA (19-oct-2026). La bitácora sigue siendo libre y abierta (texto + adjuntos);
 * en el área de biomédica se le suma un FORMATO DE INSPECCIÓN con los parámetros de las normas
 * (NOM-016-SSA3-2012 programa de mantenimiento; IEC 62353 / IEC 60601-1 seguridad eléctrica;
 * NOM-240-SSA1-2012 tecnovigilancia). Ver App\Support\Biomedical\InspectionProtocol.
 *
 * Equipo:
 *  · `operating_room_id` — en qué quirófano está (para saber qué bloquear).
 *  · `critical_for_or` — «de primera necesidad para el quirófano». Si un equipo así queda
 *    FUERA DE SERVICIO, su quirófano no admite cirugías hasta que biomédica lo libere. Uno que
 *    no lo es (p. ej. torre de endoscopia) solo avisa.
 *  · `service_status` / `out_of_service_since` / `next_maintenance_on` — los escribe la bitácora.
 *
 * Aditiva.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('equipment', function (Blueprint $table) {
            if (! Schema::hasColumn('equipment', 'operating_room_id')) {
                $table->foreignId('operating_room_id')->nullable()->constrained('operating_rooms')->nullOnDelete();
            }
            if (! Schema::hasColumn('equipment', 'critical_for_or')) {
                $table->boolean('critical_for_or')->default(false);
            }
            if (! Schema::hasColumn('equipment', 'service_status')) {
                $table->string('service_status', 20)->default('operativo'); // operativo|fuera_de_servicio
            }
            if (! Schema::hasColumn('equipment', 'out_of_service_since')) {
                $table->timestamp('out_of_service_since')->nullable();
            }
            if (! Schema::hasColumn('equipment', 'next_maintenance_on')) {
                $table->date('next_maintenance_on')->nullable();
            }
            if (! Schema::hasColumn('equipment', 'serial_number')) {
                $table->string('serial_number', 80)->nullable();
            }
        });

        Schema::table('log_areas', function (Blueprint $table) {
            if (! Schema::hasColumn('log_areas', 'kind')) {
                $table->string('kind', 20)->default('general'); // general|biomedica
            }
        });
        DB::table('log_areas')->where('name', 'like', 'Biom%')->update(['kind' => 'biomedica']);

        Schema::table('log_entries', function (Blueprint $table) {
            if (! Schema::hasColumn('log_entries', 'equipment_id')) {
                $table->foreignId('equipment_id')->nullable()->constrained('equipment')->nullOnDelete();
            }
            if (! Schema::hasColumn('log_entries', 'inspection')) {
                $table->json('inspection')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('log_entries', function (Blueprint $table) {
            if (Schema::hasColumn('log_entries', 'equipment_id')) {
                $table->dropConstrainedForeignId('equipment_id');
            }
            if (Schema::hasColumn('log_entries', 'inspection')) {
                $table->dropColumn('inspection');
            }
        });
        if (Schema::hasColumn('log_areas', 'kind')) {
            Schema::table('log_areas', fn (Blueprint $t) => $t->dropColumn('kind'));
        }
        Schema::table('equipment', function (Blueprint $table) {
            if (Schema::hasColumn('equipment', 'operating_room_id')) {
                $table->dropConstrainedForeignId('operating_room_id');
            }
            foreach (['critical_for_or', 'service_status', 'out_of_service_since', 'next_maintenance_on', 'serial_number'] as $c) {
                if (Schema::hasColumn('equipment', $c)) {
                    $table->dropColumn($c);
                }
            }
        });
    }
};
