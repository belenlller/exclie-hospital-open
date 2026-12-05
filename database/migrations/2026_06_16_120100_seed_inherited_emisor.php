<?php

use Illuminate\Database\Migrations\Migration;

/**
 * Sin efecto.
 *
 * En el sistema del que nació este repositorio sembraba el emisor de otra instalación. Se
 * dejó vacía para que ninguna instalación nueva lo vuelva a crear. El emisor de una
 * instalación nueva lo siembra `2026_07_01_000000_seed_demo_emisor` y, como red de
 * seguridad, `2026_08_28_190010_ensure_root_emisor`.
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
