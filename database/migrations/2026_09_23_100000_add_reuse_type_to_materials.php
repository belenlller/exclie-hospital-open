<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cómo se consume cada producto: desechable, reutilizable con vida finita, o
 * reutilizable sin límite (ver App\Enums\ReuseType).
 *
 * Default `desechable` a propósito: es lo que son casi todos los productos del
 * catálogo (gasas, medicamentos, jeringas). El instrumental lo reclasifica la
 * unidad a mano; cualquier otro default obligaría a corregir el catálogo entero.
 *
 * `max_uses` es nullable porque solo aplica al tipo de en medio. Sin él, el costo
 * por uso cae al costo completo — no se inventa una vida útil que nadie capturó.
 *
 * ADITIVA y reejecutable (guardas hasColumn): varias ventanas trabajan sobre este
 * árbol y un `up()` que revienta a medias deja la base inservible.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('materials', function (Blueprint $table) {
            if (! Schema::hasColumn('materials', 'reuse_type')) {
                $table->string('reuse_type', 30)->default('desechable');
            }
            if (! Schema::hasColumn('materials', 'max_uses')) {
                $table->unsignedInteger('max_uses')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('materials', function (Blueprint $table) {
            foreach (['reuse_type', 'max_uses'] as $col) {
                if (Schema::hasColumn('materials', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
