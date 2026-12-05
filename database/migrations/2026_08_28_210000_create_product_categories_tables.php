<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Catálogo de categorías y subcategorías de producto (dos niveles).
 *
 * Nivel 1 (categoría): QUÉ es — medicamento, material de curación, quirúrgico…
 * Se siembra idéntico en todos los sistemas de la familia para poder comparar
 * consumos entre unidades. Nivel 2 (subcategoría): PARA QUÉ sirve — cada unidad
 * administra las suyas desde Catálogos.
 *
 * `is_medication` vive en la CATEGORÍA y es la bandera que enciende los campos
 * clínicos del producto (genérico, concentración, fracción COFEPRIS…): no se
 * cablea al nombre "Medicamento" para que una categoría nueva pueda heredar el
 * comportamiento marcando la casilla.
 *
 * Guardas de `hasTable`: varias ventanas trabajan sobre este árbol a la vez y
 * una migración que revienta a medias deja la base inservible.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('product_categories')) {
            Schema::create('product_categories', function (Blueprint $table) {
                $table->id();
                // Longitudes explícitas: SQLite local no las valida, MySQL en prod sí.
                $table->string('name', 60)->unique();
                $table->string('slug', 60)->unique();
                $table->boolean('is_medication')->default(false);
                $table->unsignedInteger('sort')->default(0);
                $table->boolean('active')->default(true);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('product_subcategories')) {
            Schema::create('product_subcategories', function (Blueprint $table) {
                $table->id();
                // restrict: un catálogo referenciado no se borra (regla de la casa).
                $table->foreignId('product_category_id')->constrained('product_categories')->restrictOnDelete();
                $table->string('name', 80);
                $table->string('slug', 80);
                $table->unsignedInteger('sort')->default(0);
                $table->boolean('active')->default(true);
                $table->timestamps();

                $table->unique(['product_category_id', 'name']);
                $table->unique(['product_category_id', 'slug']);
            });
        }
    }

    public function down(): void
    {
        // La hija primero: `product_subcategories` tiene la FK hacia la madre.
        Schema::dropIfExists('product_subcategories');
        Schema::dropIfExists('product_categories');
    }
};
