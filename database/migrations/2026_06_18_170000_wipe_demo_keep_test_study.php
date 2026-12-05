<?php

use Illuminate\Database\Migrations\Migration;

/**
 * NO-OP a propósito.
 *
 * Iba a limpiar los datos de demostración de una instalación anterior. Se neutralizó antes de
 * correr para que ningún despliegue ni `migrate:fresh` futuro dispare un borrado por
 * accidente. Una limpieza de datos, si hace falta, va en una migración nueva y revisada.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Intencionalmente vacío.
    }

    public function down(): void
    {
        //
    }
};
