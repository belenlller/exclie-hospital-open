<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * REPARACIÓN ÚNICA: una cuenta sin unidad no ve NADA, y nadie podía saberlo.
 *
 * ── CÓMO APARECIÓ ────────────────────────────────────────────────────────────────────
 * Verificando en producción el arreglo de BT-057 (el médico no veía sus cirugías). El
 * `radiologist_id` ya estaba escrito —el reporte de productividad lo confirmaba, con dos
 * procedimientos a nombre del médico— y la bandeja del médico SEGUÍA VACÍA.
 *
 * La causa era un segundo candado, más arriba: `User::scopedBranch()` devuelve **-1** cuando
 * la cuenta no tiene unidad y no puede ver todas. Ninguna fila tiene `branch_id = -1`, así que
 * la persona entra, todo responde 200, y todas las pantallas salen vacías. Es un
 * endurecimiento de seguridad correcto —mejor no ver nada que ver de más— pero era INVISIBLE:
 * la bandeja decía «No se encontraron procedimientos» y no había forma de adivinar por qué.
 *
 * Los usuarios de los siete puestos se sembraron sin unidad. O sea: los seis puestos que no
 * son administrador estaban ciegos en todo el sistema, y el beta test lo había leído como un
 * defecto de Procedimientos y como una nota cosmética de la barra superior.
 * Eran lo mismo.
 *
 * ── LO QUE HACE, Y HASTA DÓNDE ───────────────────────────────────────────────────────
 * Asigna la unidad de la clínica a las cuentas que no tienen ninguna, y SÓLO si no hay
 * ambigüedad: exactamente una unidad que no esté marcada como de demostración (sufijo « *@»).
 * Si hay dos unidades reales, no adivina — se asigna desde Configuración → Usuarios.
 *
 * El seeder ya crea a los usuarios con su unidad, y el sistema ahora AVISA en pantalla cuando
 * una cuenta está sin unidad, para que esto no vuelva a descubrirse por accidente.
 */
return new class extends Migration
{
    private const MARCA_DEMO = '%*@';

    public function up(): void
    {
        if (! Schema::hasTable('users') || ! Schema::hasColumn('users', 'branch_id') || ! Schema::hasTable('branches')) {
            return;
        }

        $reales = DB::table('branches')->where('name', 'not like', self::MARCA_DEMO)->pluck('id');

        if ($reales->count() !== 1) {
            return; // Cero o varias unidades reales: no hay una respuesta obvia, y no se inventa.
        }

        DB::table('users')->whereNull('branch_id')->update(['branch_id' => $reales->first()]);
    }

    /**
     * No se revierte: dejaría otra vez ciegas a las cuentas que esto vino a devolver a la
     * vida, y sin señal de por qué.
     */
    public function down(): void {}
};
