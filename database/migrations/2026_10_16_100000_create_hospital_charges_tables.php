<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * CARGOS HOSPITALARIOS (paquete de octubre de la clínica, 16-oct-2026).
 *
 * Lo que la cuenta del paciente cobra y que NO es un insumo: uso de sala de quirófano, máquina
 * de anestesia, monitoreo, recuperación, hospitalización, bultos de ropa, etc. La clínica los
 * lista en el «FORMATO DE COBRO» (sección EXTRA) y cada hoja del «CATÁLOGO DE CIRUGÍAS» dice
 * cuáles y cuántos lleva esa cirugía. Antes no tenían dónde vivir: ni son material (no salen
 * del almacén) ni son el servicio (el servicio es la cirugía completa).
 *
 *  · `hospital_charges` — el catálogo, editable en Catálogos → Cargos hospitalarios. `price` es
 *    SIN IVA; `iva_rate` vive por cargo porque la clínica todavía no define el tratamiento
 *    fiscal de estos conceptos (sus ACLARACIONES: «IVA por definir»): nace en 0.16 y se ajusta
 *    por renglón sin programador. Baja lógica con `retired_at` (borrado en 3 niveles de
 *    `CatalogController::destroyCatalog`).
 *  · `study_type_hospital_charges` — la PLANTILLA por servicio (qué cargos y cuántos), igual
 *    que `study_type_materials` es la receta de insumos. Ambas FK `restrict`: un catálogo con
 *    historia no se borra en cascada.
 *
 * Aditiva: no toca tablas existentes.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('hospital_charges')) {
            Schema::create('hospital_charges', function (Blueprint $table) {
                $table->id();
                // Longitudes explícitas: SQLite local no las valida, MySQL en prod sí (1406).
                $table->string('name', 120);
                $table->decimal('price', 10, 2)->default(0);
                $table->decimal('iva_rate', 5, 4)->default(0.16);
                $table->string('notes', 255)->nullable();
                $table->boolean('active')->default(true);
                $table->timestamp('retired_at')->nullable();
                $table->unsignedInteger('sort')->default(0);
                $table->timestamps();

                $table->index(['active', 'sort']);
            });
        }

        if (! Schema::hasTable('study_type_hospital_charges')) {
            Schema::create('study_type_hospital_charges', function (Blueprint $table) {
                $table->id();
                $table->foreignId('study_type_id')->constrained('study_types')->restrictOnDelete();
                $table->foreignId('hospital_charge_id')->constrained('hospital_charges')->restrictOnDelete();
                $table->decimal('quantity', 8, 2)->default(1);
                $table->timestamps();

                $table->unique(['study_type_id', 'hospital_charge_id'], 'st_hospital_charge_unique');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('study_type_hospital_charges');
        Schema::dropIfExists('hospital_charges');
    }
};
