<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('prescriptions', function (Blueprint $table) {
            // Hoja de Indicaciones al alta (fusionada aquí, no como pestaña aparte): dieta,
            // actividad, cuidado de herida, signos de alarma, próxima cita, contacto de urgencia.
            $table->json('discharge_instructions')->nullable()->after('indications');
        });
    }

    public function down(): void
    {
        Schema::table('prescriptions', function (Blueprint $table) {
            $table->dropColumn('discharge_instructions');
        });
    }
};
