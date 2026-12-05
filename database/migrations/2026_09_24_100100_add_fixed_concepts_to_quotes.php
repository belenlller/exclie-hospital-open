<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cotización por conceptos: los conceptos son COLUMNAS, no renglones libres.
 *
 * Siempre aparecen exactamente tres conceptos —insumos, honorarios médicos y honorarios de
 * anestesiología— y anestesiología se imprime aunque valga cero, para que quien lee vea que
 * sí se consideró. `supplies_total` lo recalcula SIEMPRE el servidor desde la receta del
 * servicio (costo por uso); el formulario no lo manda.
 *
 * La comisión vive en su propia columna y se SUMA al renglón de insumos solo al mostrar:
 * paciente y médico no ven el monto, y el costo real del material no se corrompe.
 *
 * `surgery_id` es nullable: el prospecto pide precio antes de decidir; se amarra a AgendaQX
 * después. `deleted_at`: una cotización no se borra físicamente (auditoría).
 *
 * ADITIVA: las cotizaciones viejas (con `quote_items`) se conservan tal cual y se siguen
 * imprimiendo con su detalle. `study_type_id` queda nullable por ellas; el controlador lo
 * exige en las nuevas. FK a catálogo con restrictOnDelete (regla del proyecto).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quotes', function (Blueprint $table) {
            if (! Schema::hasColumn('quotes', 'study_type_id')) {
                $table->foreignId('study_type_id')->nullable()->constrained('study_types')->restrictOnDelete();
            }
            if (! Schema::hasColumn('quotes', 'surgery_id')) {
                $table->foreignId('surgery_id')->nullable()->constrained('surgeries')->nullOnDelete();
            }
            if (! Schema::hasColumn('quotes', 'supplies_total')) {
                $table->decimal('supplies_total', 12, 2)->default(0);
            }
            if (! Schema::hasColumn('quotes', 'doctor_fee')) {
                $table->decimal('doctor_fee', 12, 2)->default(0);
            }
            if (! Schema::hasColumn('quotes', 'anesthesia_fee')) {
                $table->decimal('anesthesia_fee', 12, 2)->default(0);
            }
            if (! Schema::hasColumn('quotes', 'commission')) {
                $table->decimal('commission', 12, 2)->default(0);
            }
            if (! Schema::hasColumn('quotes', 'commission_user_id')) {
                $table->foreignId('commission_user_id')->nullable()->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('quotes', 'deleted_at')) {
                $table->softDeletes();
            }
        });
    }

    public function down(): void
    {
        Schema::table('quotes', function (Blueprint $table) {
            foreach (['study_type_id', 'surgery_id', 'commission_user_id'] as $fk) {
                if (Schema::hasColumn('quotes', $fk)) {
                    $table->dropConstrainedForeignId($fk);
                }
            }
            foreach (['supplies_total', 'doctor_fee', 'anesthesia_fee', 'commission', 'deleted_at'] as $col) {
                if (Schema::hasColumn('quotes', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
