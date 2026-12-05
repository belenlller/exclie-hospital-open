<?php

namespace Tests\Feature;

use App\Domain\Compliance\Sinba\SinbaB002Layout;
use App\Models\AdmissionRecord;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Study;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * El comando `sinba:export-b002` contra BD real: un egreso presupone un ingreso, así que
 * solo salen los procedimientos con Hoja de Ingreso, y cada fila respeta el contrato de 82 campos.
 */
class SinbaExportB002CommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_exporta_solo_procedimientos_con_hoja_de_ingreso(): void
    {
        $patient = Patient::factory()->create([
            'first_name' => 'ANA',
            'paternal_last_name' => 'NUÑEZ',
            'curp' => 'PELA850720MDFRPN04',
        ]);
        $doctor = Doctor::factory()->create(['professional_id' => 'CED-77']);

        $conIngreso = Study::factory()->create(['patient_id' => $patient->id, 'doctor_id' => $doctor->id]);
        AdmissionRecord::create([
            'study_id' => $conIngreso->id,
            'patient_id' => $patient->id,
            'admitted_at' => '2026-10-01 07:45:00',
        ]);
        Study::factory()->create(['patient_id' => $patient->id]); // consulta sin ingreso: no es egreso

        $out = tempnam(sys_get_temp_dir(), 'b002');
        $this->artisan('sinba:export-b002', ['--out' => $out])->assertSuccessful();

        $raw = file_get_contents($out);
        @unlink($out);

        // ISO-8859-1 como la muestra oficial: la Ñ es un solo byte 0xD1 y no hay salto final.
        $this->assertStringContainsString("NU\xD1EZ", $raw);
        $this->assertFalse(mb_check_encoding($raw, 'UTF-8'));
        $this->assertStringEndsNotWith("\n", $raw);
        $lines = explode("\n", mb_convert_encoding($raw, 'UTF-8', 'ISO-8859-1'));

        $this->assertCount(2, $lines, 'header + 1 egreso');
        $this->assertSame(implode('|', SinbaB002Layout::names()), $lines[0]);

        $row = array_combine(SinbaB002Layout::names(), explode('|', $lines[1]));
        $this->assertSame('PELA850720MDFRPN04', $row['CURPPACIENTE']);
        $this->assertSame('NUÑEZ', $row['PRIMERAPELLIDO']);
        $this->assertSame('01/10/2026', $row['FECHAINGRESO']);
        $this->assertSame('CED-77', $row['CEDULARESPONSABLE']);
        $this->assertSame('', $row['FECHAEGRESO'], 'sin discharged_at no se inventa el egreso');
        $this->assertSame('', $row['CLUES']);
    }
}
