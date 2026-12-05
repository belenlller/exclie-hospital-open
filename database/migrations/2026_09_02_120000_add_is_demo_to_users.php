<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Marca qué usuarios son de DEMOSTRACIÓN.
 *
 * Hasta hoy la única defensa contra los accesos rápidos del login era una bandera que los
 * OCULTABA (`login_quick_access`). Ocultar un botón no protege nada: las cuentas seguían
 * existiendo con la contraseña `password`, y quien la supiera entraba escribiéndola.
 *
 * Esta columna es lo que permite cerrar de verdad: el día que la clínica declare
 * que su base tiene datos reales, las cuentas marcadas aquí dejan de autenticar. No se
 * borran —el histórico de quién hizo qué las referencia— pero no abren la puerta.
 */
return new class extends Migration
{
    /** Cuentas sembradas por los seeders de demostración de este sistema. */
    private const CORREOS_DEMO = [
        'admin@his.test', 'medico@his.test', 'recepcion@his.test',
        'admin.caja@his.test', 'tecnico@his.test', 'captura@his.test',
        'almacen@his.test', 'enfermeria@his.test', 'enf.quirurgica@his.test',
        'jefa.enfermeria@his.test', 'quirofano@his.test',
    ];

    public function up(): void
    {
        if (! Schema::hasColumn('users', 'is_demo')) {
            Schema::table('users', function (Blueprint $t) {
                $t->boolean('is_demo')->default(false)->after('active');
            });
        }

        // Las cuentas que ya existen y se sembraron como demostración quedan marcadas.
        // Cualquier usuario que la clínica haya dado de alta a mano NO se toca.
        DB::table('users')->whereIn('email', self::CORREOS_DEMO)->update(['is_demo' => true]);
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'is_demo')) {
            Schema::table('users', fn (Blueprint $t) => $t->dropColumn('is_demo'));
        }
    }
};
