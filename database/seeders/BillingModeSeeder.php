<?php

namespace Database\Seeders;

use App\Models\StudyType;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * F2 · Enciende la CUENTA DESGLOSADA en los servicios que ya tienen plantilla de cargos
 * hospitalarios (la siembra F1). Así cobra la clínica esas cirugías: insumos + medicamentos +
 * cargos, no un precio de paquete.
 *
 * IDEMPOTENTE y respetuoso: solo pasa de `paquete` a `desglosada`, y NUNCA toca un servicio cuyo
 * modo cambió una persona (`billing_mode_manual`). Correrlo dos veces no hace nada nuevo.
 */
class BillingModeSeeder extends Seeder
{
    public function run(): void
    {
        $conPlantilla = DB::table('study_type_hospital_charges')->distinct()->pluck('study_type_id');

        $n = StudyType::whereIn('id', $conPlantilla)
            ->where('billing_mode', 'paquete')
            ->where('billing_mode_manual', false)
            ->update(['billing_mode' => 'desglosada']);

        $this->command?->info("BillingModeSeeder: {$n} servicio(s) pasan a cuenta desglosada.");
    }
}
