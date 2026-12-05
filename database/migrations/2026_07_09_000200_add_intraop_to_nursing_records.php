<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Registro de Enfermería en el Transoperatorio (NOM-004-SSA3-2012): conteo de material textil
 * (gasas/compresas/cotonoides, pre/1ra/2da/final), conteo de instrumental, validación de
 * esterilización, eventos adversos transoperatorios y entrega de turno. Detalle granular opcional
 * que complementa —no reemplaza— el pase/falla de "conteo" del checklist de cirugía segura
 * (fuente única de verdad del hard-stop). Ver BETA-TEST-SONNET5.md.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('nursing_records', function (Blueprint $table) {
            $table->json('intraop')->nullable()->after('scales');
        });
    }

    public function down(): void
    {
        Schema::table('nursing_records', function (Blueprint $table) {
            $table->dropColumn('intraop');
        });
    }
};
