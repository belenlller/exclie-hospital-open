<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Visitas a la demostración (seguimiento comercial). ADITIVA: tabla nueva, sin tocar ninguna
 * existente. Una fila = una visita (sesión de navegación con menos de 30 min de silencio).
 * No guarda datos clínicos: módulos por sección (sin parámetros) y códigos de QR de ejemplo.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('demo_visits')) {
            return;
        }

        Schema::create('demo_visits', function (Blueprint $table) {
            $table->id();
            $table->uuid('visitor_id');
            // Cuenta demo con la que entró (la última); null mientras no inicia sesión.
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('user_email')->nullable();
            $table->string('role', 80)->nullable();
            $table->json('roles')->nullable();
            $table->string('ip', 45)->nullable();
            $table->string('browser', 40)->nullable();
            $table->string('os', 40)->nullable();
            $table->string('device', 20)->nullable();
            $table->timestamp('started_at')->index();
            $table->timestamp('last_seen_at');
            $table->timestamp('logged_in_at')->nullable();
            $table->unsignedInteger('page_count')->default(0);
            $table->json('modules')->nullable();
            $table->json('documents')->nullable();
            $table->timestamps();

            $table->index(['visitor_id', 'last_seen_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('demo_visits');
    }
};
