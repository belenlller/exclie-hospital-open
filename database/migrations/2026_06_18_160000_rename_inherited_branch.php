<?php

use Illuminate\Database\Migrations\Migration;

/**
 * Sin efecto.
 *
 * En el sistema del que nació este repositorio renombraba una unidad de otra instalación. En
 * una instalación nueva esa unidad no existe, así que la migración no hace nada.
 */
return new class extends Migration
{
    public function up(): void
    {
        // no-op (ver cabecera)
    }

    public function down(): void
    {
        // no-op
    }
};
