<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Patrón de borrado en 3 niveles para TODOS los catálogos (plan de catálogos, §2.1):
 * activo → baja/retirado (retired_at) → borrado real (si no hay referencias históricas).
 *
 * - `retired_at`: marca única y trazable de "baja" en los 10 catálogos (guarda CUÁNDO).
 * - `active`: ya existía en 8 tablas (toggle rápido); se añade a branches y modalities
 *   para que el patrón sea uniforme (baja = active:false + retired_at:now).
 */
return new class extends Migration
{
    /** Catálogos que reciben la marca de baja trazable. */
    private array $catalogs = [
        'study_types', 'payers', 'equipment', 'doctors', 'operating_rooms',
        'surgeons', 'anesthesiologists', 'nurses', 'branches', 'modalities',
    ];

    public function up(): void
    {
        foreach ($this->catalogs as $table) {
            Schema::table($table, function (Blueprint $t) use ($table) {
                if (! Schema::hasColumn($table, 'retired_at')) {
                    $t->timestamp('retired_at')->nullable()->after('updated_at');
                }
            });
        }

        // Uniformar la bandera activo/inactivo en los dos catálogos que no la tenían.
        foreach (['branches', 'modalities'] as $table) {
            if (! Schema::hasColumn($table, 'active')) {
                Schema::table($table, function (Blueprint $t) {
                    $t->boolean('active')->default(true)->after('name');
                });
            }
        }
    }

    public function down(): void
    {
        foreach ($this->catalogs as $table) {
            if (Schema::hasColumn($table, 'retired_at')) {
                Schema::table($table, fn (Blueprint $t) => $t->dropColumn('retired_at'));
            }
        }
        foreach (['branches', 'modalities'] as $table) {
            if (Schema::hasColumn($table, 'active')) {
                Schema::table($table, fn (Blueprint $t) => $t->dropColumn('active'));
            }
        }
    }
};
