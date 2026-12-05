<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * MOTIVO POR EL QUE SE DEJÓ PASAR UNA CIRUGÍA CON SALDO.
 *
 * Hallado en el beta test: «Confirmar paciente (ayuno + financiero)» marcaba las tres
 * verificaciones con un clic, sin preguntar y **sin mirar el estado de cobro**. Una cirugía con
 * $38,000 pendientes quedaba registrada como «financiero OK». Eso no es un checklist: es un botón
 * con nombre de checklist, y deja en el expediente una afirmación falsa.
 *
 * Dejar pasar a una paciente con saldo es una decisión legítima y frecuente —«paga al egreso»,
 * convenio, cortesía—, pero es una DECISIÓN, y tiene que tener dueño y motivo. Esta columna guarda
 * el motivo; quién y cuándo ya viven en `confirmed_by`/`confirmed_at` y en la bitácora.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('surgeries', function (Blueprint $table) {
            $table->string('financial_exception_reason', 200)->nullable()->after('financial_ok');
        });
    }

    public function down(): void
    {
        Schema::table('surgeries', function (Blueprint $table) {
            $table->dropColumn('financial_exception_reason');
        });
    }
};
