<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ÍNDICES PARA LAS PANTALLAS PRINCIPALES (revisión de rendimiento, 23-nov-2026). Solo aditiva.
 *
 * La lista de trabajo, el expediente (Interpretations) y el tablero filtran `studies` por
 * `status` y por `study_date`, y el corte del día suma `payments` por `created_at`
 * (`WorklistController.php:103-166`, `InterpretationController.php:95-128`,
 * `DashboardWidgetService.php:52-73`). Ninguna de esas columnas tenía índice: con los datos de
 * la demo no se nota, con el volumen de un hospital cada carga recorre la tabla completa.
 *
 * No borra ni renombra nada; cada índice se crea solo si falta (idempotente) y los nombres
 * miden menos de 64 caracteres (MySQL 8.4).
 */
return new class extends Migration
{
    /** @var array<string, array{0: string, 1: list<string>}> nombre => [tabla, columnas] */
    private const INDICES = [
        'studies_status_study_date_index' => ['studies', ['status', 'study_date']],
        'studies_study_date_index' => ['studies', ['study_date']],
        'payments_created_at_index' => ['payments', ['created_at']],
    ];

    public function up(): void
    {
        foreach (self::INDICES as $nombre => [$tabla, $columnas]) {
            if (! Schema::hasTable($tabla) || ! Schema::hasColumns($tabla, $columnas) || $this->indiceExiste($tabla, $nombre)) {
                continue;
            }
            Schema::table($tabla, fn (Blueprint $table) => $table->index($columnas, $nombre));
        }
    }

    public function down(): void
    {
        foreach (self::INDICES as $nombre => [$tabla]) {
            if (Schema::hasTable($tabla) && $this->indiceExiste($tabla, $nombre)) {
                Schema::table($tabla, fn (Blueprint $table) => $table->dropIndex($nombre));
            }
        }
    }

    /** ¿Existe el índice? Se pregunta al esquema, no se asume por el driver. */
    private function indiceExiste(string $tabla, string $nombre): bool
    {
        foreach (Schema::getIndexes($tabla) as $indice) {
            if (($indice['name'] ?? null) === $nombre) {
                return true;
            }
        }

        return false;
    }
};
