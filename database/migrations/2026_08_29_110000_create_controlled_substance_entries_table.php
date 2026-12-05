<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LIBRO DE CONTROL de estupefacientes y psicotrópicos (COFEPRIS).
 *
 * decisión de producto del 29-ago-2026: «se deben de imprimir las recetas controladas para
 * registro». Lo que la autoridad revisa no es la receta suelta: es el LIBRO — el renglonado
 * consecutivo donde cada movimiento de un medicamento de fracción I, II o III del art. 226 de
 * la Ley General de Salud deja fecha, paciente, médico con su cédula, cantidad y —lo que hace
 * auditable a un libro— la EXISTENCIA RESULTANTE después del movimiento.
 *
 * ── POR QUÉ UNA TABLA PROPIA Y NO UNA VISTA SOBRE `material_entries` ──────────────────────
 * `material_entries` guarda el movimiento de almacén (cuánto entró o salió y por qué nota).
 * No sabe de pacientes, ni de médicos, ni de cédulas, ni de folios de receta: cuatro de los
 * seis datos que el libro exige. Y la PRESCRIPCIÓN —que también se asienta— no mueve
 * existencias en absoluto: el medicamento se receta hoy y se surte (o no) después.
 *
 * ── POR QUÉ NO ES UN REGISTRO PARALELO QUE PUEDA CONTRADECIR AL ALMACÉN ───────────────────
 * `material_entry_id` amarra el asiento AL movimiento de almacén que lo originó, y
 * `balance_after` se toma de `material_stock` DENTRO de la misma transacción que descuenta.
 * El libro no recalcula por su cuenta: copia el saldo que dejó el almacén. Si algún día los
 * dos números difieren, el asiento apunta a la fila exacta con la que hay que carearlo.
 *
 * ── POR QUÉ TANTA COLUMNA «REPETIDA» (name, presentation, fraction, prescriber_*) ─────────
 * Son INSTANTÁNEAS, no duplicación. Un libro de control es un documento histórico: si mañana
 * la clínica reclasifica un producto de fracción II a IV, corrige el nombre comercial o el
 * médico actualiza su cédula, los asientos ya impresos y entregados NO pueden cambiar de
 * contenido retroactivamente. Las FK conservan la trazabilidad; las instantáneas conservan
 * lo que decía el papel.
 *
 * Guardas `hasTable`/`hasColumn`: varias ventanas trabajan este repo a la vez.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('controlled_substance_entries')) {
            return;
        }

        Schema::create('controlled_substance_entries', function (Blueprint $table) {
            $table->id();

            // ── Qué medicamento y de qué unidad ──────────────────────────────
            // restrict: un producto con asientos en el libro de control NO se borra.
            // Es exactamente lo que una revisión buscaría primero si desapareciera.
            $table->foreignId('material_id')->constrained('materials')->restrictOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();

            // Instantáneas del producto al momento del asiento (ver cabecera).
            $table->string('material_name', 180);
            $table->string('presentation', 180)->nullable();
            $table->unsignedTinyInteger('cofepris_fraction');

            // ── El movimiento ────────────────────────────────────────────────
            // Texto y no enum de BD: MySQL obliga a migrar por cada valor nuevo y la
            // farmacia acabará necesitando «devolucion» o «merma». `CofeprisFraction`
            // ya enseñó esa lección en `materials.cofepris_fraction`.
            $table->string('movement', 16);
            // Cantidad SIEMPRE positiva; el sentido lo da `movement`. Un libro en papel
            // tiene columna de entradas y columna de salidas, no números con signo.
            $table->decimal('quantity', 12, 2);
            // La existencia resultante: la columna que vuelve auditable al libro.
            $table->decimal('balance_after', 12, 2);
            $table->dateTime('occurred_at');

            // ── Quién y para quién (lo que el formato oficial pide) ───────────
            $table->foreignId('patient_id')->nullable()->constrained('patients')->nullOnDelete();
            $table->string('patient_name', 180)->nullable();
            $table->string('patient_address', 255)->nullable();

            // El médico que prescribe, del módulo de médicos credencializados. La CÉDULA
            // se copia de ahí (`doctors.professional_id`): no se captura otra vez ni se
            // inventa un campo paralelo.
            $table->foreignId('doctor_id')->nullable()->constrained('doctors')->nullOnDelete();
            $table->string('prescriber_name', 180)->nullable();
            $table->string('prescriber_license', 60)->nullable();

            // ── El papel que lo respalda ─────────────────────────────────────
            $table->foreignId('prescription_id')->nullable()->constrained('prescriptions')->nullOnDelete();
            $table->foreignId('study_id')->nullable()->constrained('studies')->nullOnDelete();
            // Folio de la receta o referencia del movimiento (nº de renglón del papel).
            $table->string('folio', 60)->nullable();
            $table->string('lot_number', 60)->nullable();
            // El movimiento de almacén con el que este asiento tiene que cuadrar.
            $table->foreignId('material_entry_id')->nullable()->constrained('material_entries')->nullOnDelete();

            $table->text('notes')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            // El libro se imprime POR MEDICAMENTO y POR PERIODO: ese es su índice.
            $table->index(['material_id', 'occurred_at'], 'cse_material_fecha_index');
            // Y por unidad + periodo, que es como se filtra en pantalla.
            $table->index(['branch_id', 'occurred_at'], 'cse_unidad_fecha_index');
            // Idempotencia del asiento de prescripción: se busca por (receta, producto).
            $table->index(['prescription_id', 'material_id'], 'cse_receta_material_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('controlled_substance_entries');
    }
};
