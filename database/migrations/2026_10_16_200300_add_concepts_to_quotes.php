<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * F2 · Cotización con MEDICAMENTOS (sin IVA) y CARGOS HOSPITALARIOS como conceptos propios.
 *
 *  · `medications_total` / `hospital_charges_total`: default 0, así una cotización vieja se
 *    sigue leyendo igual.
 *  · `supplies_cost`: costo POR USO de la receta (costeo/margen interno). Desde F2
 *    `supplies_total` es PRECIO AL PACIENTE; antes era este costo.
 *  · `tax_breakdown`: base e IVA por tasa. NULL = cotización anterior a F2 (IVA único).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quotes', function (Blueprint $table) {
            $table->decimal('medications_total', 12, 2)->default(0);
            $table->decimal('hospital_charges_total', 12, 2)->default(0);
            $table->decimal('supplies_cost', 12, 2)->nullable();
            $table->json('tax_breakdown')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('quotes', function (Blueprint $table) {
            $table->dropColumn(['medications_total', 'hospital_charges_total', 'supplies_cost', 'tax_breakdown']);
        });
    }
};
