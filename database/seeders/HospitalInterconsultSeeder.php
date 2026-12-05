<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\ClinicalNote;
use App\Models\Interconsultation;
use App\Models\Study;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * INTERCONSULTAS demo: bandeja viva con una urgente pendiente, una en
 * atención, una respondida (con su nota NOM-004 sellada) y una ordinaria
 * pendiente. Idempotente: solo siembra si no existe ninguna.
 */
class HospitalInterconsultSeeder extends Seeder
{
    public function run(): void
    {
        if (Interconsultation::exists()) {
            return;
        }

        $medico = User::where('email', 'medico@his.test')->first()
            ?? User::where('role', UserRole::MEDICO)->first();
        $admin = User::where('email', 'admin@his.test')->first() ?? User::first();

        $studies = Study::whereNotNull('patient_id')->orderByDesc('id')->limit(4)->get();
        if ($studies->count() < 2 || ! $medico) {
            return;
        }

        $mk = fn (Study $s, array $extra) => Interconsultation::create([
            'study_id' => $s->id,
            'patient_id' => $s->patient_id,
            'requested_by' => $medico->id,
        ] + $extra);

        // 1) URGENTE pendiente (para que el semáforo de la bandeja se vea vivo).
        $mk($studies[0], [
            'specialty' => 'Cardiología',
            'priority' => 'urgente',
            'status' => 'solicitada',
            'reason' => 'Valoración de riesgo cardiovascular preoperatorio; soplo sistólico no estudiado',
            'summary' => 'Paciente programado para colecistectomía; soplo grado II/VI detectado en la valoración preanestésica.',
            'requested_at' => now()->subHours(3),
        ]);

        // 2) Ordinaria en atención.
        $mk($studies[1], [
            'specialty' => 'Medicina Interna',
            'priority' => 'ordinaria',
            'status' => 'en_atencion',
            'reason' => 'Control de glucemias en el postoperatorio; ajuste de esquema',
            'assigned_to' => $admin?->id,
            'requested_at' => now()->subHours(20),
            'attended_at' => now()->subHours(2),
        ]);

        // 3) Respondida con nota NOM-004 sellada.
        if ($studies->count() >= 3) {
            $s = $studies[2];
            $ic = $mk($s, [
                'specialty' => 'Nutrición clínica',
                'priority' => 'ordinaria',
                'status' => 'en_atencion',
                'reason' => 'Valoración nutricional por baja ingesta en el postoperatorio',
                'assigned_to' => $medico->id,
                'requested_at' => now()->subDay()->subHours(4),
                'attended_at' => now()->subDay(),
            ]);
            $note = ClinicalNote::create([
                'patient_id' => $s->patient_id,
                'study_id' => $s->id,
                'user_id' => $medico->id,
                'type' => 'interconsulta',
                'content' => "INTERCONSULTA {$ic->folio} — Nutrición clínica\n"
                    . "Motivo de la solicitud: {$ic->reason}\n\n"
                    . "HALLAZGOS Y VALORACIÓN:\nIngesta oral al 40% de requerimientos; sin datos de desnutrición previa. Tolerancia adecuada a líquidos generales.\n\n"
                    . "RECOMENDACIONES / PLAN SUGERIDO:\nProgresar a dieta blanda hiperproteica fraccionada en 5 tiempos; complemento proteico oral por 7 días; revalorar en 48 h.",
                'note_group' => (string) Str::uuid(),
                'is_current' => true,
                'version' => 1,
                'finalized_at' => now()->subHours(20),
                'approved_by' => $medico->id,
            ]);
            $ic->update(['status' => 'respondida', 'responded_at' => now()->subHours(20), 'response_note_id' => $note->id]);
        }

        // 4) Ordinaria pendiente de ayer (para el resaltado de >24 h).
        if ($studies->count() >= 4) {
            $mk($studies[3], [
                'specialty' => 'Nefrología',
                'priority' => 'ordinaria',
                'status' => 'solicitada',
                'reason' => 'Creatinina 1.8 mg/dL en preoperatorios; ¿ajuste de esquema y riesgo renal?',
                'requested_at' => now()->subHours(30),
            ]);
        }
    }
}
