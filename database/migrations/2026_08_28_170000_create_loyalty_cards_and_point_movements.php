<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M6 · TARJETA CLIENTE FRECUENTE (programa de puntos) — paquete 22-ago-2026.
 *
 * Port del programa que YA opera en el RIS legacy (tablas `Tarjetas` y
 * `Creditosmovimientos`). Las reglas NO se inventan aquí: están en
 * la bitácora de diseño de las tarjetas.
 *
 * Tres cambios, todos ADITIVOS:
 *
 *  1. `loyalty_cards` — UNA tarjeta por paciente (índice único). La tarjeta
 *     pertenece a la PERSONA y se liga por EXPEDIENTE (`patient_id`), no por
 *     nombre: ligar por nombre es exactamente lo que fallaba en el FileMaker que
 *     este programa sustituye.
 *
 *  2. `loyalty_point_movements` — el estado de cuenta. Cada fila es un movimiento
 *     CON SIGNO: `gana` positivo (al cobrar) y `canje` negativo (al pagar con
 *     puntos). El SALDO es la suma de los movimientos, nunca un contador cacheado
 *     — misma disciplina que `Study::isPaid()`, que deriva de `payments`. El signo
 *     en la columna es lo que permite que el saldo total sea un solo SUM() y que
 *     el saldo corriente del estado de cuenta sea una suma acumulada, sin ramas.
 *
 *  3. `study_types.points_percent` — el porcentaje vive EN EL CATÁLOGO, por
 *     servicio, editable sin programador (era la queja explícita del legacy: el 2%
 *     estaba escrito en el código). Default 2 y BACKFILL a 2 de los servicios
 *     existentes, porque el default de la columna solo cubre las filas nuevas.
 *
 * Reversible: `down()` suelta las dos tablas y la columna, con guardas y en orden
 * inverso (movimientos antes que tarjetas: la FK apunta hacia arriba).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('loyalty_cards')) {
            Schema::create('loyalty_cards', function (Blueprint $table) {
                $table->id();
                // UNA por paciente. La tarjeta muere con el expediente (no tiene
                // sentido fuera de él): mismo criterio de cascade que el resto de PHI.
                $table->foreignId('patient_id')->unique()->constrained('patients')->cascadeOnDelete();
                $table->boolean('active')->default(true);
                $table->date('issued_on')->nullable();     // FECHA_ALTA del legacy
                $table->string('origin', 30)->nullable();  // caja | expediente | migracion
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('loyalty_point_movements')) {
            Schema::create('loyalty_point_movements', function (Blueprint $table) {
                $table->id();
                $table->foreignId('loyalty_card_id')->constrained('loyalty_cards')->cascadeOnDelete();
                $table->string('type', 10);   // gana | canje
                // CON SIGNO: + al ganar, − al canjear. El saldo es SUM(points).
                $table->decimal('points', 12, 2);
                $table->date('occurred_on')->nullable();
                // El cobro que originó el movimiento. El movimiento SOBREVIVE al cobro
                // (nullOnDelete): el estado de cuenta del paciente es histórico.
                $table->foreignId('payment_id')->nullable()->constrained('payments')->nullOnDelete();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('concept', 255)->nullable();
                $table->string('origin', 30)->nullable();  // pos | ajuste | migracion
                $table->string('reference', 40)->nullable(); // folio de nota de venta, etc.
                $table->timestamps();

                // El estado de cuenta siempre se lee (tarjeta, cronológico).
                $table->index(['loyalty_card_id', 'id'], 'loyalty_movements_card_id_index');
                $table->index('occurred_on', 'loyalty_movements_occurred_on_index');
            });
        }

        if (! Schema::hasColumn('study_types', 'points_percent')) {
            Schema::table('study_types', function (Blueprint $table) {
                // % de puntos del servicio. Se edita en Catálogos → Servicios.
                $table->float('points_percent')->default(2)->after('is_qx');
            });

            // Backfill explícito: los servicios ya sembrados arrancan en 2%, como los
            // 646 del legacy. Sin esto, el catálogo viejo quedaría en NULL/0.
            DB::table('study_types')->update(['points_percent' => 2]);
        }
    }

    public function down(): void
    {
        // 1. La columna del catálogo (con guarda: down() debe poder correr dos veces).
        if (Schema::hasColumn('study_types', 'points_percent')) {
            Schema::table('study_types', function (Blueprint $table) {
                $table->dropColumn('points_percent');
            });
        }

        // 2. Los movimientos ANTES que las tarjetas: la FK apunta a `loyalty_cards`.
        //    Se sueltan índices y FKs explícitamente antes de tirar la tabla, para
        //    que MySQL no se quede con restricciones huérfanas.
        if (Schema::hasTable('loyalty_point_movements')) {
            Schema::table('loyalty_point_movements', function (Blueprint $table) {
                if (Schema::hasIndex('loyalty_point_movements', 'loyalty_movements_card_id_index')) {
                    $table->dropIndex('loyalty_movements_card_id_index');
                }
                if (Schema::hasIndex('loyalty_point_movements', 'loyalty_movements_occurred_on_index')) {
                    $table->dropIndex('loyalty_movements_occurred_on_index');
                }
            });
            Schema::dropIfExists('loyalty_point_movements');
        }

        Schema::dropIfExists('loyalty_cards');
    }
};
