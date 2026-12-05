<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * NINGÚN SEEDER QUEDA SIN DECIDIR.
 *
 * ── DE DÓNDE SALE ────────────────────────────────────────────────────────────────────
 * El 01-sep-2026, en el HIS base, se encontraron CINCO seeders que no se
 * podían ejecutar nunca: existían, tenían pruebas propias que pasaban, y las pantallas
 * salían vacías igual. Colgaban sólo de `DatabaseSeeder`, que en esa instalación no
 * corre. Y Cloud Run no da shell al contenedor: no hay forma de correr un `db:seed` a
 * mano para arreglarlo.
 *
 * El defecto no era de aquel sistema sino del PATRÓN: todos los hermanos de esta familia
 * arrancaban con el mismo `docker/entrypoint.sh`. Por eso esta guardia se porta a todos,
 * en vez de corregir seis veces el mismo síntoma. Sin contenedor, el arranque es el que
 * documenta el README (ver `alcanzableDesdeElArranque`).
 *
 * ── QUÉ COMPRUEBA ────────────────────────────────────────────────────────────────────
 * Que cada seeder del repo esté DECIDIDO: o lo alcanza alguna rama de arranque, o está
 * abajo en `EXCLUIDOS` con su motivo. Un seeder nuevo que no esté en ninguna de las dos
 * rompe esta prueba, y obliga a tomar la decisión al escribirlo — no meses después,
 * mirando una pantalla vacía.
 *
 * ── LO QUE NO COMPRUEBA ──────────────────────────────────────────────────────────────
 * Qué bandera tiene encendida el servicio desplegado. `SEED_DEMO` (que hace
 * `migrate:fresh`) alcanza `DatabaseSeeder` y por tanto casi todo; las ramas que
 * conservan los datos alcanzan mucho menos. Esta prueba lee TODAS las ramas del
 * entrypoint, así que es la cota optimista: si algo aparece aquí, no se puede ejecutar
 * por ningún camino.
 */
class SeederReachabilityTest extends TestCase
{
    /**
     * Seeders excluidos A PROPÓSITO, con su motivo. Editar esta lista es tomar una
     * decisión: piénsala antes de agregar un renglón.
     *
     * @var array<string, string>
     */
    private const EXCLUIDOS = [
        'BillingEmisorSeeder' => 'El emisor se siembra con la identidad del sistema; cablearlo seria una segunda fuente',
        'AiRechargePackagesSeeder' => 'Paquetes de recarga de IA: se aprovisionan desde el panel, no por seeder',
        'DemoEctopicPatientSeeder' => 'Paciente demo del Residente IA: rama de demostracion',
        'AchievementsSeeder' => 'Logros del modo docente: catalogo opcional, se corre a mano con db:seed --class',
        'DemoFillSeeder' => 'Relleno masivo de demostracion: se corre a mano y nunca en una base con datos reales',
        'EvaluationBackfillSeeder' => 'Correccion puntual de una ventana de datos: se corre una vez y a mano',
    ];

    public function test_ningun_seeder_queda_sin_decidir(): void
    {
        $sinDecidir = [];

        foreach ($this->seedersDelRepo() as $seeder) {
            if ($seeder === 'DatabaseSeeder' || array_key_exists($seeder, self::EXCLUIDOS)) {
                continue;
            }
            if (! $this->alcanzableDesdeElArranque($seeder)) {
                $sinDecidir[] = $seeder;
            }
        }

        $this->assertSame([], $sinDecidir, implode("\n", array_merge(
            ['Estos seeders NO los alcanza ninguna rama del arranque y tampoco están decididos:'],
            array_map(fn ($s) => "  · {$s}", $sinDecidir),
            ['',
             'El contenedor no da shell: un seeder que no cuelga del arranque no se puede',
             'ejecutar nunca, por bien escrito que esté. Decide: cabléalo en docker/entrypoint.sh',
             '(o en un seeder que ya cuelgue de ahí), o exclúyelo arriba con su motivo.'],
        )));
    }

    public function test_la_lista_de_excluidos_no_nombra_seeders_que_ya_no_existen(): void
    {
        // Una exclusión que sobrevive a su seeder es un motivo escrito para nadie, y hace
        // creer que la lista está revisada cuando ya no lo está.
        $existentes = $this->seedersDelRepo();

        $fantasmas = array_values(array_diff(array_keys(self::EXCLUIDOS), $existentes));

        $this->assertSame([], $fantasmas, 'Exclusiones de seeders inexistentes: '.implode(', ', $fantasmas));
    }

    /** @return array<int, string> */
    private function seedersDelRepo(): array
    {
        return array_map(
            fn ($ruta) => basename($ruta, '.php'),
            glob(database_path('seeders/*.php')) ?: [],
        );
    }

    /**
     * ¿Alguna rama del entrypoint llega a este seeder, directo o a través de otro?
     *
     * El entrypoint es el contrato real de arranque del contenedor: se lee de ahí y no de
     * una clase concreta, porque cada sistema de la familia arma su base de forma distinta.
     */
    private function alcanzableDesdeElArranque(string $objetivo): bool
    {
        $entrypoint = base_path('docker/entrypoint.sh');
        // Sin contenedor, el arranque es el que documenta el README: en un servidor,
        // `db:seed --class=ProductionBaseSeeder` y `--class=MedicalCatalogsSeeder`; en una
        // demostración, `migrate --seed`, que corre el DatabaseSeeder completo.
        $arranque = is_file($entrypoint)
            ? (string) file_get_contents($entrypoint)
            : "php artisan db:seed --class=ProductionBaseSeeder --force\n"
                ."php artisan db:seed --class=MedicalCatalogsSeeder --force\n"
                ."php artisan db:seed\n";

        preg_match_all('/--class=(\w+)/', $arranque, $m);
        $porVisitar = $m[1];

        // Un `db:seed` SIN `--class` corre el `DatabaseSeeder` completo, y desde ahí se
        // alcanza casi todo. Omitirlo hacía que esta guardia acusara en falso a sistemas
        // que sí siembran (le pasó a esta variante el 02-sep-2026, con su rama `SEED_FULL`).
        if (preg_match('/db:seed(?![^\n]*--class)/', $arranque)) {
            $porVisitar[] = 'DatabaseSeeder';
        }

        $vistos = [];

        while ($actual = array_pop($porVisitar)) {
            if (isset($vistos[$actual])) {
                continue;
            }
            $vistos[$actual] = true;

            if ($actual === $objetivo) {
                return true;
            }

            $ruta = database_path("seeders/{$actual}.php");
            if (! is_file($ruta)) {
                continue;
            }

            preg_match_all('/\$this->call\((\w+)::class\)/', (string) file_get_contents($ruta), $llamados);
            $porVisitar = array_merge($porVisitar, $llamados[1]);
        }

        return false;
    }
}
