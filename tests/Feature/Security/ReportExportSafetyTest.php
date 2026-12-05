<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\AccessProfile;
use App\Models\Branch;
use App\Models\Patient;
use App\Models\Setting;
use App\Models\Study;
use App\Models\TherapySession;
use App\Models\TherapyType;
use App\Models\User;
use App\Support\CsvCell;
use Database\Seeders\AccessProfileSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Revisión de seguridad 2026-11-25 (segunda mitad): Reportes y sus exportaciones.
 *
 *  · Inyección de fórmulas: el CSV escribía tal cual nombres de paciente (también los del
 *    pre-registro público del portal), motivos y notas. Una celda `=...`, `+...`, `-...` o
 *    `@...` se abre en Excel como fórmula. Ahora lleva un apóstrofo delante; los números no.
 *  · Las descargas CSV de Reportes no dejaban rastro en `audit_log`; ahora sí.
 *  · El reporte de terapias (médico y enfermería) traía nombre, teléfono y notas de TODAS las
 *    sesiones de la unidad; ahora las de los procedimientos que alcanza quien lo mira, más
 *    las que dio como terapeuta.
 *
 * Datos ficticios; las «fórmulas» son cadenas inofensivas de prueba.
 */
class ReportExportSafetyTest extends TestCase
{
    use RefreshDatabase;

    private Branch $unidad;

    protected function setUp(): void
    {
        parent::setUp();
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setAccessible(true);
        $prop->setValue(null, null);

        $this->seed(AccessProfileSeeder::class);
        $this->unidad = Branch::factory()->create();
    }

    private function puesto(string $slug, UserRole $role): User
    {
        return User::factory()->create([
            'role' => $role, 'active' => true, 'branch_id' => $this->unidad->id,
            'access_profile_id' => AccessProfile::where('slug', $slug)->value('id'),
        ]);
    }

    /** @return list<list<string>> */
    private function filas(string $csv): array
    {
        $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv);
        $filas = [];
        $h = fopen('php://memory', 'r+');
        fwrite($h, $csv);
        rewind($h);
        while (($f = fgetcsv($h, null, ',', '"', '\\')) !== false) {
            $filas[] = array_map(fn ($c) => (string) $c, $f);
        }
        fclose($h);

