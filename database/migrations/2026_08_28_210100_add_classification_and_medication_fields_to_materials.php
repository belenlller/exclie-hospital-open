<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Clasificación, código de barras y campos de medicamento en el catálogo de
 * materiales.
 *
 * Migración ADITIVA con longitudes explícitas (SQLite local no valida
 * longitudes, MySQL en producción sí). Nada se backfillea aquí: el catálogo de
 * Esta variante conserva lo que ya tenía y se clasifica desde la pantalla — los datos
 * de otro cliente NO se copian, solo la estructura.
 *
 * Los campos clínicos son nullable a propósito: solo aplican cuando la
 * categoría del producto es de medicamento (`product_categories.is_medication`)
 * y aun entonces lo que no conste en el empaque queda NULO, nunca adivinado.
 *
 * `barcode` es lo que hace útil al lector de códigos: la pistola teclea el
 * código en el buscador de siempre y el producto aparece. Sin columna que
 * comparar, el lector es un teclado que no encuentra nada.
 */
return new class extends Migration
{
    /** Columnas simples (sin FK ni índice) que agrega esta migración. */
    private const COLUMNAS = [
        'sanitary_reg', 'manufacturer_ref', 'is_sterile',
        'generic_name', 'brand_name', 'pharmaceutical_form',
        'concentration', 'administration_route',
        'cofepris_fraction', 'is_high_risk', 'expiry_date',
    ];

    public function up(): void
    {
        Schema::table('materials', function (Blueprint $table) {
            // ── Clasificación (todos los productos) ──
            if (! Schema::hasColumn('materials', 'product_category_id')) {
                $table->foreignId('product_category_id')->nullable()
                    ->constrained('product_categories')->restrictOnDelete()->after('name');
            }
            if (! Schema::hasColumn('materials', 'product_subcategory_id')) {
                $table->foreignId('product_subcategory_id')->nullable()
                    ->constrained('product_subcategories')->restrictOnDelete()->after('product_category_id');
            }

            // ── Identificación en el mostrador y ante la autoridad ──
            if (! Schema::hasColumn('materials', 'barcode')) {
                $table->string('barcode', 64)->nullable()->after('presentation');
                $table->index('barcode');
            }
            if (! Schema::hasColumn('materials', 'sanitary_reg')) {
                $table->string('sanitary_reg', 40)->nullable()->after('barcode');
            }
            if (! Schema::hasColumn('materials', 'manufacturer_ref')) {
                $table->string('manufacturer_ref', 60)->nullable()->after('sanitary_reg');
            }
            if (! Schema::hasColumn('materials', 'is_sterile')) {
                $table->boolean('is_sterile')->nullable()->after('manufacturer_ref');
            }

            // ── Solo medicamentos (estructura de receta) ──
            if (! Schema::hasColumn('materials', 'generic_name')) {
                $table->string('generic_name', 160)->nullable()->after('is_sterile'); // denominación genérica (DCI)
            }
            if (! Schema::hasColumn('materials', 'brand_name')) {
                $table->string('brand_name', 120)->nullable()->after('generic_name'); // denominación distintiva
            }
            if (! Schema::hasColumn('materials', 'pharmaceutical_form')) {
                $table->string('pharmaceutical_form', 80)->nullable()->after('brand_name');
            }
            if (! Schema::hasColumn('materials', 'concentration')) {
                $table->string('concentration', 80)->nullable()->after('pharmaceutical_form');
            }
            if (! Schema::hasColumn('materials', 'administration_route')) {
                $table->string('administration_route', 60)->nullable()->after('concentration');
            }
            // Fracción del art. 226 LGS (1–6). Entero y no ENUM de BD: la lista es
            // de ley, pero un ENUM de MySQL obliga a migración por cualquier ajuste
            // de etiqueta. Las reglas viven en App\Enums\CofeprisFraction.
            if (! Schema::hasColumn('materials', 'cofepris_fraction')) {
                $table->unsignedTinyInteger('cofepris_fraction')->nullable()->after('administration_route');
            }
            if (! Schema::hasColumn('materials', 'is_high_risk')) {
                $table->boolean('is_high_risk')->default(false)->after('cofepris_fraction');
            }
            // Caducidad FASE 1: una fecha por producto, la que sirve para el semáforo
            // y el widget. La fase 2 (por lote) ya vive en material_lots.
            if (! Schema::hasColumn('materials', 'expiry_date')) {
                $table->date('expiry_date')->nullable()->after('is_high_risk');
            }
        });
    }

    public function down(): void
    {
        // Orden obligado: primero las llaves foráneas y el índice, después las
        // columnas. Al revés, SQLite deja la tabla con una referencia colgando y
        // la reversión truena a medias.
        Schema::table('materials', function (Blueprint $table) {
            if (Schema::hasColumn('materials', 'product_subcategory_id')) {
                $table->dropConstrainedForeignId('product_subcategory_id');
            }
            if (Schema::hasColumn('materials', 'product_category_id')) {
                $table->dropConstrainedForeignId('product_category_id');
            }
        });

        Schema::table('materials', function (Blueprint $table) {
            if (Schema::hasColumn('materials', 'barcode')) {
                $table->dropIndex(['barcode']);
                $table->dropColumn('barcode');
            }
        });

        Schema::table('materials', function (Blueprint $table) {
            $presentes = array_values(array_filter(
                self::COLUMNAS,
                fn (string $c) => Schema::hasColumn('materials', $c),
            ));

            if ($presentes !== []) {
                $table->dropColumn($presentes);
            }
        });
    }
};
