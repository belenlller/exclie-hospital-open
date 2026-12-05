<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P2 · ADMINISTRACIÓN de la Tarjeta Cliente Frecuente (26-ago-2026).
 *
 * El M6 del 22-ago dejó al programa acumulando y canjeando. Falta lo que crea o
 * destruye PASIVO de la empresa: ajustes manuales, bajas, reversos y caducidad. Eso
 * necesita respaldo en BD, no en constantes:
 *
 *  1. `loyalty_reasons` — motivos de ajuste tipificados CON SIGNO: 1 solo abona,
 *     −1 solo carga, 0 ambos. Un ajuste sin motivo tipificado es un movimiento sin
 *     historia, y el pasivo de puntos se audita.
 *
 *  2. `loyalty_rules` — las reglas del programa (clave → valor) **EN LA BASE**. Que
 *     el tope de ajuste estuviera quemado en el código fue la queja que originó
 *     este programa: aquí se cambia sin programador y la prueba lo verifica
 *     cambiando el dato.
 *
 *  3. `loyalty_card_prints` — bitácora de impresiones y reposiciones del plástico.
 *     El contador `print_count` de la tarjeta acompaña a esta bitácora: es CONTADOR,
 *     no booleano, porque una tarjeta se repone y se reimprime varias veces.
 *
 *  4. `loyalty_expiry_runs` — constancia de cada corrida de caducidad. Simular deja
 *     fila `previo` SIN tocar un solo saldo; aplicar exige que esa fila exista y que
 *     el recálculo dé lo mismo.
 *
 * Columnas nuevas: baja lógica con motivo y responsable en la tarjeta, y en los
 * movimientos `reverses_movement_id` (CONTRAPARTIDA) + `batch` (lote de caducidad).
 *
 * La CADUCIDAD nace APAGADA: `caducidad_activa = 0` y sin política (meses/base sin
 * definir). No hay cron: nada caduca solo.
 *
 * Reversible: `down()` con guardas por columna y el índice de `batch` soltado ANTES
 * que la columna (en SQLite el índice sobrevive al drop y la reconstrucción truena
 * con «no such column»).
 */
