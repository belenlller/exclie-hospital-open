<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\Appointment;
use App\Models\AppointmentType;
use App\Models\ConsultingRoom;
use App\Models\Modality;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\PriceList;
use App\Models\StudyType;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * CONSULTA EXTERNA: modalidad CON + servicios con tarifa, consultorios
 * y tipos de cita (white label), y citas DEMO del día en varios estados para que
 * el tablero se vea vivo (espera con reloj corriendo, en consulta, atendidas,
 * no acudió y programadas por venir). Idempotente: catálogos por nombre; citas
 * solo si el día en curso no tiene ninguna (cada boot repone el día).
 */
class HospitalOutpatientSeeder extends Seeder
{
    public function run(): void
    {
        $publico = Payer::where('name', 'Público en General')->first();

        // ── Modalidad y servicios cobrables de consulta ──────────────────────
        $con = Modality::firstOrCreate(['code' => 'CON'], ['name' => 'Consulta Externa']);
        foreach ([
            ['name' => 'Consulta externa primera vez', 'price' => 950],
            ['name' => 'Consulta externa subsecuente', 'price' => 750],
            ['name' => 'Valoración preoperatoria', 'price' => 1100],
        ] as $sv) {
            $st = StudyType::firstOrCreate(
                ['name' => $sv['name']],
                ['modality_id' => $con->id, 'is_interpretable' => false, 'active' => true],
            );
            if ($publico) {
                PriceList::firstOrCreate(
                    ['study_type_id' => $st->id, 'payer_id' => $publico->id],
                    ['price' => $sv['price']],
                );
            }
        }

        // ── Consultorios (subset demo de los 82 del hospital real) ───────────
        foreach ([
            ['Consultorio 101', 'Medicina Interna'],
            ['Consultorio 102', 'Cardiología'],
            ['Consultorio 201', 'Pediatría'],
            ['Consultorio 202', 'Ginecología y Obstetricia'],
            ['Consultorio 301', 'Traumatología y Ortopedia'],
            ['Consultorio 302', 'Cirugía General'],
        ] as $i => [$name, $specialty]) {
            ConsultingRoom::updateOrCreate(['name' => $name], [
                'specialty' => $specialty, 'sort_order' => $i, 'active' => true,
            ]);
        }

        // ── Tipos de cita ────────────────────────────────────────────────────
        foreach ([
            ['Primera vez', 30],
            ['Subsecuente', 20],
            ['Control postquirúrgico', 20],
            ['Valoración preoperatoria', 40],
        ] as $i => [$name, $min]) {
            AppointmentType::updateOrCreate(['name' => $name], [
                'duration_min' => $min, 'sort_order' => $i, 'active' => true,
            ]);
        }

        // ── Citas demo del día (solo si hoy está vacío) ──────────────────────
        if (Appointment::whereDate('scheduled_at', today())->exists()) {
            return;
        }

        $patients = Patient::orderBy('id')->limit(8)->get();
        if ($patients->count() < 4) {
            return; // BD mínima sin demo: no inventar pacientes aquí
        }

        $medico = User::where('email', 'medico@his.test')->first()
            ?? User::where('role', UserRole::MEDICO)->first();
        $rooms = ConsultingRoom::active()->orderBy('sort_order')->get();
        $types = AppointmentType::active()->orderBy('sort_order')->get();
        $primera = $types->firstWhere('name', 'Primera vez') ?? $types->first();
        $subsec = $types->firstWhere('name', 'Subsecuente') ?? $types->first();

        // [hora, estado, minutos de llegada→inicio (espera), duración de consulta]
        $plan = [
            ['08:00', 'atendida', 8, 18],
            ['08:30', 'atendida', 22, 15],
            ['09:00', 'consulta', 12, null],
            ['09:30', 'espera', null, null],   // llegó, sigue esperando
            ['10:00', 'espera', null, null],
            ['10:30', 'no_acudio', null, null],
            ['12:30', 'confirmada', null, null],
            ['13:00', 'programada', null, null],
        ];

        foreach ($plan as $i => [$hora, $status, $waitMin, $consultaMin]) {
            $patient = $patients->get($i % $patients->count());
            $scheduled = today()->setTimeFromTimeString($hora);
            $arrived = in_array($status, ['atendida', 'consulta'], true)
                ? $scheduled->copy()->subMinutes(10)
                : ($status === 'espera' ? now()->subMinutes(15 + $i * 7) : null);
            $started = in_array($status, ['atendida', 'consulta'], true)
                ? $arrived->copy()->addMinutes($waitMin) : null;

            Appointment::create([
                'patient_id' => $patient->id,
                'consulting_room_id' => $rooms->get($i % $rooms->count())->id,
                'appointment_type_id' => ($i % 3 === 0 ? $primera : $subsec)->id,
                'attending_id' => $medico?->id,
                'payer_id' => $publico?->id,
                'status' => $status,
                'scheduled_at' => $scheduled,
                'duration_min' => 30,
                'arrived_at' => $arrived,
                'started_at' => $started,
                'finished_at' => $status === 'atendida' ? $started->copy()->addMinutes($consultaMin) : null,
                'reason' => ['Dolor abdominal', 'Control de hipertensión', 'Revisión de herida', 'Cefalea recurrente', 'Chequeo general', 'Dolor lumbar', 'Control de diabetes', 'Mareos'][$i],
                'created_by' => $medico?->id,
            ]);
        }
    }
}
