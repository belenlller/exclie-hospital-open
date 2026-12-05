<?php

namespace Tests\Feature;

use App\Domain\Ai\Services\InsuranceReportService;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Con el disco de uploads `local` (instalación propia del hospital, desarrollo) la clave del informe
 * apunta al MISMO archivo que fillPdf acaba de generar: lo subía sobre sí mismo y luego borraba «la
 * copia», y el informe quedaba sin PDF (404 al descargar). Visto al grabar el video demo, 28-oct-2026.
 * En Cloud Run el disco es GCS y no pasaba.
 */
class InsuranceReportLocalDiskTest extends TestCase
{
    public function test_con_disco_local_el_pdf_generado_no_se_borra(): void
    {
        if (! Process::run(['python3', '-c', 'import pypdf'])->successful()) {
            $this->markTestSkipped('Sin python3 + pypdf (los instala el Dockerfile).');
        }
        config(['filesystems.uploads_disk' => 'local']);

        $ruta = app(InsuranceReportService::class)->fillPdf('Chubb', ['Nombre del Paciente' => 'Prueba Demo'], 999999);

        $disk = Storage::disk('local');
        $key = InsuranceReportService::diskKey($ruta);
        try {
            $this->assertTrue($disk->exists($key), 'El PDF generado se borró del disco local.');
            $this->assertStringStartsWith('%PDF', $disk->get($key));
        } finally {
            $disk->delete($key);
        }
    }
}
