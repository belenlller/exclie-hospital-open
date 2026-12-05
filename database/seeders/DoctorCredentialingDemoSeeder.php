<?php

namespace Database\Seeders;

use App\Models\Doctor;
use Illuminate\Database\Seeder;

/**
 * Médicos credencializados DEMO (§3 de la spec de la clínica) — uno por cada una de las tres
 * clasificaciones, para que la pantalla no nazca vacía y se vea el filtro funcionando.
 *
 * ⚠️ Todo lo de aquí es INVENTADO y está marcado como tal en el propio dato: las cédulas
 * profesionales son de personas reales y no se copian de ningún registro, así que las de este
 * seeder llevan el prefijo `FICTICIA-`. Si algún día aparece un número que parezca una cédula
 * de verdad en este archivo, es un error y hay que borrarlo.
 *
 * 🔴 NO se siembran datos bancarios ni fiscales, ni siquiera falsos. Un CLABE de mentira en la
 * base es un CLABE que alguien va a creerse y va a usar para pagar; y el día que este repo se
 * abra como demo, un campo bancario poblado es lo primero que se lee como un descuido real.
 *
 * Idempotente LÍNEA A LÍNEA (`firstOrCreate` por nombre + relleno solo de lo credencial):
 * correrlo dos veces no duplica y no pisa lo que la clínica haya capturado a mano.
 */
class DoctorCredentialingDemoSeeder extends Seeder
{
    public function run(): void
    {
        $demo = [
            [
                'name' => 'Dra. Fabiola Reséndiz Barraza',
                'doctor_type' => 'especialista',
                'specialty' => 'Cirugía plástica y reconstructiva',
                'professional_id' => 'FICTICIA-10000001',
                'specialty_license' => 'FICTICIA-20000001',
                'university' => 'Universidad Autónoma de Chihuahua',
                'council' => 'Consejo Mexicano de Cirugía Plástica (demo)',
                'council_expires_on' => now()->addYears(2)->format('Y-m-d'),
            ],
            [
                'name' => 'Dr. Ismael Carrasco Peña',
                'doctor_type' => 'general',
                'specialty' => 'Medicina general',
                'professional_id' => 'FICTICIA-10000002',
                'specialty_license' => null,
                'university' => 'Universidad Autónoma de Chihuahua',
                'council' => null,
                'council_expires_on' => null,
            ],
            [
                'name' => 'Dr. Aldo Terrazas Villalobos',
                'doctor_type' => 'anestesiologo',
                'specialty' => 'Anestesiología',
                'professional_id' => 'FICTICIA-10000003',
                'specialty_license' => 'FICTICIA-20000003',
                'university' => 'Universidad Nacional Autónoma de México',
                'council' => 'Consejo Mexicano de Anestesiología (demo)',
                // Vencida a propósito: la pantalla tiene que poder enseñar el caso malo,
                // que es justo el que una revisión levanta primero.
                'council_expires_on' => now()->subMonths(3)->format('Y-m-d'),
            ],
        ];

        foreach ($demo as $fila) {
            $medico = Doctor::firstOrCreate(
                ['name' => $fila['name']],
                ['active' => true],
            );

            // Solo se rellena lo que siga vacío: si alguien ya capturó la ficha real de
            // este médico, el seeder no la pisa al volver a correr.
            $pendientes = [];
            foreach (['doctor_type', 'specialty', 'professional_id', 'specialty_license', 'university', 'council', 'council_expires_on'] as $campo) {
                $actual = $medico->getAttribute($campo);
                // `doctor_type` tiene default en la BD: "sin capturar" aquí es el default.
                $vacio = $campo === 'doctor_type'
                    ? in_array($actual, [null, '', 'especialista'], true)
                    : blank($actual);

                if ($vacio && $fila[$campo] !== null) {
                    $pendientes[$campo] = $fila[$campo];
                }
            }

            if ($pendientes !== []) {
                $medico->update($pendientes);
            }
        }
    }
}
