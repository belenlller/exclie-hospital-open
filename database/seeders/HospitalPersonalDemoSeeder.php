<?php

namespace Database\Seeders;

use App\Domain\Personal\RawPunch;
use App\Domain\Personal\Services\AttendanceIngestService;
use App\Models\AttendanceDevice;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\EmployeeSchedule;
use App\Models\IncidenceType;
use App\Models\ScheduleTemplate;
use App\Models\ScheduleTemplateDay;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

/**
 * Módulo de Personal: catálogos base + plantilla demo del hospital.
 *
 * IDEMPOTENTE POR LÍNEA (no por candado global): este seeder corre en cada arranque
 * del contenedor y puede encontrarse la siembra completa, a medias o vacía.
 *
 * ⚠️ PRIVACIDAD: el demo NO inventa NSS, CURP ni RFC. Son datos personales con el
 * mismo trato que la PHI; un dato de prueba con formato válido acaba pareciendo real.
 * Tampoco hay biometría: la plantilla de huella vive en el aparato, aquí solo su id.
 */
class HospitalPersonalDemoSeeder extends Seeder
{
    public function run(): void
    {
        // ── Catálogo de incidencias (línea por línea) ───────────────────────────
        foreach ([
            ['Vacaciones', true],
            ['Incapacidad IMSS', true],
            ['Permiso con goce', true],
            ['Permiso sin goce', false],
            ['Día festivo', true],
            ['Falta justificada', false],
        ] as [$nombre, $pagada]) {
            IncidenceType::firstOrCreate(['nombre' => $nombre], ['pagada' => $pagada, 'activo' => true]);
        }

        $branch = Branch::orderBy('id')->first();
        if (! $branch) {
            return; // sin unidad no hay a quién colgar el personal
        }

        // M-019 (del HIS base): con datos reales declarados no se siembran personas, PINes ni
        // checadas ficticias. Los catálogos de arriba sí: son estructura, no datos.
        if (\App\Support\ClinicMode::esReal()) {
            return;
        }

        // ── Plantillas de horario ───────────────────────────────────────────────
        // Un hospital no es una oficina: además del turno administrativo hay guardias
        // que cruzan la medianoche, y el motor las tiene que poder representar.
        $matutino = $this->plantilla('Matutino administrativo 8-16', [1, 2, 3, 4, 5], '08:00', '16:00', 30);
        $vespertino = $this->plantilla('Vespertino 14-22', [1, 2, 3, 4, 5], '14:00', '22:00', 30);
        $nocturno = $this->plantilla('Guardia nocturna 20-08', [1, 3, 5], '20:00', '08:00', 60);

        // ── Plantilla del hospital (demo, sin datos personales) ─────────────────
        $demo = [
            ['Enf. Ana Ramírez', 'Enfermería general', '1101', $nocturno],
            ['Enf. Beatriz Loya', 'Enfermería quirúrgica', '1102', $vespertino],
            ['Lic. Carlos Mena', 'Admisión hospitalaria', '1103', $matutino],
            ['Sra. Dora Piña', 'Intendencia', '1104', $matutino],
            ['Sr. Efraín Tapia', 'Camillería', '1105', $vespertino],
            ['Q.F.B. Fátima Ríos', 'Laboratorio', '1106', $matutino],
            ['Sr. Gerardo Nava', 'Almacén e insumos', '1107', $matutino],
            ['Enf. Hilda Cano', 'Central de equipos', '1108', $nocturno],
        ];

        $ingest = app(AttendanceIngestService::class);
        $kiosco = AttendanceDevice::firstOrCreate(
            ['branch_id' => $branch->id, 'tipo' => 'kiosk'],
            ['nombre' => 'Kiosco web', 'activo' => true],
        );

        foreach ($demo as [$nombre, $puesto, $pin, $plantilla]) {
            $empleado = Employee::firstOrCreate(
                ['branch_id' => $branch->id, 'nombre' => $nombre],
                [
                    'puesto' => $puesto,
                    'pin' => $pin,
                    'fecha_ingreso' => '2026-01-15',
                    'activo' => true,
                ],
            );

            // Asignación con vigencia: solo si el empleado no tiene ninguna todavía.
            if ($plantilla && $empleado->schedules()->count() === 0) {
                EmployeeSchedule::create([
                    'employee_id' => $empleado->id,
                    'template_id' => $plantilla->id,
                    'vigente_desde' => '2026-01-15',
                ]);
            }

            // Checadas de los últimos 7 días. La idempotencia la da `event_uid`:
            // re-sembrar no infla horas porque el mismo momento produce el mismo uid.
            for ($i = 1; $i <= 7; $i++) {
                $dia = Carbon::today()->subDays($i);
                if (in_array($dia->dayOfWeek, [0, 6], true)) {
                    continue; // fin de semana: sin checadas en el demo
                }

                $horario = $empleado->scheduleOn($dia)?->template?->days->firstWhere('weekday', $dia->dayOfWeek);
                if (! $horario) {
                    continue;
                }

                $entrada = $dia->copy()->setTimeFromTimeString(substr((string) $horario->entrada, 0, 8));
                $salida = $dia->copy()->setTimeFromTimeString(substr((string) $horario->salida, 0, 8));
                if ($salida->lte($entrada)) {
                    $salida->addDay(); // guardia que cruza medianoche
                }

                foreach ([[$entrada, 'in'], [$salida, 'out']] as [$momento, $direccion]) {
                    $ingest->ingest(new RawPunch(
                        occurredAt: $momento,
                        branchId: $branch->id,
                        source: 'kiosk',
                        employeeId: $empleado->id,
                        deviceId: $kiosco->id,
                        direction: $direccion,
                    ));
                }
            }
        }
    }

    /** Plantilla + sus días, idempotentes por (nombre) y (plantilla, weekday). */
    private function plantilla(string $nombre, array $weekdays, string $entrada, string $salida, int $descanso): ScheduleTemplate
    {
        $tpl = ScheduleTemplate::firstOrCreate(['nombre' => $nombre], ['activo' => true]);

        foreach ($weekdays as $weekday) {
            ScheduleTemplateDay::firstOrCreate(
                ['template_id' => $tpl->id, 'weekday' => $weekday],
                ['entrada' => $entrada, 'salida' => $salida, 'descanso_min' => $descanso],
            );
        }

        return $tpl->load('days');
    }
}
