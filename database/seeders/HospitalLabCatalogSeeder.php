<?php

namespace Database\Seeders;

use App\Enums\StudyStatus;
use App\Models\Analyte;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\ReferenceRange;
use App\Models\Result;
use App\Models\Study;
use App\Models\StudyType;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Catálogo de ANALITOS + RANGOS DE REFERENCIA por edad/sexo para los
 * servicios de Laboratorio sembrados en HospitalDepartmentsSeeder, portado del seeder
 * verificado del LIS de la familia (LOINC/UCUM reales, NOM-024/SIRES; valores curados
 * representativos, no un set certificado). Además siembra una ORDEN DEMO con
 * resultados capturados (vía Result::recordForStudy → versionado inmutable) para
 * que la bandera fuera-de-rango se vea EN VIVO en /studies/{id}/capturar.
 *
 * Idempotente: firstOrCreate por (study_type, analito) y por (analito, sexo, banda
 * de edad); la orden demo se ancla por las notas del estudio.
 */
class HospitalLabCatalogSeeder extends Seeder
{
    /** ≈18 años en días: límite inferior de los rangos de adulto. */
    private const ADULT = 6570;

    public function run(): void
    {
        $this->seedCatalog();
        $this->seedDemoOrder();
    }

    private function seedCatalog(): void
    {
        // study_type (nombre sembrado en HospitalDepartmentsSeeder) => analitos.
        // Rango: sex, low, high (null = lado abierto), age (= age_min_days).
        $catalog = [
            'Biometría hemática completa' => [
                ['name' => 'Hemoglobina', 'loinc' => '718-7', 'ucum' => 'g/dL', 'decimals' => 1, 'ranges' => [
                    ['sex' => 'M', 'low' => 13.5, 'high' => 17.5],
                    ['sex' => 'F', 'low' => 12.0, 'high' => 15.5],
                ]],
                ['name' => 'Hematocrito', 'loinc' => '4544-3', 'ucum' => '%', 'decimals' => 1, 'ranges' => [
                    ['sex' => 'M', 'low' => 41.0, 'high' => 53.0],
                    ['sex' => 'F', 'low' => 36.0, 'high' => 46.0],
                ]],
                ['name' => 'Leucocitos', 'loinc' => '6690-2', 'ucum' => '10*3/uL', 'decimals' => 1, 'ranges' => [
                    ['sex' => 'any', 'low' => 4.5, 'high' => 11.0],
                ]],
                ['name' => 'Plaquetas', 'loinc' => '777-3', 'ucum' => '10*3/uL', 'decimals' => 0, 'ranges' => [
                    ['sex' => 'any', 'low' => 150, 'high' => 450],
                ]],
            ],
            'Química sanguínea (6 elementos)' => [
                ['name' => 'Glucosa en ayuno', 'loinc' => '1558-6', 'ucum' => 'mg/dL', 'decimals' => 0, 'ranges' => [
                    ['sex' => 'any', 'low' => 70, 'high' => 99],
                ]],
                ['name' => 'Urea', 'loinc' => '3091-6', 'ucum' => 'mg/dL', 'decimals' => 0, 'ranges' => [
                    ['sex' => 'any', 'low' => 17, 'high' => 49],
                ]],
                ['name' => 'Creatinina', 'loinc' => '2160-0', 'ucum' => 'mg/dL', 'decimals' => 2, 'ranges' => [
                    ['sex' => 'M', 'low' => 0.7, 'high' => 1.3],
                    ['sex' => 'F', 'low' => 0.6, 'high' => 1.1],
                ]],
                ['name' => 'Ácido úrico', 'loinc' => '3084-1', 'ucum' => 'mg/dL', 'decimals' => 1, 'ranges' => [
                    ['sex' => 'M', 'low' => 3.5, 'high' => 7.2],
                    ['sex' => 'F', 'low' => 2.6, 'high' => 6.0],
                ]],
                ['name' => 'Colesterol total', 'loinc' => '2093-3', 'ucum' => 'mg/dL', 'decimals' => 0, 'ranges' => [
                    ['sex' => 'any', 'low' => null, 'high' => 200],
                ]],
                ['name' => 'Triglicéridos', 'loinc' => '2571-8', 'ucum' => 'mg/dL', 'decimals' => 0, 'ranges' => [
                    ['sex' => 'any', 'low' => null, 'high' => 150],
                ]],
            ],
            'Examen general de orina' => [
                ['name' => 'Densidad urinaria', 'loinc' => '5811-5', 'ucum' => '{ratio}', 'decimals' => 3, 'ranges' => [
                    ['sex' => 'any', 'low' => 1.005, 'high' => 1.030],
                ]],
                ['name' => 'pH urinario', 'loinc' => '5803-2', 'ucum' => 'pH', 'decimals' => 1, 'ranges' => [
                    ['sex' => 'any', 'low' => 4.5, 'high' => 8.0],
                ]],
            ],
            'Perfil lipídico' => [
                ['name' => 'Colesterol total', 'loinc' => '2093-3', 'ucum' => 'mg/dL', 'decimals' => 0, 'ranges' => [
                    ['sex' => 'any', 'low' => null, 'high' => 200],
                ]],
                // HDL: mientras más alto mejor → sin cota superior; piso por sexo.
                ['name' => 'Colesterol HDL', 'loinc' => '2085-9', 'ucum' => 'mg/dL', 'decimals' => 0, 'ranges' => [
                    ['sex' => 'M', 'low' => 40, 'high' => null],
                    ['sex' => 'F', 'low' => 50, 'high' => null],
                ]],
                ['name' => 'Colesterol LDL', 'loinc' => '2089-1', 'ucum' => 'mg/dL', 'decimals' => 0, 'ranges' => [
                    ['sex' => 'any', 'low' => null, 'high' => 100],
                ]],
                ['name' => 'Triglicéridos', 'loinc' => '2571-8', 'ucum' => 'mg/dL', 'decimals' => 0, 'ranges' => [
                    ['sex' => 'any', 'low' => null, 'high' => 150],
                ]],
            ],
            'Hemoglobina glucosilada (HbA1c)' => [
                ['name' => 'Hemoglobina glucosilada (HbA1c)', 'loinc' => '4548-4', 'ucum' => '%', 'decimals' => 1, 'ranges' => [
                    ['sex' => 'any', 'low' => 4.0, 'high' => 5.6],
                ]],
            ],
        ];

        foreach ($catalog as $studyTypeName => $analytes) {
            $studyType = StudyType::where('name', $studyTypeName)->first();
            if ($studyType === null) {
                continue; // servicio no sembrado: no fabricar catálogo
            }

            foreach ($analytes as $a) {
                $analyte = Analyte::firstOrCreate(
                    ['study_type_id' => $studyType->id, 'name' => $a['name']],
                    ['loinc_code' => $a['loinc'], 'unit_ucum' => $a['ucum'], 'decimals' => $a['decimals'], 'active' => true],
                );
                foreach ($a['ranges'] as $r) {
                    ReferenceRange::firstOrCreate(
                        ['analyte_id' => $analyte->id, 'sex' => $r['sex'], 'age_min_days' => self::ADULT, 'age_max_days' => null],
                        ['low' => $r['low'], 'high' => $r['high'], 'unit_ucum' => $a['ucum'], 'active' => true],
                    );
                }
            }
        }
    }

