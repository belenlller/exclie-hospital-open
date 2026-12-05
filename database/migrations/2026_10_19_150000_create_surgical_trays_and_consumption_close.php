<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * CHAROLAS QUIRÚRGICAS + CIERRE DEL CONSUMO (19-oct-2026).
 *
 * En CEYE no trabajan pieza por pieza: trabajan por CHAROLA (un código para todo el set).
 * Una charola lleva INSTRUMENTAL (reutilizable: vuelve a esterilizar) y CONSUMIBLES sugeridos
 * (gasas, suturas…: se cargan como renglones editables al ligarla a la cirugía).
 *
 * Ciclo: disponible → en_uso (ligada a una cirugía) → por_esterilizar (al terminar) →
 * en_esterilizacion (en una carga de autoclave) → disponible (carga conforme).
 * `study_tray.sterilization_load_id` fija con QUÉ carga se esterilizó la charola usada en ese
 * paciente: si el indicador biológico falla, se sabe a quién llamar.
 *
 * Consumo: los consumibles se descuentan AL FINAL del procedimiento («Procedimiento
 * terminado»), porque no todo lo de la charola se usa. Mientras tanto se «Guarda avance»
 * en `studies.materials_draft` (sin mover inventario ni la cuenta).
 *
 * Aditiva.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('surgical_trays')) {
            Schema::create('surgical_trays', function (Blueprint $table) {
                $table->id();
                $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
                $table->string('code', 40)->unique();
                $table->string('name', 160);
                $table->string('description', 500)->nullable();
                $table->string('status', 20)->default('disponible');
                $table->foreignId('last_sterilization_load_id')->nullable()->constrained('sterilization_loads')->nullOnDelete();
                $table->boolean('provisional')->default(false); // ejemplo del sistema, no de la clínica
                $table->boolean('active')->default(true);
                $table->timestamp('retired_at')->nullable();
                $table->timestamps();
                $table->index(['status', 'active']);
            });
        }

        if (! Schema::hasTable('surgical_tray_items')) {
            Schema::create('surgical_tray_items', function (Blueprint $table) {
                $table->id();
                $table->foreignId('surgical_tray_id')->constrained('surgical_trays')->cascadeOnDelete();
                $table->string('kind', 20); // instrumental|consumible
                $table->foreignId('material_id')->constrained('materials')->restrictOnDelete();
                $table->decimal('quantity', 8, 2)->default(1);
                $table->timestamps();
                $table->unique(['surgical_tray_id', 'material_id', 'kind']);
            });
        }

        if (! Schema::hasTable('sterilization_load_tray')) {
            Schema::create('sterilization_load_tray', function (Blueprint $table) {
                $table->id();
                $table->foreignId('sterilization_load_id')->constrained('sterilization_loads')->cascadeOnDelete();
                $table->foreignId('surgical_tray_id')->constrained('surgical_trays')->cascadeOnDelete();
                $table->timestamps();
                $table->unique(['sterilization_load_id', 'surgical_tray_id'], 'ster_load_tray_unique');
            });
        }

        if (! Schema::hasTable('study_tray')) {
            Schema::create('study_tray', function (Blueprint $table) {
                $table->id();
                $table->foreignId('study_id')->constrained('studies')->cascadeOnDelete();
                $table->foreignId('surgical_tray_id')->constrained('surgical_trays')->restrictOnDelete();
                $table->foreignId('sterilization_load_id')->nullable()->constrained('sterilization_loads')->nullOnDelete();
                $table->foreignId('added_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->unique(['study_id', 'surgical_tray_id']);
            });
        }

        Schema::table('studies', function (Blueprint $table) {
            if (! Schema::hasColumn('studies', 'materials_draft')) {
                $table->json('materials_draft')->nullable();
            }
            if (! Schema::hasColumn('studies', 'materials_closed_at')) {
                $table->timestamp('materials_closed_at')->nullable();
            }
            if (! Schema::hasColumn('studies', 'materials_closed_by')) {
                $table->foreignId('materials_closed_by')->nullable()->constrained('users')->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('studies', function (Blueprint $table) {
            if (Schema::hasColumn('studies', 'materials_closed_by')) {
                $table->dropConstrainedForeignId('materials_closed_by');
            }
            foreach (['materials_draft', 'materials_closed_at'] as $c) {
                if (Schema::hasColumn('studies', $c)) {
                    $table->dropColumn($c);
                }
            }
        });
        Schema::dropIfExists('study_tray');
        Schema::dropIfExists('sterilization_load_tray');
        Schema::dropIfExists('surgical_tray_items');
        Schema::dropIfExists('surgical_trays');
    }
};
