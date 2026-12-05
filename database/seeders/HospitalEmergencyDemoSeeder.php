<?php

namespace Database\Seeders;

use App\Models\EmergencyVisit;
use App\Models\Patient;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Visitas DEMO de Urgencias para el tablero de triage: una crítica
 * en atención, una emergencia en espera, una sin triage recién llegada y una
 * alta del día. Idempotente (ancla por motivo + día).
 */
class HospitalEmergencyDemoSeeder extends Seeder
{
    public function run(): void
    {
        $patients = Patient::orderBy('id')->limit(4)->get();
        $medico = User::where('email', 'medico@his.test')->first() ?? User::first();
        if ($patients->count() < 2 || EmergencyVisit::whereDate('arrived_at', today())->exists()) {
            return;
        }

        $branch = \App\Models\Branch::first();
        $rows = [
            [
                'chief_complaint' => 'Dolor torácico opresivo de 40 minutos, irradiado a brazo izquierdo, diaforesis.',
                'triage_level' => 1, 'status' => 'atencion',
                'vital_ta' => '150/95', 'vital_fc' => 118, 'vital_fr' => 24, 'vital_temp' => 36.4, 'vital_spo2' => 91,
                'minutos' => 55,
            ],
            [
                'chief_complaint' => 'Crisis asmática: disnea y sibilancias desde la madrugada, sin respuesta a salbutamol.',
                'triage_level' => 2, 'status' => 'espera',
                'vital_ta' => '128/82', 'vital_fc' => 104, 'vital_fr' => 28, 'vital_temp' => 37.0, 'vital_spo2' => 92,
                'minutos' => 25,
            ],
            [
                'chief_complaint' => 'Herida cortante en mano derecha con vidrio; sangrado controlado con presión.',
                'triage_level' => 3, 'status' => 'espera',
                'vital_ta' => '118/76', 'vital_fc' => 88, 'vital_fr' => 17, 'vital_temp' => 36.7, 'vital_spo2' => 98,
                'minutos' => 12,
            ],
            [
                'chief_complaint' => 'Llegada reciente: fiebre y malestar general de 2 días.',
                'triage_level' => null, 'status' => 'espera', 'minutos' => 4,
            ],
        ];

        foreach ($rows as $i => $row) {
            $patient = $patients[$i % $patients->count()];
            EmergencyVisit::create([
                'patient_id' => $patient->id,
                'branch_id' => $branch?->id,
                'arrived_at' => now()->subMinutes($row['minutos']),
                'chief_complaint' => $row['chief_complaint'],
                'triage_level' => $row['triage_level'],
                'triage_at' => $row['triage_level'] ? now()->subMinutes($row['minutos'] - 3) : null,
                'triage_by' => $row['triage_level'] ? $medico?->id : null,
                'vital_ta' => $row['vital_ta'] ?? null,
                'vital_fc' => $row['vital_fc'] ?? null,
                'vital_fr' => $row['vital_fr'] ?? null,
                'vital_temp' => $row['vital_temp'] ?? null,
                'vital_spo2' => $row['vital_spo2'] ?? null,
                'status' => $row['status'],
                'attended_by' => $row['status'] === 'atencion' ? $medico?->id : null,
                'attention_started_at' => $row['status'] === 'atencion' ? now()->subMinutes(10) : null,
            ]);
        }
    }
}