    /**
     * Orden DEMO de laboratorio (BH + QS6) con resultados capturados: banderas
     * L/H/normal visibles en la captura. Sexo/edad los deriva recordForStudy()
     * del expediente — por eso la paciente demo lleva gender + birth_date.
     */
    private function seedDemoOrder(): void
    {
        $bh = StudyType::where('name', 'Biometría hemática completa')->first();
        $qs = StudyType::where('name', 'Química sanguínea (6 elementos)')->first();
        if (! $bh || ! $qs || Study::where('notes', 'like', '%DEMO laboratorio LIS%')->exists()) {
            return;
        }

        $patient = Patient::firstOrCreate(
            ['first_name' => 'Laura', 'paternal_last_name' => 'Demo', 'maternal_last_name' => 'Laboratorio'],
            [
                'gender' => 'F', 'birth_date' => '1988-04-12', 'state' => 'Chihuahua',
                'municipality' => 'Chihuahua', 'phone_primary' => '6140000002',
            ],
        );

        $study = Study::create([
            'patient_id' => $patient->id,
            'branch_id' => \App\Models\Branch::first()?->id,
            'payer_id' => Payer::where('name', 'Público en General')->first()?->id,
            'study_date' => now(),
            'status' => StudyStatus::EN_PROCESO,
            'notes' => 'DEMO laboratorio LIS — BH + QS con banderas de referencia.',
        ]);
        $study->studyTypes()->syncWithoutDetaching(array_filter([$bh->id, $qs->id]));

        $quimico = User::first();
        $values = [
            'Hemoglobina' => 10.9,        // F 12.0–15.5 → BAJA (L)
            'Hematocrito' => 33.8,        // F 36–46 → BAJA (L)
            'Leucocitos' => 12.4,         // 4.5–11 → ALTA (H)
            'Plaquetas' => 265,           // normal
            'Glucosa en ayuno' => 118,    // 70–99 → ALTA (H)
            'Creatinina' => 0.84,         // normal
        ];
        foreach ($values as $name => $value) {
            $analyte = Analyte::where('name', $name)
                ->whereIn('study_type_id', [$bh->id, $qs->id])->first();
            if ($analyte) {
                Result::recordForStudy($study, $analyte->id, [
                    'value_num' => $value,
                    'unit_ucum' => $analyte->unit_ucum,
                ], $quimico);
            }
        }
    }
}
