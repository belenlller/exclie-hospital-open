<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Honorarios SUGERIDOS por servicio (patrón de otro sistema de la familia).
 *
 * Son el punto de partida de la cotización: el médico los ajusta al cotizar sin tocar el
 * catálogo. NO se reutiliza `fee_rules`: su `applies_to` es un enum cerrado
 * doctor|technician (no contempla anestesiología), no tiene dimensión de médico y es
 * reparto heredado del RIS, no tarifa.
 *
 * `suggested_commission` es el monto sugerido para quien acomoda el procedimiento. En la
 * cotización se SUMA al renglón de insumos al mostrar: paciente y médico no ven el monto.
 *
 * Aditiva, reejecutable (hasColumn) y reversible.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('study_types', function (Blueprint $table) {
            if (! Schema::hasColumn('study_types', 'suggested_doctor_fee')) {
                $table->decimal('suggested_doctor_fee', 10, 2)->default(0);
            }
            if (! Schema::hasColumn('study_types', 'suggested_anesthesia_fee')) {
                $table->decimal('suggested_anesthesia_fee', 10, 2)->default(0);
            }
            if (! Schema::hasColumn('study_types', 'suggested_commission')) {
                $table->decimal('suggested_commission', 10, 2)->default(0);
            }
        });
    }

    public function down(): void
    {
        Schema::table('study_types', function (Blueprint $table) {
            foreach (['suggested_doctor_fee', 'suggested_anesthesia_fee', 'suggested_commission'] as $col) {
                if (Schema::hasColumn('study_types', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
