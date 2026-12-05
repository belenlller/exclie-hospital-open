<?php

use App\Models\Setting;
use Illuminate\Database\Migrations\Migration;

/**
 * One-shot: deja ACTIVOS los flags del módulo quirúrgico para revisión manual (Puntos 1-3).
 * Corre una sola vez; si después se apagan desde /configuracion, quedan apagados.
 */
return new class extends Migration
{
    public function up(): void
    {
        Setting::set('quirofano_enabled', true);
        Setting::set('expediente_qx_enabled', true);
        Setting::set('inventario_avanzado_enabled', true);
    }

    public function down(): void
    {
        // No revertimos flags de configuración.
    }
};
