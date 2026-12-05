<?php

namespace Tests\Feature;

use App\Models\Material;
use Database\Seeders\ProductionBaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * LA MIGRACIÓN QUE RETIRA EL CATÁLOGO DE DEMOSTRACIÓN, CONTRA UNA BASE QUE SÍ LO TIENE.
 *
 * ── POR QUÉ HACE FALTA ESTA PRUEBA ──────────────────────────────────────────────────────
 * En la suite las migraciones corren sobre una base VACÍA: no hay insumos de demostración,
 * así que la migración sale por su `return` temprano y su lógica de verdad no se ejecuta
 * nunca. Verde en pruebas, sin haber probado nada.
 *
 * Y la base de la clínica NO está vacía. `SurgicalCatalogSeeder` ató esos seis insumos a los
 * servicios quirúrgicos (`study_type_materials`), que es una llave con RESTRICT: un DELETE
 * directo revienta con violación de integridad. Como esto corre en el arranque del
 * contenedor, esa excepción no sería un renglón rojo en una consola — sería Cloud Run sin
 * levantar y la clínica sin sistema.
 *
 * Aquí se arma a mano el estado que tiene la clínica —los seis insumos con sus referencias—
 * y se corre la migración real contra él.
 */
class ReplaceDemoMaterialCatalogMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const DEMO = [
        'Guantes estériles par',
        'Gasas estériles 10x10',
        'Jeringa 10 ml',
        'Sutura nylon 4-0',
        'Lidocaína 2% 50 ml',
        'Implante mamario anatomico 350cc *@',
    ];

    /**
     * En ESTA instalación la migración está neutralizada (sync con el HIS base 2026-10-20): la
     * sustitución respondía a que otra clínica entregó su catálogo real. Aquí los insumos de
     * demostración sostienen los consumos de los episodios demo, así que correrla contra una
     * base que los tiene —con sus referencias RESTRICT— no borra ni desactiva nada, y sobre
     * todo no revienta el arranque.
     */
    public function test_en_esta_instalacion_no_toca_el_catalogo_aunque_este_referenciado(): void
    {
        $this->seed(ProductionBaseSeeder::class);
        $ids = $this->reponerElEstadoDeLaClinica();

        $this->correrLaMigracion();

        $this->assertSame(count(self::DEMO), Material::whereIn('name', self::DEMO)->where('active', true)->count());
        $this->assertSame(count($ids), DB::table('controlled_substance_entries')->whereIn('material_id', $ids)->count());
    }

    /**
     * Repone el estado que tiene la base viva: los seis insumos de demostración, atados a un
     * servicio quirúrgico y con un asiento en el libro de controlados cada uno.
     *
     * @return array<int, int>
     */
    private function reponerElEstadoDeLaClinica(): array
    {
        $servicio = DB::table('study_types')->value('id');
        $this->assertNotNull($servicio, 'Sin servicios quirúrgicos no se puede reponer el estado real.');

        $ids = [];
        foreach (self::DEMO as $nombre) {
            $id = DB::table('materials')->insertGetId([
                'name' => $nombre,
                'min_quantity' => 5,
                'active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $ids[] = $id;

            // La receta de insumos por servicio: la liga con RESTRICT que sí existe en la clínica.
            DB::table('study_type_materials')->insert([
                'study_type_id' => $servicio,
                'material_id' => $id,
                'quantity' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            // Y el libro de controlados, que es la referencia que NUNCA debe perderse.
            DB::table('controlled_substance_entries')->insert([
                'material_id' => $id,
                'material_name' => $nombre,
                'cofepris_fraction' => 4,
                'movement' => 'entrada',
                'quantity' => 1,
                'balance_after' => 1,
                'occurred_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return $ids;
    }

    /** Corre la migración de verdad, no una copia de su lógica. */
    private function correrLaMigracion(): void
    {
        $ruta = database_path('migrations/2026_09_02_180000_replace_demo_material_catalog.php');
        $this->assertFileExists($ruta);

        $migracion = require $ruta;
        $migracion->up();
    }
}
