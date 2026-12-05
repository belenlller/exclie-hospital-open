<?php

namespace Database\Seeders;

use App\Models\Material;
use App\Models\Modality;
use App\Models\Payer;
use App\Models\PriceList;
use App\Models\StudyType;
use Illuminate\Database\Seeder;

/**
 * Catálogo quirúrgico (CR multimodal): modalidad Cirugía + servicios demo con
 * precios y BOM de insumos. **Idempotente** (firstOrCreate): corre en prod de
 * pruebas con SEED_CATALOGS=true sin duplicar. Sin PHI.
 */
class SurgicalCatalogSeeder extends Seeder
{
    public function run(): void
    {
        // 1. Modalidad Cirugía (la "modalidad" multimodal: QX junto a TAC/RM/RX/USG).
        $qx = Modality::firstOrCreate(['code' => 'QX'], ['name' => 'Cirugía']);

        // 2. Insumos base (kardex) para poder armar BOMs demo.
        $materials = [];
        foreach ([
            // ── VACÍO DESDE EL 02-sep-2026 ──────────────────────────────────────────
            // Aquí vivían cinco insumos de demostración (guantes, gasas, jeringa, sutura,
            // lidocaína), sembrados para que Inventarios no naciera en blanco. La clínica
            // entregó su catálogo REAL —403 insumos, el catálogo de insumos de la clínica— y pidió
            // sustituir el anterior.
            //
            // La lista se deja vacía en vez de borrar el bloque: este seeder corre en CADA
            // arranque, así que si los nombres volvieran aquí, volverían los insumos, y la
            // migración que los retiró ya no se ejecutaría otra vez para limpiarlos.
            //
            // El BOM de abajo está protegido con `isset()`: sin materiales sembrados,
            // simplemente no se ata ninguna receta, y no truena.
        ] as $m) {
            $materials[$m['name']] = Material::firstOrCreate(
                ['name' => $m['name']],
                [...$m, 'min_quantity' => 5, 'active' => true],
            );
        }

        // 3. Servicios quirúrgicos demo + precio "Público en General" + BOM.
        $publico = Payer::where('name', 'like', '%Público%')->first() ?? Payer::first();

        // Vistas fotográficas y plan de seguimiento estándar por familia (corta estancia).
        $facePhotos = ['Frontal', 'Oblicua derecha', 'Oblicua izquierda', 'Lateral derecha', 'Lateral izquierda'];
        $breastPhotos = ['Frontal (AP)', 'Oblicua derecha', 'Oblicua izquierda', 'Lateral derecha', 'Lateral izquierda'];
        $planCorto = [['day' => 1, 'label' => 'Llamada de enfermería 24-48 h'], ['day' => 7, 'label' => 'Retiro de puntos / férula'], ['day' => 30, 'label' => 'Control 1 mes + fotos'], ['day' => 90, 'label' => 'Control 3 meses + fotos + NPS']];
        $planImplantes = [['day' => 1, 'label' => 'Llamada de enfermería 24-48 h'], ['day' => 7, 'label' => 'Retiro de puntos'], ['day' => 30, 'label' => 'Control 1 mes + fotos'], ['day' => 90, 'label' => 'Control 3 meses + fotos + NPS (BREAST-Q)'], ['day' => 365, 'label' => 'Control anual de implantes']];

        $consentRino = 'Declaro que se me explicó el procedimiento de rinoplastia funcional, sus objetivos, beneficios, riesgos y posibles complicaciones (sangrado, infección, cambios de sensibilidad, necesidad de cirugía de revisión, resultado estético no garantizado) y las alternativas de tratamiento. He resuelto mis dudas y autorizo el procedimiento y la anestesia.';
        $consentBlefaro = 'Declaro que se me explicó la blefaroplastia, sus beneficios y riesgos (asimetría, ojo seco, lagoftalmos, quemosis, cicatriz visible, necesidad de retoque) y sus alternativas. Autorizo libremente el procedimiento y la anestesia.';
        $consentLipo = 'Declaro que se me explicó la liposucción, sus beneficios y riesgos (irregularidades del contorno, seromas, cambios de sensibilidad, riesgo tromboembólico, límites de volumen de seguridad) y sus alternativas. Autorizo libremente el procedimiento y la anestesia.';
        $consentAumento = 'Declaro que se me explicó el aumento mamario con implantes, sus beneficios y riesgos (contractura capsular, ruptura o rotación, cambios de sensibilidad del pezón, interferencia con la lactancia y con la mamografía, necesidad probable de cirugías futuras). Se me entregará una tarjeta de implante con la identificación única de cada dispositivo, además del checklist de decisión informada de implantes que firmo por separado. Autorizo libremente el procedimiento y la anestesia.';

        $services = [
            ['name' => 'Blefaroplastia superior', 'price' => 18500.00,
                'consent' => $consentBlefaro, 'photos' => $facePhotos, 'plan' => $planCorto,
                'bom' => ['Guantes estériles par' => 4, 'Gasas estériles 10x10' => 2, 'Sutura nylon 4-0' => 2, 'Lidocaína 2% 50 ml' => 1]],
            ['name' => 'Rinoplastia funcional', 'price' => 45000.00,
                'consent' => $consentRino, 'photos' => array_merge($facePhotos, ['Base nasal', 'Sonriendo']), 'plan' => $planCorto,
                'bom' => ['Guantes estériles par' => 6, 'Gasas estériles 10x10' => 4, 'Sutura nylon 4-0' => 3]],
            ['name' => 'Aumento mamario con implantes', 'price' => 78000.00,
                'consent' => $consentAumento, 'photos' => $breastPhotos, 'plan' => $planImplantes,
                'bom' => ['Guantes estériles par' => 8, 'Gasas estériles 10x10' => 8, 'Sutura nylon 4-0' => 4, 'Jeringa 10 ml' => 2]],
            ['name' => 'Liposucción de abdomen', 'price' => 52000.00,
                'consent' => $consentLipo, 'photos' => ['Frontal', 'Oblicua derecha', 'Oblicua izquierda', 'Lateral derecha', 'Lateral izquierda', 'Posterior'], 'plan' => $planCorto,
                'bom' => ['Guantes estériles par' => 6, 'Gasas estériles 10x10' => 6, 'Jeringa 10 ml' => 4]],
            ['name' => 'Retiro de puntos / curación menor', 'price' => 450.00,
                'consent' => null, 'photos' => [], 'plan' => [],
                'bom' => ['Guantes estériles par' => 1, 'Gasas estériles 10x10' => 1]],
        ];

        foreach ($services as $svc) {
            $studyType = StudyType::firstOrCreate(
                ['name' => $svc['name'], 'modality_id' => $qx->id],
                ['is_interpretable' => false, 'active' => true], // la cirugía no lleva "interpretación" radiológica
            );
            // White label clínico por servicio (plantillas): consentimiento, fotos y seguimiento.
            $studyType->update([
                'consent_template' => $svc['consent'],
                'photo_views' => $svc['photos'],
                'followup_plan' => $svc['plan'],
            ]);

            if ($publico) {
                PriceList::firstOrCreate(
                    ['study_type_id' => $studyType->id, 'payer_id' => $publico->id],
                    ['price' => $svc['price']],
                );
            }

            // BOM (sync sin detach para no pisar ajustes manuales del administrador).
            $attach = [];
            foreach ($svc['bom'] as $materialName => $qty) {
                if (isset($materials[$materialName])) {
                    $attach[$materials[$materialName]->id] = ['quantity' => $qty];
                }
            }
            $studyType->materials()->syncWithoutDetaching($attach);
        }
    }
}