return new class extends Migration
{
    public function up(): void
    {
        // ── Tablas nuevas PRIMERO: las FKs de abajo las referencian ─────────────

        if (! Schema::hasTable('loyalty_reasons')) {
            Schema::create('loyalty_reasons', function (Blueprint $table) {
                $table->id();
                $table->string('name', 80)->unique();
                // SIGNO: 1 = solo abona · −1 = solo carga · 0 = ambos.
                $table->tinyInteger('sign')->default(0);
                $table->boolean('active')->default(true);
                $table->unsignedSmallInteger('sort')->default(0);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('loyalty_rules')) {
            Schema::create('loyalty_rules', function (Blueprint $table) {
                $table->id();
                $table->string('key', 60)->unique();
                $table->string('value', 120)->nullable();
                $table->string('description', 200)->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('loyalty_card_prints')) {
            Schema::create('loyalty_card_prints', function (Blueprint $table) {
                $table->id();
                $table->foreignId('loyalty_card_id')->constrained('loyalty_cards')->cascadeOnDelete();
                $table->foreignId('patient_id')->constrained('patients')->cascadeOnDelete();
                $table->dateTime('printed_at');
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('kind', 20)->default('impresion'); // impresion | reposicion | lote
                $table->string('reason', 160)->nullable();        // obligatorio en reposición
                $table->string('batch', 40)->nullable();
                $table->timestamps();

                $table->index(['loyalty_card_id', 'printed_at'], 'loyalty_prints_card_printed_index');
            });
        }

        if (! Schema::hasTable('loyalty_expiry_runs')) {
            Schema::create('loyalty_expiry_runs', function (Blueprint $table) {
                $table->id();
                $table->date('cutoff');
                $table->unsignedSmallInteger('months');
                $table->string('base', 20);                      // ultimo_movimiento | fecha_gana
                $table->unsignedInteger('patients_count')->default(0);
                $table->decimal('points_total', 14, 2)->default(0);
                $table->string('status', 12)->default('previo');  // previo | aplicada | revertida
                $table->string('batch', 40)->nullable();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        // ── Columnas sobre lo existente (aditivas, con guarda por columna) ──────

        if (! Schema::hasColumn('loyalty_cards', 'printed_at')) {
            Schema::table('loyalty_cards', function (Blueprint $table) {
                $table->dateTime('printed_at')->nullable()->after('origin');
                // CONTADOR, no booleano: la N-ésima reimpresión también cuenta.
                $table->unsignedInteger('print_count')->default(0)->after('printed_at');
                // Baja LÓGICA con motivo y responsable. Reactivar limpia los tres.
                $table->dateTime('deactivated_at')->nullable()->after('print_count');
                $table->string('deactivation_reason', 120)->nullable()->after('deactivated_at');
                $table->foreignId('deactivated_by')->nullable()->after('deactivation_reason')
                    ->constrained('users')->nullOnDelete();
            });
        }

        if (! Schema::hasColumn('loyalty_point_movements', 'reverses_movement_id')) {
            Schema::table('loyalty_point_movements', function (Blueprint $table) {
                $table->foreignId('reason_id')->nullable()->after('origin')
                    ->constrained('loyalty_reasons')->nullOnDelete();
                $table->foreignId('authorized_by')->nullable()->after('reason_id')
                    ->constrained('users')->nullOnDelete();
                // CONTRAPARTIDA: qué movimiento anula este. Deshacer = insertar el
                // inverso apuntando aquí. Nunca DELETE ni bandera «anulado»: el saldo
                // es SUM(points) SIN filtros, y una bandera que un solo cálculo olvide
                // hace mentir TODOS los saldos a la vez.
                $table->foreignId('reverses_movement_id')->nullable()->after('authorized_by')
                    ->constrained('loyalty_point_movements')->nullOnDelete();
                $table->string('batch', 40)->nullable()->after('reverses_movement_id');

                $table->index('batch', 'loyalty_movements_batch_index');
            });
        }

        // ── Semillas de catálogo, IDEMPOTENTES POR LÍNEA ────────────────────────
        // (los seeders corren en cada arranque de producción: nada de candado global)

        $motivos = [
            ['Corrección de captura', 0, 1],
            ['Bonificación / promoción', 1, 2],
            ['Cortesía comercial', 1, 3],
            ['Reclamación de paciente', 0, 4],
            ['Corrección de migración', 0, 5],
            ['Cargo por error del sistema', -1, 6],
        ];
        foreach ($motivos as [$name, $sign, $sort]) {
            if (! DB::table('loyalty_reasons')->where('name', $name)->exists()) {
                DB::table('loyalty_reasons')->insert([
                    'name' => $name, 'sign' => $sign, 'sort' => $sort, 'active' => true,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }

        $reglas = [
            ['ajuste_tope_puntos', '500', 'Tope de puntos por operación de ajuste manual'],
            ['caducidad_activa', '0', 'Interruptor de la caducidad (0 = apagada; nada caduca solo)'],
            ['caducidad_meses', null, 'Meses de la política de caducidad (SIN DEFINIR)'],
            ['caducidad_base', null, 'Base: ultimo_movimiento | fecha_gana (SIN DEFINIR)'],
            ['caducidad_tope_pct', '25', 'Máximo % del pasivo que una corrida puede caducar'],
        ];
        foreach ($reglas as [$key, $value, $desc]) {
            if (! DB::table('loyalty_rules')->where('key', $key)->exists()) {
                DB::table('loyalty_rules')->insert([
                    'key' => $key, 'value' => $value, 'description' => $desc,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        // Guardas por columna: si un rollback anterior quedó a medias (SQLite
        // reconstruye la tabla y puede fallar entre pasos), volver a correrlo termina
        // el trabajo en vez de reventar con «no such column».
        if (Schema::hasTable('loyalty_point_movements')) {
            Schema::table('loyalty_point_movements', function (Blueprint $table) {
                // ÍNDICE ANTES QUE LA COLUMNA.
                if (Schema::hasColumn('loyalty_point_movements', 'batch')
                    && Schema::hasIndex('loyalty_point_movements', 'loyalty_movements_batch_index')) {
                    $table->dropIndex('loyalty_movements_batch_index');
                }
            });

            Schema::table('loyalty_point_movements', function (Blueprint $table) {
                foreach (['reason_id', 'authorized_by', 'reverses_movement_id'] as $col) {
                    if (Schema::hasColumn('loyalty_point_movements', $col)) {
                        $table->dropForeign([$col]);
                        $table->dropColumn($col);
                    }
                }
                if (Schema::hasColumn('loyalty_point_movements', 'batch')) {
                    $table->dropColumn('batch');
                }
            });
        }

        if (Schema::hasTable('loyalty_cards')) {
            Schema::table('loyalty_cards', function (Blueprint $table) {
                if (Schema::hasColumn('loyalty_cards', 'deactivated_by')) {
                    $table->dropForeign(['deactivated_by']);
                    $table->dropColumn('deactivated_by');
                }
                foreach (['printed_at', 'print_count', 'deactivated_at', 'deactivation_reason'] as $col) {
                    if (Schema::hasColumn('loyalty_cards', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        Schema::dropIfExists('loyalty_expiry_runs');
        Schema::dropIfExists('loyalty_card_prints');
        Schema::dropIfExists('loyalty_rules');
        Schema::dropIfExists('loyalty_reasons');
    }
};
