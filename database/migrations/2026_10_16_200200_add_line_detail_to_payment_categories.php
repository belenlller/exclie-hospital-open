<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * F2 · El cobro se reconstruye RENGLÓN POR RENGLÓN.
 *
 * Se amplía `payment_categories` (no se crea `payment_lines`) para que la verdad del cobro siga
 * siendo UNA tabla: reportes, CFDI y puntos ya la leen. Las columnas nuevas son nullable: un
 * renglón viejo (NULL) es un servicio al 16 %, que es exactamente lo que era.
 *
 *  · `amount` sigue siendo el importe SIN IVA ya con el descuento prorrateado.
 *  · `unit_price` × `quantity` = importe ANTES del descuento.
 *  · `iva_rate` / `tax` = la tasa del renglón y su IVA (informativo; el total del cobro manda).
 *  · `payments.tax_breakdown` = base e IVA POR TASA tal como se cobró (lo imprime el recibo).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_categories', function (Blueprint $table) {
            $table->foreignId('study_id')->nullable()->constrained('studies')->nullOnDelete();
            $table->string('kind', 20)->nullable(); // servicio | cafeteria | insumo | medicamento | cargo_hospitalario | otro
            $table->foreignId('study_charge_id')->nullable()->constrained('study_charges')->nullOnDelete();
            $table->string('description', 255)->nullable();
            $table->decimal('quantity', 10, 2)->nullable();
            $table->decimal('unit_price', 12, 2)->nullable();
            $table->decimal('iva_rate', 5, 4)->nullable();
            $table->decimal('tax', 12, 2)->nullable();
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->json('tax_breakdown')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn('tax_breakdown');
        });
        Schema::table('payment_categories', function (Blueprint $table) {
            $table->dropConstrainedForeignId('study_charge_id');
            $table->dropConstrainedForeignId('study_id');
            $table->dropColumn(['kind', 'description', 'quantity', 'unit_price', 'iva_rate', 'tax']);
        });
    }
};
