<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Los índices de la revisión de rendimiento del 23-nov-2026 existen y cubren las columnas que
 * filtran la lista de trabajo, el expediente y el tablero (`studies.status`, `studies.study_date`)
 * y el corte del día (`payments.created_at`).
 */
class StudiesAndPaymentsIndexesTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, list<string>> nombre => columnas */
    private function indices(string $tabla): array
    {
        return collect(Schema::getIndexes($tabla))->mapWithKeys(fn ($i) => [$i['name'] => $i['columns']])->all();
    }

    public function test_studies_tiene_indices_de_estado_y_fecha(): void
    {
        $indices = $this->indices('studies');

        $this->assertSame(['status', 'study_date'], $indices['studies_status_study_date_index'] ?? null);
        $this->assertSame(['study_date'], $indices['studies_study_date_index'] ?? null);
    }

    public function test_payments_tiene_indice_de_fecha(): void
    {
        $this->assertSame(['created_at'], $this->indices('payments')['payments_created_at_index'] ?? null);
    }

    public function test_los_nombres_caben_en_mysql(): void
    {
        foreach (['studies_status_study_date_index', 'studies_study_date_index', 'payments_created_at_index'] as $nombre) {
            $this->assertLessThanOrEqual(64, strlen($nombre));
        }
    }
}
