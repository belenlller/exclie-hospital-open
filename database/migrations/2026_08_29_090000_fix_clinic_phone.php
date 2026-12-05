<?php

use Illuminate\Database\Migrations\Migration;

/**
 * Sin efecto en una instalación nueva.
 *
 * Corregía el teléfono del membrete de una instalación anterior. El teléfono de cada
 * instalación se captura en Configuración → Datos de la empresa.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Sin efecto aquí: ver la nota de neutralización arriba.
    }

    public function down(): void
    {
        // no-op
    }
};
