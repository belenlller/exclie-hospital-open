<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M1 · Cada servicio sabe a qué agenda va (paquete 22-ago-2026).
 *
 * `study_types.is_qx` separa el catálogo en dos: lo que se programa en QUIRÓFANO
 * (AgendaQX → `surgeries` + `operating_rooms`) y lo que se agenda en CONSULTORIO
 * (Consulta Externa → `appointments` + `consulting_rooms`). La separación se
 * sostiene en el servidor: no basta con filtrar el <select> de la pantalla.
 *
 * BACKFILL POR EVIDENCIA, no por lista escrita a mano:
 *   (a) el servicio YA tiene cirugías programadas (`surgeries` → `studies` →
 *       `study_study_type`), o
 *   (b) el servicio pertenece a una modalidad QUIRÚRGICA. En este hospital la única
 *       modalidad quirúrgica real es `QX` / «Cirugía» (la crea SurgicalCatalogSeeder):
 *       Hemodinamia, Maternidad y Rehabilitación son departamentos con sus propios
 *       recursos (equipos y camas), no quirófanos del modelo `operating_rooms`.
 *       Se compara por código Y por nombre para sobrevivir al white-label.
 *
 * Lo que quede mal clasificado se corrige a mano desde Catálogos → Servicios
 * (columna «Agenda» + casilla «Es QX»): por eso la columna es dato, no código.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('study_types', function (Blueprint $table) {
            $table->boolean('is_qx')->default(false)->after('is_interpretable');
            // El filtro de las dos agendas es siempre (is_qx, active).
            $table->index(['is_qx', 'active'], 'study_types_is_qx_active_index');
        });

        $ids = collect();

        // (a) Evidencia dura: servicios con cirugías ya programadas.
        if (Schema::hasTable('surgeries') && Schema::hasTable('study_study_type')) {
            $ids = $ids->merge(
                DB::table('surgeries')
                    ->join('study_study_type', 'study_study_type.study_id', '=', 'surgeries.study_id')
                    ->whereNotNull('surgeries.study_id')
                    ->distinct()
                    ->pluck('study_study_type.study_type_id')
            );
        }

        // (b) Pertenencia a modalidad quirúrgica.
        if (Schema::hasTable('modalities')) {
            $ids = $ids->merge(
                DB::table('study_types')
                    ->join('modalities', 'modalities.id', '=', 'study_types.modality_id')
                    ->where(function ($q) {
                        $q->where('modalities.code', 'QX')
                            ->orWhere('modalities.name', 'like', 'Cirug%');
                    })
                    ->pluck('study_types.id')
            );
        }

        $ids = $ids->filter()->unique()->values();

        if ($ids->isNotEmpty()) {
            // En trozos: el catálogo de un hospital grande no cabe en un solo IN().
            foreach ($ids->chunk(500) as $chunk) {
                DB::table('study_types')->whereIn('id', $chunk->all())->update(['is_qx' => true]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('study_types', function (Blueprint $table) {
            // El índice se suelta ANTES que la columna (si no, MySQL se queja y
            // SQLite reconstruye la tabla con un índice huérfano).
            if (Schema::hasIndex('study_types', 'study_types_is_qx_active_index')) {
                $table->dropIndex('study_types_is_qx_active_index');
            }
            if (Schema::hasColumn('study_types', 'is_qx')) {
                $table->dropColumn('is_qx');
            }
        });
    }
};
