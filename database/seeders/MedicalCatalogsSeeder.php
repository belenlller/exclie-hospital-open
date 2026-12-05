<?php

namespace Database\Seeders;

use App\Models\MedicalCatalog;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Siembra los catálogos oficiales de diagnósticos que la instalación haya puesto en database/data/: el
 * CIE-10 (cie10.csv) y el CIE-11 (cie11.csv). NINGUNO viene en el repositorio: son de terceros (el CIE-11 es
 * de la OMS con licencia CC BY-ND 3.0 IGO; ver THIRD-PARTY-NOTICES.md y README, «Catálogos de
 * diagnósticos»). Sin el archivo, el seeder dice de dónde obtenerlo y sigue: la instalación funciona con los
 * diagnósticos personales de cada médico.
 *
 * Formato: CSV UTF-8 de dos columnas (código, descripción); un encabezado «codigo,descripcion» se ignora.
 * Idempotente: se salta si ya están cargados (no toca diagnósticos PERSONAL). Inserción por lotes.
 */
class MedicalCatalogsSeeder extends Seeder
{
    /** Lo que se avisa cuando falta el archivo: por qué no viene y de dónde obtenerlo. */
    public const MISSING = [
        'CIE10' => 'MedicalCatalogsSeeder: el CIE-10 no viene en el repositorio (derechos de terceros); no se carga. '
            .'Obténgalo de la fuente oficial de su autoridad sanitaria o de la OMS/OPS, según su licencia, déjelo '
            .'como database/data/cie10.csv (código, descripción) y vuelva a correr este seeder '
            .'(ver README, «Catálogos de diagnósticos»).',
        'CIE11' => 'MedicalCatalogsSeeder: el CIE-11 no viene en el repositorio (OMS, licencia CC BY-ND 3.0 IGO); no se '
            .'carga. Descárguelo de https://icd.who.int (archivo «SimpleTabulation-ICD-11-MMS-es»), conviértalo a CSV '
            .'de dos columnas (código, título), déjelo como database/data/cie11.csv y vuelva a correr este seeder '
            .'(ver README, «Catálogos de diagnósticos»).',
    ];

    public function run(): void
    {
        if (MedicalCatalog::official()->count() >= 40000) {
            $this->command?->warn('MedicalCatalogsSeeder: catálogo CIE ya cargado; no se repite.');

            return;
        }

        foreach (['CIE10' => 'cie10.csv', 'CIE11' => 'cie11.csv'] as $type => $file) {
            $path = database_path('data/'.$file);
            if (! is_file($path)) {
                $this->command?->warn(self::MISSING[$type]);

                continue;
            }
            // Limpia el tipo antes de cargar (re-siembra limpia si quedó a medias).
            MedicalCatalog::ofType($type)->delete();

            $fh = fopen($path, 'r');
            $batch = [];
            $n = 0;
            $now = now();
            while (($row = fgetcsv($fh)) !== false) {
                if (! isset($row[0], $row[1]) || $row[0] === '' || $row[1] === '') {
                    continue;
                }
                // Encabezado opcional (p. ej. el que deja la conversión descrita en el README).
                if ($n === 0 && $batch === [] && in_array(mb_strtolower(trim($row[0], "\u{FEFF} ")), ['codigo', 'código', 'code'], true)) {
                    continue;
                }
                $batch[] = [
                    'code' => mb_substr($row[0], 0, 50),
                    'description' => $row[1],
                    'type' => $type,
                    'user_id' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                if (count($batch) >= 1000) {
                    DB::table('medical_catalogs')->insert($batch);
                    $n += count($batch);
                    $batch = [];
                }
            }
            if ($batch) {
                DB::table('medical_catalogs')->insert($batch);
                $n += count($batch);
            }
            fclose($fh);
            $this->command?->info("MedicalCatalogsSeeder: {$type} → {$n} códigos.");
        }
    }
}
