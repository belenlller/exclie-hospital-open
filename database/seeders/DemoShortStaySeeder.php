<?php

namespace Database\Seeders;

use App\Models\AnesthesiaRecord;
use App\Models\Branch;
use App\Models\ComplianceItem;
use App\Models\ConsentForm;
use App\Models\Followup;
use App\Models\Implant;
use App\Models\Lead;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Study;
use App\Enums\StudyStatus;
use App\Models\StudyType;
use App\Models\Surgery;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Datos demo de las mejoras de corta estancia (mejoras de corta estancia): un caso de
 * AUMENTO MAMARIO con implantes trazados (UDI/superficie/plano), PADSS + Caprini, plan de
 * seguimiento con NPS, checklist de decisión de implantes, leads del CRM y cumplimiento
 * COFEPRIS. Idempotente. Corre tras DemoSurgicalDocsSeeder y SurgicalCatalogSeeder.
 */
class DemoShortStaySeeder extends Seeder
{
    public function run(): void
    {
        $branch = Branch::first();
        if (! $branch) {
            return;
        }
        $payer = Payer::where('name', 'like', '%Público%')->first() ?? Payer::first();
        $user = User::where('email', 'medico@his.test')->first() ?? User::first();
        $now = now();

        // ── 1. Caso demo: aumento mamario con implantes ────────────────────────────
        $type = StudyType::where('name', 'like', '%umento mamario%')->first() ?? StudyType::first();
        $patient = Patient::firstOrCreate(
            ['first_name' => 'Regina', 'paternal_last_name' => 'Demo', 'maternal_last_name' => 'Implantes'],
            [
                'gender' => 'F', 'birth_date' => '1992-05-20', 'state' => 'Chihuahua',
                'municipality' => 'Chihuahua', 'phone_primary' => '6252000000',
                'civil_status' => 'Soltera', 'occupation' => 'Diseñadora',
                'curp' => 'DEIR920520MCHMMG05',
            ],
        );

        $study = Study::where('patient_id', $patient->id)->first();
        if (! $study) {
            $study = Study::create([
                'patient_id' => $patient->id, 'branch_id' => $branch->id, 'payer_id' => $payer?->id,
                'doctor_id' => \App\Models\Doctor::where('name', 'Dr. Aurelio Cirujano')->value('id'),
                'study_date' => $now->copy()->subDays(3), 'status' => StudyStatus::PARA_ENTREGA,
                'notes' => 'Aumento mamario DEMO (mejoras corta estancia).',
            ]);
            if ($type) {
                $study->studyTypes()->syncWithoutDetaching([$type->id]);
            }
        }
        $opDate = $now->copy()->subDays(3);

        // Cirugía finalizada con tiempos.
        $room = \App\Models\OperatingRoom::firstOrCreate(['name' => 'Quirófano 1'], ['branch_id' => $branch->id, 'code' => 'Q1', 'active' => true]);
        $surgeon = \App\Models\Surgeon::firstOrCreate(['name' => 'Dr. Aurelio Cirujano'], ['branch_id' => $branch->id, 'active' => true]);
        $anesth = \App\Models\Anesthesiologist::firstOrCreate(['name' => 'Dra. Paola Anestesia'], ['branch_id' => $branch->id, 'active' => true]);
        Surgery::firstOrCreate(['study_id' => $study->id], [
            'branch_id' => $branch->id, 'patient_id' => $patient->id, 'operating_room_id' => $room->id,
            'surgeon_id' => $surgeon->id, 'anesthesiologist_id' => $anesth->id, 'payer_id' => $payer?->id,
            'scheduled_start' => $opDate->copy()->setTime(10, 0), 'scheduled_end' => $opDate->copy()->setTime(12, 0),
            'estimated_minutes' => 120, 'status' => 'finalizada', 'priority' => 'electiva', 'asa' => 'I',
            'entered_room_at' => $opDate->copy()->setTime(9, 40), 'anesthesia_start' => $opDate->copy()->setTime(10, 0),
            'incision_at' => $opDate->copy()->setTime(10, 20), 'closure_at' => $opDate->copy()->setTime(11, 50),
            'exit_at' => $opDate->copy()->setTime(12, 5), 'fasting_confirmed' => true,
            'diagnosis_pre' => 'Hipomastia bilateral', 'procedure_planned' => 'Aumento mamario con implantes',
            'anesthesia_type' => 'General balanceada', 'created_by' => $user?->id,
        ]);

        // Anestesia con Caprini + PADSS (alta a domicilio).
        AnesthesiaRecord::firstOrCreate(['study_id' => $study->id], [
            'anesthesiologist_id' => $anesth->id, 'asa' => 'I', 'mallampati' => 'I', 'fasting_hours' => 8,
            'caprini_score' => 4,
            'technique' => 'General balanceada', 'premedication' => 'Midazolam 2 mg IV',
            'fluids_ml' => 1200, 'blood_loss_ml' => 80, 'urine_ml' => 400,
            'pre_assessment' => 'Paciente ASA I, Mallampati I, ayuno 8 h. Caprini 4 (riesgo moderado): medias de compresión + deambulación temprana.',
            'trans_events' => [
                ['hora' => '10:05', 'ta' => '116/74', 'fc' => 70, 'spo2' => 99, 'farmaco' => 'Propofol', 'dosis' => '160 mg IV', 'nota' => 'Inducción'],
                ['hora' => '10:10', 'ta' => '112/70', 'fc' => 68, 'spo2' => 99, 'farmaco' => 'Cefalotina', 'dosis' => '1 g IV', 'nota' => 'Profilaxis antibiótica'],
                ['hora' => '11:45', 'ta' => '118/76', 'fc' => 72, 'spo2' => 98, 'farmaco' => '', 'dosis' => '', 'nota' => 'Emersión sin complicaciones'],
            ],
            'aldrete' => ['actividad' => 2, 'respiracion' => 2, 'circulacion' => 2, 'conciencia' => 2, 'saturacion' => 2],
            'aldrete_total' => 10,
            'padss' => ['signos_vitales' => 2, 'deambulacion' => 2, 'nausea_vomito' => 2, 'dolor' => 2, 'sangrado' => 2, 'miccion' => 2],
            'padss_total' => 12, 'discharge_fit' => true,
            'post_notes' => 'Recuperación sin eventos. Aldrete 10, PADSS 12. Alta a domicilio con acompañante.',
            'finalized_at' => $opDate->copy()->setTime(13, 0),
        ]);

        // Implantes trazados (izq/der) con UDI, superficie, plano.
        foreach (['izquierdo', 'derecho'] as $i => $lat) {
            Implant::firstOrCreate(
                ['study_id' => $study->id, 'laterality' => $lat],
                [
                    'patient_id' => $patient->id, 'description' => 'Implante mamario de silicón',
                    'brand' => 'Mentor', 'model' => 'MemoryGel Xtra 350cc',
                    'serial_number' => 'SN-2026-'.(4501 + $i), 'lot_number' => 'L-MTR-2609',
                    'udi' => '(01)0088150' . (3210 + $i) . '(17)280531(10)L-MTR-2609(21)SN-2026-'.(4501 + $i),
                    'surface' => 'lisa', 'plane' => 'submuscular', 'volume_cc' => 350, 'access_route' => 'surco',
                    'warranty_ref' => 'MentorPromise · póliza MP-'.(778120 + $i),
                    'expiry_date' => '2028-05-31', 'quantity' => 1,
                    'card_delivered_at' => $opDate->copy()->setTime(13, 30), 'registered_by' => $user?->id,
                ],
            );
        }

        // Consentimientos: quirúrgico (plantilla del servicio) + checklist de decisión de implantes.
        ConsentForm::firstOrCreate(
            ['study_id' => $study->id, 'type' => 'procedimiento'],
            ['patient_id' => $patient->id, 'created_by' => $user?->id,
                'content' => $type->consent_template ?? 'Consentimiento de aumento mamario.',
                'witness' => 'Lic. Testigo Demo', 'witness2' => 'C. Ana Ruiz', 'signed_at' => $opDate->copy()->subDay()],
        );
        ConsentForm::firstOrCreate(
            ['study_id' => $study->id, 'type' => 'decision_implantes'],
            ['patient_id' => $patient->id, 'created_by' => $user?->id,
                'content' => ConsentForm::DECISION_IMPLANTES_TEMPLATE,
                'witness' => 'Lic. Testigo Demo', 'signed_at' => $opDate->copy()->subDay()],
        );

        // Plan de seguimiento: generado del servicio, con los primeros controles ya hechos + NPS.
        if ($type && $type->followup_plan) {
            foreach ($type->followup_plan as $item) {
                $due = $opDate->copy()->addDays((int) $item['day']);
                $done = $due->isPast() ? $due->copy()->addHours(2) : null;
                Followup::firstOrCreate(
                    ['study_id' => $study->id, 'label' => $item['label']],
                    ['patient_id' => $patient->id, 'due_date' => $due, 'done_at' => $done,
                        'score' => $done ? 9 : null, 'feedback' => $done ? 'Paciente muy satisfecha, evolución favorable.' : null,
                        'created_by' => $user?->id],
                );
            }
        }

        // ── 2. CRM: leads del embudo ───────────────────────────────────────────────
        $rino = StudyType::where('name', 'like', '%inoplastia%')->value('id');
        $aumento = StudyType::where('name', 'like', '%umento mamario%')->value('id');
        $leads = [
            ['name' => 'Fernanda López', 'phone' => '6141230001', 'source' => 'instagram', 'study_type_id' => $aumento, 'status' => 'valoracion', 'next_action_at' => $now->copy()->addDays(1)],
            ['name' => 'Mariana Ortiz', 'phone' => '6141230002', 'source' => 'whatsapp', 'study_type_id' => $rino, 'status' => 'cotizada', 'next_action_at' => $now->copy()->addDays(2)],
            ['name' => 'Paola Jiménez', 'phone' => '6141230003', 'source' => 'referida', 'study_type_id' => $aumento, 'status' => 'agendada', 'next_action_at' => $now->copy()->addDays(4)],
            ['name' => 'Andrea Sánchez', 'phone' => '6141230004', 'source' => 'facebook', 'study_type_id' => $rino, 'status' => 'nuevo', 'next_action_at' => $now->copy()->addDays(1)],
        ];
        foreach ($leads as $l) {
            Lead::firstOrCreate(['name' => $l['name'], 'phone' => $l['phone']], $l + ['created_by' => $user?->id]);
        }

        // ── 3. Cumplimiento COFEPRIS (checklist con vigencias) ─────────────────────
        $items = [
            ['category' => 'Licencias', 'name' => 'Licencia sanitaria de actos quirúrgicos', 'doc_ref' => 'LS-QX-2026-014', 'expires_at' => $now->copy()->addMonths(10), 'status' => 'vigente'],
            ['category' => 'Licencias', 'name' => 'Licencia de farmacia hospitalaria', 'doc_ref' => 'LFH-2026-007', 'expires_at' => $now->copy()->addMonths(8), 'status' => 'vigente'],
            ['category' => 'Personal', 'name' => 'Certificación vigente CMCPER (cirujano plástico)', 'doc_ref' => 'CMCPER-8841', 'expires_at' => $now->copy()->addMonths(2), 'status' => 'pendiente', 'notes' => 'Renovación próxima.'],
            ['category' => 'Convenios', 'name' => 'Convenio con hospital de mayor resolución + ambulancia', 'doc_ref' => 'CONV-HGZ-2026', 'expires_at' => $now->copy()->addYear(), 'status' => 'vigente'],
            ['category' => 'Comités', 'name' => 'Comité de infecciones — actas de sesión', 'doc_ref' => 'COMINF-2026-Q2', 'expires_at' => null, 'status' => 'pendiente', 'notes' => 'Falta acta del último trimestre.'],
            ['category' => 'NOM', 'name' => 'NOM-016-SSA3 infraestructura del área quirúrgica', 'doc_ref' => 'Verificación 2026', 'expires_at' => $now->copy()->subMonths(1), 'status' => 'vencido', 'notes' => 'Reprogramar verificación.'],
        ];
        foreach ($items as $it) {
            ComplianceItem::firstOrCreate(['name' => $it['name']], $it);
        }
    }
}
