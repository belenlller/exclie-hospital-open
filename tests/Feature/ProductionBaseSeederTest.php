<?php

namespace Tests\Feature;

use App\Models\AccessProfile;
use App\Models\Branch;
use App\Models\LogArea;
use App\Models\ProductCategory;
use App\Models\ProductSubcategory;
use App\Models\TherapyType;
use App\Models\User;
use Database\Seeders\AccessProfileSeeder;
use Database\Seeders\ProductionBaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * `ProductionBaseSeeder` es lo ÚNICO que corre al arrancar el contenedor en producción
 * (rama `SEED_BASE` del entrypoint). Cloud Run no da shell: un seeder que no cuelga de
 * aquí no se puede ejecutar nunca, por bien escrito que esté.
 *
 * Origen: el recorrido del manual (01-sep-2026) encontró en producción las pantallas
 * «Categorías de producto» y «Terapias de rehabilitación» VACÍAS, con su propio mensaje
 * pidiendo «correr el sembrado». Los dos seeders existían y tenían pruebas, pero sólo
 * colgaban de `DatabaseSeeder`, que aquí no corre. La prueba unitaria del seeder pasaba
 * y aun así la pantalla estaba vacía en la clínica: por eso este test mira el arranque
 * REAL, no el seeder aislado.
 */
class ProductionBaseSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_el_arranque_de_produccion_deja_los_catalogos_del_manual_sembrados(): void
    {
        $this->seed(ProductionBaseSeeder::class);

        $this->assertGreaterThan(
            0,
            ProductCategory::count(),
            'Categorías de producto vacías: la pantalla de COFEPRIS del manual sale en blanco.'
        );
        $this->assertGreaterThan(
            0,
            ProductSubcategory::count(),
            'Sin subcategorías no hay nivel 2 («para qué sirve») ni campos clínicos.'
        );
        $this->assertGreaterThan(
            0,
            TherapyType::count(),
            'Sin tipos de terapia no se puede registrar una sesión ni agrupar el reporte semanal.'
        );
        $this->assertGreaterThan(
            0,
            LogArea::count(),
            'Sin áreas de bitácora la pantalla contradice su propio aviso de «áreas provisionales».'
        );
    }

    public function test_el_arranque_de_produccion_deja_los_siete_perfiles_y_nadie_sin_puesto(): void
    {
        $this->seed(ProductionBaseSeeder::class);

        $this->assertSame(
            count(AccessProfileSeeder::MATRIX),
            AccessProfile::count(),
            'Faltan perfiles: el manual está organizado por puesto y la pantalla sale vacía.'
        );

        // `migrateUsers()` traduce el rol anterior de cada usuario a su perfil. Si no corre,
        // la pantalla avisa «Hay N persona(s) sin perfil» y todos siguen con permisos viejos.
        // En este hospital el TÉCNICO (laboratorio/banco de sangre) se queda A PROPÓSITO en el
        // camino por rol: ver el comentario de `AccessProfileSeeder::ROLE_TO_PROFILE`.
        $this->assertSame(
            0,
            User::whereNull('access_profile_id')->where('role', '!=', \App\Enums\UserRole::TECNICO->value)->count(),
            'Hay usuarios sin perfil: sus permisos siguen saliendo del rol anterior.'
        );

        // La zona «Entrenamiento» es la puerta al manual: ningún puesto puede quedarse fuera.
        foreach (AccessProfile::all() as $perfil) {
            $this->assertTrue(
                $perfil->is_admin || $perfil->capabilities()
                    ->where('view_key', 'menu.entrenamiento')
                    ->where('enabled', true)
                    ->exists(),
                "El perfil «{$perfil->name}» no puede abrir su propio manual."
            );
        }
    }

    /**
     * Guardia de la CLASE de defecto, no de los cinco casos que se encontraron.
     *
     * Se descubrieron cinco seeders inejecutables en producción de uno en uno, mirando
     * pantallas vacías en la clínica. El sexto se descubriría igual: por accidente, y
     * después de que alguien lo sufriera. Así que cada seeder del repo debe estar
     * DECIDIDO — o lo alcanza el arranque de producción, o está en la lista de exclusión
     * con su motivo. Un seeder nuevo que no esté en ninguna de las dos rompe esta prueba
     * y obliga a tomar la decisión al escribirlo, no meses después.
     */
    public function test_ningun_seeder_queda_sin_decidir(): void
    {
        // Excluidos a propósito. El motivo largo vive junto al `$this->call()` que NO se hizo,
        // en `ProductionBaseSeeder`; aquí sólo se registra la decisión.
        $excluidos = [
            // Demo / puntuales: no deben tocar una base de producción.
            'DatabaseSeeder', 'DemoDataSeeder', 'DemoEctopicPatientSeeder', 'DemoFillSeeder',
            'DemoShortStaySeeder', 'DemoSurgicalDocsSeeder', 'DoctorCredentialingDemoSeeder',
            'AiWalletDemoSeeder', 'LegacyMigrationSeeder', 'EvaluationBackfillSeeder',
            'BackfillCostsSeeder', 'BackfillExpensesSeeder', 'FixPriceListVatSeeder',
            // Marca o dominio ajenos a una clínica quirúrgica (ver comentario en el seeder base).
            'EquipmentSeeder', 'ReportTemplatesSeeder', 'FeeRulesSeeder', 'BillingEmisorSeeder',
            'AchievementsSeeder',
            // Lo corre el entrypoint aparte, en segundo plano (CIE-10/11, ~49k filas).
            'MedicalCatalogsSeeder',
            // Demo del hospital (departamentos, LIS, Urgencias, Banco de Sangre, Dietas, Consulta
            // Externa, Interconsultas, Personal): los alcanza `DatabaseSeeder` por SEED_FULL, la
            // rama con la que corre el demo de esta instalación. No tocan una base de producción.
            'HospitalDepartmentsSeeder', 'HospitalLabCatalogSeeder', 'HospitalEmergencyDemoSeeder',
            'HospitalBloodBankSeeder', 'HospitalDietSeeder', 'HospitalOutpatientSeeder',
            'HospitalInterconsultSeeder', 'HospitalPersonalDemoSeeder',
            // e.firma en modo demostración (certificado ficticio + documentos de ejemplo): por SEED_FULL vía
            // DatabaseSeeder y nunca con datos reales (`clinic_live`).
            'SignedDocumentsDemoSeeder',
        ];

        $todos = collect(glob(database_path('seeders/*.php')))
            ->map(fn ($ruta) => basename($ruta, '.php'));

        $sinDecidir = $todos
            ->reject(fn ($s) => in_array($s, $excluidos, true))
            ->reject(fn ($s) => $s === 'ProductionBaseSeeder')
            ->reject(fn ($s) => $this->arranqueDeProduccionAlcanza($s))
            ->values()
            ->all();

        $this->assertSame([], $sinDecidir, sprintf(
            "Estos seeders no los alcanza el arranque de producción y tampoco están en la lista "
            ."de exclusión: %s.\nCloud Run no da shell al contenedor, así que un seeder que no "
            ."cuelga de ProductionBaseSeeder NO SE PUEDE EJECUTAR NUNCA en la clínica. "
            ."Decide: cablearlo, o excluirlo aquí con su motivo.",
            implode(', ', $sinDecidir)
        ));
    }

    /** ¿`ProductionBaseSeeder` llega a este seeder, directo o a través de otro? */
    private function arranqueDeProduccionAlcanza(string $objetivo): bool
    {
        $vistos = [];
        $porVisitar = ['ProductionBaseSeeder'];

        while ($actual = array_pop($porVisitar)) {
            if (isset($vistos[$actual])) {
                continue;
            }
            $vistos[$actual] = true;

            $ruta = database_path("seeders/{$actual}.php");
            if (! is_file($ruta)) {
                continue;
            }

            preg_match_all('/\$this->call\((\w+)::class\)/', file_get_contents($ruta), $m);
            foreach ($m[1] as $llamado) {
                if ($llamado === $objetivo) {
                    return true;
                }
                $porVisitar[] = $llamado;
            }
        }

        return false;
    }

    public function test_el_arranque_es_idempotente_y_no_duplica_catalogos(): void
    {
        $this->seed(ProductionBaseSeeder::class);

        $categorias = ProductCategory::count();
        $subcategorias = ProductSubcategory::count();
        $terapias = TherapyType::count();
        $perfiles = AccessProfile::count();

        // El entrypoint lo re-ejecuta en CADA arranque del contenedor.
        $this->seed(ProductionBaseSeeder::class);

        $this->assertSame($categorias, ProductCategory::count());
        $this->assertSame($subcategorias, ProductSubcategory::count());
        $this->assertSame($terapias, TherapyType::count());
        $this->assertSame($perfiles, AccessProfile::count());
    }

    public function test_la_sucursal_del_hospital_se_crea_una_vez_y_respeta_lo_editado(): void
    {
        // Adaptación (sync 2026-10-20): el HIS base corregía aquí el domicilio de su propia
        // sucursal. En este hospital la sucursal nace con su domicilio público y el siguiente
        // arranque nunca pisa lo que se edite a mano.
        $this->seed(ProductionBaseSeeder::class);

        $sucursal = Branch::where('name', 'Unidad Principal')->firstOrFail();
        $this->assertStringContainsString('Av. Ficticia #100', $sucursal->address);

        $sucursal->update(['address' => 'Domicilio corregido por el hospital']);
        $this->seed(ProductionBaseSeeder::class);

        $this->assertSame(
            'Domicilio corregido por el hospital',
            Branch::where('name', 'Unidad Principal')->value('address')
        );
        $this->assertSame(1, Branch::count());
    }
}
