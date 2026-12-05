<?php

namespace Database\Seeders;

use App\Models\BloodUnit;
use App\Models\Patient;
use App\Models\TransfusionRequest;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Inventario DEMO del Banco de Sangre + una solicitud pendiente de
 * reserva (para demostrar el flujo FEFO en vivo). Idempotente por donor_code.
 */
class HospitalBloodBankSeeder extends Seeder
{
    public function run(): void
    {
        if (BloodUnit::exists()) {
            return;
        }

        // Inventario variado; caducidades escalonadas para que se vea el FEFO
        // y el aviso de "caduca pronto".
        $units = [
            ['eritrocitos', 'O+', 12, 30], ['eritrocitos', 'O+', 20, 38],
            ['eritrocitos', 'O-', 8, 25], ['eritrocitos', 'A+', 15, 33],
            ['eritrocitos', 'A+', 28, 40], ['eritrocitos', 'B+', 5, 18],
            ['plasma', 'O+', 40, 320], ['plasma', 'A+', 55, 300], ['plasma', 'AB+', 30, 340],
            ['plaquetas', 'O+', 1, 4], ['plaquetas', 'A+', 2, 3],
            ['crioprecipitado', 'O+', 60, 300],
        ];
        foreach ($units as $i => [$comp, $type, $ageDays, $shelfLeft]) {
            BloodUnit::create([
                'component' => $comp,
                'blood_type' => $type,
                'donor_code' => sprintf('DON-2026-%04d', 100 + $i),
                'collected_at' => now()->subDays($ageDays)->toDateString(),
                'expires_at' => now()->addDays($shelfLeft)->toDateString(),
                'status' => 'disponible',
            ]);
        }

        // Solicitud pendiente (el demo la reserva en vivo con un clic).
        $patient = Patient::orderBy('id')->first();
        $medico = User::where('email', 'medico@his.test')->first() ?? User::first();
        if ($patient) {
            TransfusionRequest::firstOrCreate(
                ['patient_id' => $patient->id, 'component' => 'eritrocitos', 'status' => 'solicitada'],
                [
                    'blood_type' => 'O+',
                    'units_requested' => 2,
                    'urgency' => 'urgente',
                    'reason' => 'Anemia aguda posquirúrgica: Hb 6.8 g/dL sintomática (taquicardia, lipotimia).',
                    'requested_by' => $medico?->id,
                ],
            );
        }
    }
}
