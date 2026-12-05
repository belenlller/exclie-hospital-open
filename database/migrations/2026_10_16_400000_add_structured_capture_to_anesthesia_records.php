<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Captura estructurada del registro anestésico según los formatos de la clínica
 * (NOM-006-SSA3-2011): valoración pre-anestésica (p.10) y hoja trans-operatoria (p.19).
 *
 * Aditiva: columnas JSON nulas. Los registros existentes quedan con los campos nuevos vacíos
 * y sus impresos siguen saliendo igual. Estructura de cada columna en AnesthesiaRecord::CATALOG.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('anesthesia_records', function (Blueprint $table) {
            // Valoración pre-anestésica: último alimento, interrogatorio, exploración, labs,
            // vía aérea (Patil-Aldrete, intubación difícil), ASA E/U, Goldman, RAQ, plan.
            $table->json('pre_eval')->nullable();
            // Pre-inducción, monitoreo, posición, anestesia general y regional.
            $table->json('trans_setup')->nullable();
            // Gráfica cada 5 min: [{t, temp, ta_sys, ta_dia, pulso, fr, spo2, fio2, etco2, bis, vt, vfr, paw, peep, ie, modo}]
            $table->json('vitals')->nullable();
            // Fármacos, soluciones y hemocomponentes con hora: [{t, kind, name, dose, route}]
            $table->json('agents')->nullable();
            // Balance: {cristaloides, coloides, hemocomponentes, egresos} (ml). Ingresos totales,
            // sangrado y diuresis siguen en fluids_ml / blood_loss_ml / urine_ml.
            $table->json('balance')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('anesthesia_records', function (Blueprint $table) {
            $table->dropColumn(['pre_eval', 'trans_setup', 'vitals', 'agents', 'balance']);
        });
    }
};
