<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * FACTOR DE PRECIO DE VENTA («factor X» del documento de la clínica): al
 * capturar el precio unitario de compra, el sistema propone el precio de venta.
 *
 * Dónde vive el factor y POR QUÉ ahí:
 *
 *   1. `product_categories.price_factor` — el nivel NORMAL. La clínica no
 *      negocia producto por producto: negocia por familia (medicamento se marca
 *      distinto que material de curación). Es una columna del catálogo, o sea
 *      editable desde Catálogos por quien administra, sin programador.
 *   2. `materials.price_factor` — la EXCEPCIÓN. Un implante con convenio propio
 *      no puede obligar a partir la categoría en dos.
 *   3. `Setting('precio_venta_factor')` — el piso. Un producto sin clasificar
 *      sigue teniendo precio de venta; sin este escalón, el producto que más
 *      prisa lleva es el que se queda sin precio.
 *
 * `materials.sale_price` es la SOBRESCRITURA A MANO. NULL significa
 * «calculado»: el precio sigue al costo y al factor solos. Con valor significa
 * «lo puso una persona» y el cálculo ya no lo pisa — que es justo lo que pide el
 * documento («debe poder sobrescribirse»). Guardar el número calculado en la
 * columna habría hecho lo contrario: cada cambio de costo dejaría un precio
 * viejo sin que nadie se entere de que está viejo.
 *
 * Aditiva y neutra: todo nace NULL, ningún producto existente cambia de precio.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_categories', function (Blueprint $table) {
            if (! Schema::hasColumn('product_categories', 'price_factor')) {
                // 6,3 admite desde 0.001 hasta 999.999: un margen de 1.40 y un
                // multiplicador agresivo de 3.5 caben igual, sin redondear el
                // tercer decimal que sí usan los convenios.
                $table->decimal('price_factor', 6, 3)->nullable()->after('is_medication');
            }
        });

        Schema::table('materials', function (Blueprint $table) {
            if (! Schema::hasColumn('materials', 'price_factor')) {
                $table->decimal('price_factor', 6, 3)->nullable()->after('cost');
            }
            if (! Schema::hasColumn('materials', 'sale_price')) {
                $table->decimal('sale_price', 10, 2)->nullable()->after('price_factor');
            }
        });
    }

    public function down(): void
    {
        Schema::table('materials', function (Blueprint $table) {
            $presentes = array_values(array_filter(
                ['price_factor', 'sale_price'],
                fn (string $c) => Schema::hasColumn('materials', $c),
            ));
            if ($presentes !== []) {
                $table->dropColumn($presentes);
            }
        });

        Schema::table('product_categories', function (Blueprint $table) {
            if (Schema::hasColumn('product_categories', 'price_factor')) {
                $table->dropColumn('price_factor');
            }
        });
    }
};
