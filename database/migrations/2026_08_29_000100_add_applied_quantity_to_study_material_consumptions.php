<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * La línea de consumo recuerda CUÁNTO SE DESCONTÓ DE VERDAD.
 *
 * El defecto que cierra esta columna: `MaterialConsumptionService` bajaba el
 * stock con `max(0, cantidad − delta)`. Cumplía «el almacén nunca queda
 * negativo», pero no dejaba constancia de haber recortado, y como las
 * correcciones se calculan por DELTA contra lo registrado, la devolución
 * regresaba más de lo que salió:
 *
 *   stock 5 · se captura consumo de 8 → sale 5 (se recortan 3 en silencio)
 *   se quita la línea               → devuelve 8  ← el almacén queda con 8
 *
 * `applied_quantity` es la cantidad que efectivamente se movió de
 * `material_stock`. Los deltas se calculan contra ELLA, no contra `quantity`,
 * así que una corrección devuelve exactamente lo que salió, jamás una pieza más.
 *
 * NULLABLE y SIN backfill, a propósito. Una línea vieja no dice si movió stock;
 * la única evidencia de eso es su renglón en `material_entries`, que es
 * justamente lo que consulta `backfillMissingMovements()`. Rellenar aquí con
 * `quantity` sería repetir por escrito la suposición equivocada del código
 * viejo. El servicio lee el NULL como «lo registrado» (misma conducta que
 * antes) y lo convierte en número real en cuanto vuelve a tocar esa línea.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('study_material_consumptions', function (Blueprint $table) {
            if (! Schema::hasColumn('study_material_consumptions', 'applied_quantity')) {
                $table->decimal('applied_quantity', 8, 2)->nullable()->after('quantity');
            }
        });
    }

    public function down(): void
    {
        Schema::table('study_material_consumptions', function (Blueprint $table) {
            if (Schema::hasColumn('study_material_consumptions', 'applied_quantity')) {
                $table->dropColumn('applied_quantity');
            }
        });
    }
};