        return $filas;
    }

    public function test_la_celda_segura_neutraliza_formulas_y_respeta_numeros(): void
    {
        $this->assertSame("'=1+1", CsvCell::safe('=1+1'));
        $this->assertSame("'+52 dato", CsvCell::safe('+52 dato'));
        $this->assertSame("'-x", CsvCell::safe('-x'));
        $this->assertSame("'@SUMA(A1)", CsvCell::safe('@SUMA(A1)'));
        $this->assertSame("'  =1+1", CsvCell::safe('  =1+1'));
        $this->assertSame("'\tx", CsvCell::safe("\tx"));
        $this->assertSame('-150.00', CsvCell::safe('-150.00'));
        $this->assertSame(42, CsvCell::safe(42));
        $this->assertSame('¡Hola! María', CsvCell::safe('¡Hola! María'));
        $this->assertSame('', CsvCell::safe(''));
    }

    public function test_el_csv_de_reportes_no_deja_formulas_y_queda_en_la_bitacora(): void
    {
        $paciente = Patient::factory()->create(['first_name' => '=HIPERVINCULO("ejemplo.test")', 'paternal_last_name' => '@Ficticio', 'phone_primary' => '-6141234567x']);
        Study::factory()->create(['branch_id' => $this->unidad->id, 'patient_id' => $paciente->id, 'doctor_id' => null, 'study_date' => now()]);
        $admin = $this->puesto('admin', UserRole::ADMIN);

        $csv = $this->actingAs($admin)->get('/reports/export?'.http_build_query([
            'tipo' => 'sinmedico', 'start_date' => now()->startOfMonth()->toDateString(), 'end_date' => now()->endOfMonth()->toDateString(),
        ]))->assertOk()->streamedContent();

        $celdas = array_merge(...$this->filas($csv));
        $this->assertNotEmpty(array_filter($celdas, fn ($c) => str_contains($c, 'HIPERVINCULO')), 'la paciente viene en el CSV');
        foreach ($celdas as $c) {
            $this->assertDoesNotMatchRegularExpression('/^\s*[=+@\t\r]/', $c, "celda que Excel tomaría como fórmula: {$c}");
            if (! is_numeric($c)) {
                $this->assertDoesNotMatchRegularExpression('/^\s*-/', $c, "celda que Excel tomaría como fórmula: {$c}");
            }
        }
        $this->assertDatabaseHas('audit_log', ['action' => 'REPORT_EXPORTED', 'user_id' => $admin->id]);
    }

    public function test_el_csv_del_historico_de_pacientes_tampoco_deja_formulas(): void
    {
        // El CSV compone «Paterno Materno, Nombre»: la fórmula va en el apellido paterno.
        $paciente = Patient::factory()->create(['first_name' => 'Ficticia', 'paternal_last_name' => '+SUMA(1;1)', 'email' => '=correo@ejemplo.test']);
        Study::factory()->create(['branch_id' => $this->unidad->id, 'patient_id' => $paciente->id, 'study_date' => now()]);

        $csv = $this->actingAs($this->puesto('admin', UserRole::ADMIN))->get('/patients/history-export')->assertOk()->streamedContent();

        $celdas = array_merge(...$this->filas($csv));
        $this->assertNotEmpty(array_filter($celdas, fn ($c) => str_contains($c, 'SUMA(1;1)')));
        foreach ($celdas as $c) {
            $this->assertDoesNotMatchRegularExpression('/^\s*[=+@\t\r]/', $c, "celda que Excel tomaría como fórmula: {$c}");
        }
    }

    // ── Reporte de terapias por alcance de quien lo mira ────────────────────────────────

    public function test_el_medico_ve_en_el_reporte_de_terapias_solo_lo_suyo_y_enfermeria_su_unidad(): void
    {
        $medico = $this->puesto('medico', UserRole::MEDICO);
        $otroMedico = $this->puesto('medico', UserRole::MEDICO);
        $tipo = TherapyType::create(['name' => 'Drenaje (ficticio)', 'default_minutes' => 30]);
        $sesion = function (Study $s, ?User $terapeuta, string $nota) use ($tipo) {
            return TherapySession::create([
                'study_id' => $s->id, 'patient_id' => $s->patient_id, 'therapy_type_id' => $tipo->id, 'session_number' => 1,
                'scheduled_at' => now()->setTime(10, 0), 'attended_at' => now()->setTime(10, 5), 'notes' => $nota,
                'therapist_user_id' => $terapeuta?->id,
            ]);
        };
        $sesion(Study::factory()->create(['branch_id' => $this->unidad->id, 'radiologist_id' => $medico->id]), null, 'nota de mi paciente');
        $sesion(Study::factory()->create(['branch_id' => $this->unidad->id, 'radiologist_id' => $otroMedico->id]), null, 'nota de paciente ajena');
        $sesion(Study::factory()->create(['branch_id' => $this->unidad->id, 'radiologist_id' => $otroMedico->id]), $medico, 'sesión que yo di');

        $rango = '?'.http_build_query(['start_date' => now()->startOfWeek()->toDateString(), 'end_date' => now()->endOfWeek()->toDateString()]);
        $notas = fn (User $u) => collect($this->actingAs($u)->get('/reportes/terapias'.$rango)->assertOk()
            ->viewData('page')['props']['report']['rows'])->pluck('notes')->sort()->values()->all();

        $this->assertSame(['nota de mi paciente', 'sesión que yo di'], $notas($medico));
        $this->assertSame(['nota de paciente ajena', 'sesión que yo di'], $notas($otroMedico));
        $this->assertCount(3, $notas($this->puesto('enfermeria', UserRole::ENFERMERIA)));
        $this->assertCount(3, $notas($this->puesto('admin', UserRole::ADMIN)));

        $csv = $this->actingAs($medico)->get('/reportes/terapias/export'.$rango)->assertOk()->streamedContent();
        $this->assertStringNotContainsString('nota de paciente ajena', $csv);
    }
}
