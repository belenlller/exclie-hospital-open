<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PIEZAS individuales del instrumental reutilizable.
 *
 * La unidad no tiene «5 pinzas»: tiene cinco pinzas concretas, y cada una lleva su
 * propia cuenta de usos, su propio paso por CEYE y su propio retiro. Eso no cabe
 * en `material_stock`, que es un número por sucursal.
 *
 * SOLO para reutilizables (lo valida el controlador). Los desechables siguen
 * siendo cantidad: obligar a registrar cada gasa haría el sistema inusable.
 *
 * `code` es texto libre —código de barras, número grabado, etiqueta de color—:
 * cómo marcar sus piezas lo decide la unidad. Es único para que una pieza no
 * exista dos veces.
 *
 * Una pieza retirada NO se borra: cambia de estado y conserva su historia. Eso da
 * el dato que hoy nadie tiene: cuántos usos aguantan de verdad contra lo que
 * promete el fabricante.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('material_pieces')) {
            return;
        }

        Schema::create('material_pieces', function (Blueprint $table) {
            $table->id();
            $table->foreignId('material_id')->constrained('materials')->restrictOnDelete();
            $table->string('code', 60)->unique();

            // Dónde está. El almacén distingue piso de CEYE.
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('warehouse_id')->nullable()->constrained('warehouses')->nullOnDelete();

            // disponible | en_uso | en_ceye | retirada
            $table->string('status', 20)->default('disponible');

            // Usos = procedimientos. Ciclos = pasadas por autoclave. Se cuentan
            // aparte: una pieza puede esterilizarse sin haberse usado, y el límite
            // del fabricante puede venir expresado en cualquiera de los dos.
            $table->unsignedInteger('uses_count')->default(0);
            $table->unsignedInteger('cycles_count')->default(0);

            $table->date('acquired_at')->nullable();
            $table->decimal('acquisition_cost', 10, 2)->nullable();

            $table->timestamp('retired_at')->nullable();
            $table->string('retired_reason', 255)->nullable();
            $table->string('notes', 500)->nullable();

            $table->timestamps();

            $table->index(['material_id', 'status']);
            $table->index(['branch_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('material_pieces');
    }
};
