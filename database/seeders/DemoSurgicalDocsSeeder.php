<?php

namespace Database\Seeders;

use App\Enums\StudyStatus;
use App\Models\Anesthesiologist;
use App\Models\AnesthesiaRecord;
use App\Models\Branch;
use App\Models\ClinicalPhoto;
use App\Models\Implant;
use App\Models\Material;
use Illuminate\Support\Facades\Storage;
use App\Models\Nurse;
use App\Models\OperatingRoom;
use App\Models\Surgeon;
use App\Models\Surgery;
use App\Models\ClinicalNote;
use App\Models\ConsentForm;
use App\Models\Doctor;
use App\Models\NursingKardex;
use App\Models\NursingKardexMed;
use App\Models\NursingRecord;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Prescription;
use App\Models\Quote;
use App\Models\Study;
use App\Models\StudyDiagnosis;
use App\Models\StudyCost;
use App\Models\StudyType;
use App\Models\SurgicalChecklist;
use App\Models\SurgicalNote;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Datos demo de un PROCEDIMIENTO QUIRÚRGICO con todos los documentos clínicos llenos,
 * para ver los impresos (membrete de la clínica) reales. SIN PHI: paciente ficticio.
 * Idempotente por el nombre del paciente demo.
 */
class DemoSurgicalDocsSeeder extends Seeder
{
    public function run(): void
    {
        $branch = Branch::first();
        if (! $branch) {
            return;
        }
        $payer = Payer::first();
        // Médico tratante estable y coherente con el cirujano del caso (no el primero del faker).
        $doctor = Doctor::firstOrCreate(['name' => 'Dr. Aurelio Cirujano'], ['specialty' => 'Cirugía plástica y reconstructiva', 'active' => true]);
        $user = User::where('email', 'medico@his.test')->first() ?? User::first();
        // Tipo quirúrgico (catálogo QX): Rinoplastia funcional si existe.
        $type = StudyType::where('name', 'like', '%inoplastia%')->first() ?? StudyType::first();

        $patient = Patient::firstOrCreate(
            ['first_name' => 'Mariana', 'paternal_last_name' => 'Demo', 'maternal_last_name' => 'Quirúrgico'],
            [
                'gender' => 'F',
                'birth_date' => '1986-03-14',
                'state' => 'Chihuahua',
                'municipality' => 'Chihuahua',
                'phone_primary' => '6251000000',
                'civil_status' => 'Casada',
                'occupation' => 'Docente',
            ],
        );

        // Un solo procedimiento demo (idempotente: si ya tiene estudio, no duplica).
        $study = Study::where('patient_id', $patient->id)->first();
        if (! $study) {
            $study = Study::create([
                'patient_id' => $patient->id,
                'branch_id' => $branch->id,
                'payer_id' => $payer?->id,
                'doctor_id' => $doctor?->id,
                'study_date' => now()->subDay(),
                'status' => StudyStatus::PARA_ENTREGA,
                'notes' => 'Procedimiento DEMO para impresos (sin PHI).',
            ]);
            if ($type) {
                $study->studyTypes()->syncWithoutDetaching([$type->id]);
            }
        }

        $now = now()->subDay();

        // Equipo quirúrgico + quirófano (catálogos demo, idempotentes por nombre).
        $room = OperatingRoom::firstOrCreate(['name' => 'Quirófano 1'], ['branch_id' => $branch->id, 'code' => 'Q1', 'active' => true]);
        $surgeon = Surgeon::firstOrCreate(['name' => 'Dr. Aurelio Cirujano'], ['branch_id' => $branch->id, 'specialty' => 'Cirugía plástica y reconstructiva', 'active' => true]);
        $assistant = Surgeon::firstOrCreate(['name' => 'Dra. Helena Ayudante'], ['branch_id' => $branch->id, 'specialty' => 'Cirugía general', 'active' => true]);
        $anesth = Anesthesiologist::firstOrCreate(['name' => 'Dra. Paola Anestesia'], ['branch_id' => $branch->id, 'specialty' => 'Anestesiología', 'active' => true]);
        $instrumentista = Nurse::firstOrCreate(['name' => 'Enf. Mario Instrumentista'], ['branch_id' => $branch->id, 'specialty' => 'Instrumentación quirúrgica', 'active' => true]);
        $circulante = Nurse::firstOrCreate(['name' => 'Enf. Lucía Circulante'], ['branch_id' => $branch->id, 'specialty' => 'Enfermería quirúrgica', 'active' => true]);

        // Firmas autógrafas demo (PNG transparente con rúbrica) para empalmar en los impresos.
        // Try/catch: si uploads_disk=gcs y la escritura falla, NO debe tumbar el seed/arranque.
        if (function_exists('imagecreatetruecolor')) try {
            $disk = config('filesystems.uploads_disk');
            $mkSig = function (string $name) {
                $im = imagecreatetruecolor(420, 130);
                imagealphablending($im, false);
                imagesavealpha($im, true);
                imagefill($im, 0, 0, imagecolorallocatealpha($im, 255, 255, 255, 127));
                imagealphablending($im, true);
                $ink = imagecolorallocate($im, 27, 33, 59);
                imagestring($im, 5, 30, 48, $name, $ink);
                imagesetthickness($im, 2);
                imageline($im, 24, 86, 396, 82, $ink);
                ob_start(); imagepng($im); $d = ob_get_clean(); imagedestroy($im);
                return $d;
            };
            foreach ([[$surgeon, 'A. Cirujano'], [$anesth, 'P. Anestesia']] as [$staff, $sig]) {
                if (! $staff->signature_path) {
                    $sp = "signatures/demo-{$staff->getTable()}-{$staff->id}.png";
                    Storage::disk($disk)->put($sp, $mkSig($sig));
                    $staff->update(['signature_path' => $sp]);
                }
            }
        } catch (\Throwable $e) {
            $this->command?->warn('DemoSurgicalDocsSeeder: firmas demo no subidas ('.$e->getMessage().')');
        }

        // Cirugía DEMO (como la que crea AgendaQX) — habilita el panel quirúrgico de Lista de Trabajo.
        Surgery::firstOrCreate(['study_id' => $study->id], [
            'branch_id' => $branch->id,
            'patient_id' => $patient->id,
            'operating_room_id' => $room->id,
            'surgeon_id' => $surgeon->id,
            'assistant_surgeon_id' => $assistant->id,
            'anesthesiologist_id' => $anesth->id,
            'instrumentista_id' => $instrumentista->id,
            'circulante_id' => $circulante->id,
            'payer_id' => $payer?->id,
            'scheduled_start' => $now->copy()->setTime(8, 0),
            'scheduled_end' => $now->copy()->setTime(9, 30),
            'estimated_minutes' => 90,
            // Caso ya operado: tiempos transoperatorios completos (bitácora NOM-004 y nota Qx los leen).
            'status' => 'finalizada',
            'confirmed_at' => $now->copy()->subDay(),
            'patient_arrived_at' => $now->copy()->setTime(7, 20),
            'fasting_confirmed' => true,
            'entered_room_at' => $now->copy()->setTime(7, 40),
            'anesthesia_start' => $now->copy()->setTime(8, 0),
            'incision_at' => $now->copy()->setTime(8, 30),
            'closure_at' => $now->copy()->setTime(9, 35),
            'exit_at' => $now->copy()->setTime(9, 50),
            'priority' => 'electiva',
            'asa' => 'II',
            'diagnosis_pre' => 'Desviación septal con obstrucción nasal',
            'procedure_planned' => 'Rinoplastia funcional con septoplastia',
            'anesthesia_type' => 'General balanceada',
            'created_by' => $user?->id,
        ]);

        // Fotografías clínicas demo (placeholders generados por GD) Pre-QX / Post-QX inmediato.
        if (function_exists('imagecreatetruecolor')) try {
            $disk = config('filesystems.uploads_disk');
            $mkPng = function (string $label, array $rgb) {
                $im = imagecreatetruecolor(600, 600);
                imagefill($im, 0, 0, imagecolorallocate($im, $rgb[0], $rgb[1], $rgb[2]));
                imagestring($im, 5, 235, 290, $label, imagecolorallocate($im, 255, 255, 255));
                ob_start(); imagepng($im); $d = ob_get_clean(); imagedestroy($im);
                return $d;
            };
            foreach ([['pre_qx', 'PRE-QX', [19, 132, 115]], ['post_qx_inmediato', 'POST-QX', [27, 33, 59]]] as [$cat, $lbl, $rgb]) {
                if (! ClinicalPhoto::where('study_id', $study->id)->where('category', $cat)->exists()) {
                    $path = "photos/{$study->id}/demo-{$cat}.png";
                    Storage::disk($disk)->put($path, $mkPng($lbl, $rgb));
                    ClinicalPhoto::create([
                        'study_id' => $study->id, 'patient_id' => $patient->id, 'category' => $cat,
                        'path' => $path, 'original_name' => "{$cat}.png", 'mime' => 'image/png',
                        'captured_at' => $now, 'notes' => "Demo {$lbl}", 'uploaded_by' => $user?->id,
                    ]);
                }
            }
        } catch (\Throwable $e) {
            $this->command?->warn('DemoSurgicalDocsSeeder: fotos demo no subidas ('.$e->getMessage().')');
        }

        // Insumos consumidos demo (con costo) — para la Hoja de insumos / gasto quirúrgico.
        //
        // Antes este bloque creaba las líneas de consumo a mano con firstOrCreate:
        // el expediente decía que se gastaron 6 pares de guantes, Inventarios seguía
        // con los de antes y la bitácora de movimientos en CERO. Y «Guardar» desde la
        // pantalla no lo arreglaba, porque el guardado trabaja por DELTA: con lo mismo
        // registrado que enviado, el delta daba cero y no había nada que mover.
        //
        // Ahora pasa por la MISMA puerta que el botón (MaterialConsumptionService),
        // así el sistema sembrado se comporta como el de verdad. `sync()` es
        // idempotente por delta: correr el seeder dos veces no descuenta dos veces.
        //
        // Y ahora el consumo se RECHAZA si no hay existencia (antes se recortaba
        // en silencio e inflaba el almacén al corregir), así que el sembrado hace
        // lo que haría el almacén de verdad: primero la ENTRADA de mercancía,
        // después el consumo. Sembrar un gasto sin la compra que lo respalda era
        // exactamente lo que producía existencias imposibles.
        $insumosDemo = [];
        foreach ([
            ['Guantes estériles par', 'Par', 18.00, 6],
            ['Gasas estériles 10x10', 'Paquete', 12.50, 4],
            ['Sutura nylon 4-0', 'Pieza', 45.00, 3],
            ['Lidocaína 2% 50 ml', 'Frasco', 32.00, 1],
        ] as [$mname, $unit, $cost, $qty]) {
            $mat = Material::firstOrCreate(['name' => $mname], ['measure_unit' => $unit, 'cost' => $cost, 'active' => true]);
            $insumosDemo[] = ['material_id' => $mat->id, 'quantity' => $qty];

            // Existencia inicial idempotente POR LÍNEA: solo repone cuando NO
            // alcanza para el consumo demo, y nunca suma sobre lo que ya hay.
            // Correr el seeder dos veces deja el almacén exactamente igual (la
            // segunda vez ya alcanza, así que no toca nada y el delta es cero).
            $stock = \App\Models\MaterialStock::firstOrCreate(
                ['material_id' => $mat->id, 'branch_id' => $study->branch_id],
                ['quantity' => 0],
            );
            if ((float) $stock->quantity < $qty) {
                $stock->update(['quantity' => $qty * 10]);
            }
        }
        app(\App\Services\MaterialConsumptionService::class)->sync($study, $insumosDemo, $user?->id);
        // Repara instalaciones ya sembradas con el método viejo (consumo sin baja):
        // aplica SOLO lo que no tiene su movimiento en la bitácora, así que correrlo
        // de nuevo no descuenta dos veces y cada reparación queda documentada.
        app(\App\Services\MaterialConsumptionService::class)->backfillMissingMovements($study);

        // Cotización demo (presupuesto previo al cobro). IVA 16% recalculado.
        if (! Quote::where('patient_id', $patient->id)->exists()) {
            $qItems = [
                ['description' => 'Rinoplastia funcional con septoplastia', 'quantity' => 1, 'unit_price' => 35000],
                ['description' => 'Valoración preanestésica', 'quantity' => 1, 'unit_price' => 1800],
            ];
            $qSub = collect($qItems)->sum(fn ($i) => $i['quantity'] * $i['unit_price']);
            $quote = Quote::create([
                'branch_id' => $branch->id,
                'patient_id' => $patient->id,
                'client_name' => trim(($patient->first_name ?? 'Mariana') . ' ' . ($patient->paternal_last_name ?? 'Demo')),
                'status' => 'enviada',
                'valid_until' => now()->addDays(30),
                'subtotal' => $qSub,
                'tax' => round($qSub * 0.16, 2),
                'total' => round($qSub * 1.16, 2),
                'notes' => 'Incluye honorarios médicos y derechos de quirófano. No incluye estudios de laboratorio.',
                'created_by' => $user?->id,
            ]);
            foreach ($qItems as $qi) {
                $quote->items()->create($qi + ['line_total' => $qi['quantity'] * $qi['unit_price']]);
            }
        }

        // Diagnósticos CIE del procedimiento (se imprimen en nota Qx / notas clínicas / receta).
        StudyDiagnosis::firstOrCreate(
            ['study_id' => $study->id, 'cie_code' => 'J34.2'],
            ['cie_title' => 'Desviación del tabique nasal', 'kind' => 'preop', 'is_primary' => true, 'created_by' => $user?->id],
        );
        StudyDiagnosis::firstOrCreate(
            ['study_id' => $study->id, 'cie_code' => 'CA0J.0'],
            ['cie_title' => 'Obstrucción nasal (CIE-11)', 'kind' => 'postop', 'is_primary' => false, 'created_by' => $user?->id],
        );

        // Costo del procedimiento (para estado de cuenta y reportes de utilidad/margen).
        StudyCost::firstOrCreate(
            ['study_id' => $study->id, 'study_type_id' => $type->id],
            ['price' => 35000, 'doctor_fee' => 12000, 'technician_fee' => 3000, 'material_cost' => 5000],
        );

        // Implantes/prótesis demo (trazabilidad serie/lote/caducidad).
        Implant::firstOrCreate(
            ['study_id' => $study->id, 'serial_number' => 'SN-DEMO-00123'],
            [
                'patient_id' => $patient->id,
                'description' => 'Implante mamario de silicón',
                'brand' => 'Mentor',
                'model' => 'MemoryGel 350cc',
                'lot_number' => 'L-2026-08',
                'expiry_date' => now()->addYears(4),
                'laterality' => 'bilateral',
                'quantity' => 2,
                'notes' => 'Colocación subglandular. Etiqueta en expediente físico.',
                'registered_by' => $user?->id,
            ],
        );

        // Hoja de anestesia
        AnesthesiaRecord::firstOrCreate(['study_id' => $study->id], [
            'anesthesiologist_id' => $anesth->id,
            'asa' => 'II',
            'mallampati' => 'I',
            'fasting_hours' => 8,
            'technique' => 'General balanceada',
            'premedication' => 'Midazolam 2 mg IV',
            'fluids_ml' => 900,
            'blood_loss_ml' => 50,
            'urine_ml' => 300,
            'pre_assessment' => 'Paciente ASA II, vía aérea Mallampati I, ayuno de 8 h. Sin alergias conocidas. Apta para anestesia general balanceada.',
            'trans_events' => [
                ['hora' => '08:10', 'ta' => '118/76', 'fc' => 72, 'spo2' => 99, 'farmaco' => 'Propofol', 'dosis' => '150 mg IV', 'nota' => 'Inducción sin incidentes'],
                ['hora' => '08:15', 'ta' => '110/70', 'fc' => 68, 'spo2' => 99, 'farmaco' => 'Fentanilo', 'dosis' => '100 µg IV', 'nota' => 'Intubación orotraqueal al primer intento'],
                ['hora' => '09:00', 'ta' => '112/72', 'fc' => 70, 'spo2' => 99, 'farmaco' => 'Sevoflurano', 'dosis' => '2 %', 'nota' => 'Mantenimiento estable'],
                ['hora' => '09:40', 'ta' => '116/74', 'fc' => 74, 'spo2' => 98, 'farmaco' => '', 'dosis' => '', 'nota' => 'Emersión y extubación sin complicaciones'],
            ],
            'aldrete' => ['actividad' => 2, 'respiracion' => 2, 'circulacion' => 2, 'conciencia' => 2, 'saturacion' => 2],
            'aldrete_total' => 10,
            'discharge_fit' => true,
            'post_notes' => 'Recuperación sin eventos. Aldrete 10/10. Apta para alta a piso.',
            'finalized_at' => $now,
        ]);

        // Cirugía segura (checklist OMS)
        // Estructura por ítem {answer, by, at} con las claves canónicas de SurgicalChecklist::ITEMS.
        $chkBy = 'Enf. Lucía Circulante';
        $chkAnswer = fn (string $answer, string $at) => ['answer' => $answer, 'by' => $chkBy, 'at' => $now->copy()->setTimeFromTimeString($at)->toIso8601String()];
        SurgicalChecklist::firstOrCreate(['study_id' => $study->id], [
            'sign_in' => [
                'identidad' => $chkAnswer('si', '07:55'),
                'sitio_marcado' => $chkAnswer('si', '07:55'),
                'anestesia_lista' => $chkAnswer('si', '07:56'),
                'oximetro' => $chkAnswer('si', '07:56'),
                'alergias' => $chkAnswer('si', '07:57'),
                'via_aerea' => $chkAnswer('si', '07:57'),
                'profilaxis_antitrombotica' => $chkAnswer('si', '07:58'),
            ],
            'time_out' => [
                'equipo_presentado' => $chkAnswer('si', '08:25'),
                'confirmacion' => $chkAnswer('si', '08:25'),
                'antibiotico' => $chkAnswer('si', '08:26'),
                'imagenes' => $chkAnswer('na', '08:26'),
                'pasos_criticos' => $chkAnswer('si', '08:27'),
                'sangre_disponible' => $chkAnswer('na', '08:27'),
                'esterilizacion' => $chkAnswer('si', '08:28'),
            ],
            'sign_out' => [
                'procedimiento_registrado' => $chkAnswer('si', '09:45'),
                'conteo' => $chkAnswer('si', '09:45'),
                'etiquetado' => $chkAnswer('na', '09:46'),
                'equipo_problemas' => $chkAnswer('si', '09:46'),
                'plan_recuperacion' => $chkAnswer('si', '09:47'),
            ],
            'completed_at' => $now->copy()->setTime(9, 47),
        ]);

        // Consentimiento informado
        ConsentForm::firstOrCreate(['study_id' => $study->id, 'type' => 'procedimiento'], [
            'patient_id' => $patient->id,
            'created_by' => $user?->id,
            'content' => "Yo, la paciente, declaro que se me ha explicado en lenguaje claro el procedimiento de rinoplastia funcional, sus objetivos, los beneficios esperados, los riesgos y posibles complicaciones (sangrado, infección, resultado estético no deseado), así como las alternativas de tratamiento. He tenido oportunidad de preguntar y mis dudas fueron resueltas. Autorizo libremente la realización del procedimiento y la administración de anestesia.",
            'witness' => 'Lic. Testigo Demo',
            'witness2' => 'C. Rosa Pérez Gómez',
            'signed_at' => $now,
        ]);

        // Nota quirúrgica (postoperatoria)
        SurgicalNote::firstOrCreate(['study_id' => $study->id], [
            'created_by' => $user?->id,
            // Equipo alineado con el catálogo (mismos que la cirugía de AgendaQX).
            'surgeon_id' => $surgeon->id,
            'assistant_surgeon_id' => $assistant->id,
            'anesthesiologist_id' => $anesth->id,
            'instrumentista_id' => $instrumentista->id,
            'circulante_id' => $circulante->id,
            'surgeon' => $surgeon->name,
            'anesthesiologist' => $anesth->name,
            'assistants' => $assistant->name,
            'diagnosis_pre_op' => 'Desviación septal con obstrucción nasal',
            'diagnosis_post_op' => 'Desviación septal corregida',
            'operacion_planeada' => 'Rinoplastia funcional con septoplastia',
            'operacion_realizada' => 'Rinoplastia funcional con septoplastia',
            'surgery_time' => 90,
            'findings' => 'Desviación septal posterior derecha. Cornetes inferiores hipertróficos.',
            'procedure_description' => 'Bajo anestesia general, asepsia y antisepsia. Abordaje abierto. Resección de espolón septal, reposicionamiento del cartílago, turbinoplastia inferior bilateral. Hemostasia cuidadosa. Cierre por planos. Ferulización nasal.',
            'gauze_count' => 20,
            'bleeding_ml' => 50,
            'plan_postoperatorio' => 'Analgesia, antibiótico profiláctico, cabecera elevada, retiro de férula en 7 días.',
            'pronostico' => 'Bueno para la función y la vida.',
            'finalized_at' => $now,
        ]);

        // Notas clínicas: ingreso + evolución
        ClinicalNote::firstOrCreate(['study_id' => $study->id, 'type' => 'ingreso'], [
            'patient_id' => $patient->id, 'user_id' => $user?->id, 'note_group' => 1, 'is_current' => true, 'version' => 1,
            'content' => 'Paciente femenina de 40 años que ingresa de forma programada para rinoplastia funcional. Niega comorbilidades. Signos vitales estables. Se realiza valoración preanestésica. Pendiente procedimiento quirúrgico.',
            'finalized_at' => $now,
        ]);
        ClinicalNote::firstOrCreate(['study_id' => $study->id, 'type' => 'evolucion'], [
            'patient_id' => $patient->id, 'user_id' => $user?->id, 'note_group' => 2, 'is_current' => true, 'version' => 1,
            'content' => 'Postoperatorio inmediato sin complicaciones. Dolor controlado con analgesia. Tolera vía oral. Deambula sin dificultad. Se egresa con indicaciones por escrito.',
            'finalized_at' => $now,
        ]);
        // Nota de egreso estructurada (NOM-004 §8.9 + NOM-026)
        $egresoStructured = [
            'motivo_egreso' => 'Mejoría — alta a domicilio',
            'diagnosticos_finales' => 'Postoperada de rinoplastia funcional sin complicaciones.',
            'resumen_evolucion' => 'Evolución satisfactoria; recuperación anestésica completa (Aldrete 10/10), sin sangrado activo, tolera vía oral, deambula y micción espontánea.',
            'manejo_estancia' => 'Anestesia general balanceada, rinoseptumplastia funcional, analgesia y antibiótico IV, vigilancia en recuperación.',
            'problemas_pendientes' => 'Ninguno.',
            'plan_tratamiento' => 'Analgesia y antibiótico VO por 7 días según receta; cabecera elevada; no esfuerzos.',
            'recomendaciones' => 'Datos de alarma: sangrado abundante, fiebre >38.5°C, dificultad respiratoria — acudir de inmediato. Cita de retiro de férula en 7 días.',
            'acompanante' => 'Luis Pérez Gómez (esposo)',
            'pronostico' => 'Bueno para la vida y la función.',
        ];
        ClinicalNote::firstOrCreate(['study_id' => $study->id, 'type' => 'egreso'], [
            'patient_id' => $patient->id, 'user_id' => $user?->id, 'note_group' => 3, 'is_current' => true, 'version' => 1,
            'structured' => $egresoStructured,
            'content' => collect($egresoStructured)->map(fn ($v, $k) => ucfirst(str_replace('_', ' ', $k)) . ': ' . $v)->implode("\n"),
            'finalized_at' => $now,
        ]);
        // Hoja de Ingreso/Admisión (NOM-004 + NOM-026)
        \App\Models\AdmissionRecord::firstOrCreate(['study_id' => $study->id], [
            'patient_id' => $patient->id,
            'admitted_at' => $now->copy()->subHours(6),
            'admission_type' => 'programada',
            'service' => 'Cirugía ambulatoria',
            'responsible_name' => 'Luis Pérez Gómez',
            'responsible_relationship' => 'Esposo',
            'responsible_phone' => '614 555 0134',
            'companion_name' => 'Luis Pérez Gómez',
            'companion_phone' => '614 555 0134',
            'emergency_contact_name' => 'María Gómez de Pérez',
            'emergency_contact_phone' => '614 555 0198',
            'belongings' => 'Teléfono celular y anillo entregados al esposo.',
            'rights_card_given' => true,
            'privacy_notice_given' => true,
            'admitted_by' => $user?->id,
            'finalized_at' => $now,
        ]);

        // Laboratorios preoperatorios (NOM-026): solicitud con resultados demo (uno anormal).
        if (! \App\Models\LabOrder::where('study_id', $study->id)->exists()) {
            $labOrder = \App\Models\LabOrder::create([
                'study_id' => $study->id, 'patient_id' => $patient->id,
                'ordered_by' => $user?->id, 'status' => 'parcial',
                'created_at' => $now->copy()->subDays(2), 'updated_at' => $now->copy()->subDays(2),
                'notes' => 'Estudios preoperatorios. Presentar resultados en admisión.',
            ]);
            $labOrder->items()->createMany([
                [
                    'test_key' => 'bh', 'test_name' => \App\Models\LabOrder::TESTS['bh']['name'], 'loinc' => '58410-2',
                    'status' => 'cargado', 'resulted_at' => $now->copy()->subDays(2), 'has_abnormal' => true,
                    'values' => [
                        ['label' => 'Hemoglobina', 'value' => '10.9', 'unit' => 'g/dL', 'ref_low' => 12, 'ref_high' => 16, 'abnormal' => true],
                        ['label' => 'Leucocitos', 'value' => '6.8', 'unit' => 'x10³/µL', 'ref_low' => 4.5, 'ref_high' => 11, 'abnormal' => false],
                        ['label' => 'Plaquetas', 'value' => '250', 'unit' => 'x10³/µL', 'ref_low' => 150, 'ref_high' => 450, 'abnormal' => false],
                    ],
                ],
                [
                    'test_key' => 'qs', 'test_name' => \App\Models\LabOrder::TESTS['qs']['name'], 'loinc' => '24323-8',
                    'status' => 'cargado', 'resulted_at' => $now->copy()->subDays(2),
                    'values' => [
                        ['label' => 'Glucosa', 'value' => '92', 'unit' => 'mg/dL', 'ref_low' => 70, 'ref_high' => 100, 'abnormal' => false],
                        ['label' => 'Creatinina', 'value' => '0.8', 'unit' => 'mg/dL', 'ref_low' => 0.6, 'ref_high' => 1.2, 'abnormal' => false],
                    ],
                ],
                ['test_key' => 'tiempos', 'test_name' => \App\Models\LabOrder::TESTS['tiempos']['name'], 'loinc' => '34528-0'],
                ['test_key' => 'ego', 'test_name' => \App\Models\LabOrder::TESTS['ego']['name'], 'loinc' => '24356-8'],
            ]);
        }

        // Alerta demo del motor de alertas (campana).
        \App\Models\Alert::firstOrCreate(['title' => 'Bienvenida al motor de alertas'], [
            'created_by' => $user?->id, 'severity' => 'info', 'kind' => 'sistema',
            'message' => 'Desde la campana puedes crear alertas manuales para un usuario o para todo el equipo.',
        ]);

        // Kárdex de enfermería + medicamentos
        $kardex = NursingKardex::firstOrCreate(['study_id' => $study->id], [
            'patient_id' => $patient->id,
            'diet' => 'Blanda, tolerancia progresiva',
            'notes' => 'Vigilar sangrado nasal. Cabecera a 30°.',
            'updated_by' => $user?->id,
        ]);
        if ($kardex->meds()->count() === 0) {
            foreach ([
                ['medication' => 'Ceftriaxona', 'dose' => '1 g', 'frequency' => 'c/12 h', 'route' => 'IV', 'schedule' => '08:00, 20:00'],
                ['medication' => 'Ketorolaco', 'dose' => '30 mg', 'frequency' => 'c/8 h', 'route' => 'IV', 'schedule' => '08:00, 16:00, 00:00'],
                ['medication' => 'Paracetamol', 'dose' => '1 g', 'frequency' => 'c/8 h', 'route' => 'VO', 'schedule' => '10:00, 18:00, 02:00'],
            ] as $m) {
                NursingKardexMed::create($m + [
                    'nursing_kardex_id' => $kardex->id,
                    'shift_morning' => true, 'shift_evening' => true, 'shift_night' => true,
                    'created_by' => $user?->id,
                ]);
            }
        }

        // Nota de enfermería (turno)
        NursingRecord::firstOrCreate(['study_id' => $study->id, 'shift' => 'matutino'], [
            'nurse_id' => $user?->id,
            'vitals' => ['ta' => '120/80', 'fc' => 76, 'fr' => 16, 'temp' => 36.5, 'spo2' => 98],
            'meds_administered' => [
                ['farmaco' => 'Ceftriaxona', 'dosis' => '1 g', 'via' => 'IV', 'hora' => '08:00'],
                ['farmaco' => 'Ketorolaco', 'dosis' => '30 mg', 'via' => 'IV', 'hora' => '10:00'],
            ],
            'liquids' => ['ingeridos' => 500, 'eliminados' => 400],
            'observations' => 'Paciente tranquila, sin sangrado activo. Apósito nasal limpio y seco.',
        ]);

        // Receta médica
        Prescription::firstOrCreate(['study_id' => $study->id, 'is_current' => true], [
            'patient_id' => $patient->id, 'user_id' => $user?->id, 'note_group' => 1, 'version' => 1,
            'diagnosis' => 'Postoperatorio de rinoplastia funcional',
            'items' => [
                ['medication' => 'Amoxicilina/Clavulánico 875/125 mg', 'dose' => '1 tableta', 'route' => 'VO', 'frequency' => 'cada 12 h', 'duration' => '7 días'],
                ['medication' => 'Paracetamol 500 mg', 'dose' => '1 tableta', 'route' => 'VO', 'frequency' => 'cada 8 h', 'duration' => '5 días'],
                ['medication' => 'Naproxeno 250 mg', 'dose' => '1 tableta', 'route' => 'VO', 'frequency' => 'cada 12 h', 'duration' => '5 días'],
            ],
            'indications' => 'Reposo relativo 7 días. No sonarse la nariz. Cabecera elevada al dormir. Acudir a urgencias si hay sangrado abundante o fiebre. Cita de control en 7 días para retiro de férula.',
            'finalized_at' => $now,
        ]);

        // ── Agenda viva: cirugías PRÓXIMAS para que AgendaQX no luzca vacía ──────────
        // 3 casos programados en los siguientes días (estado agendado; sin documentos clínicos).
        $upcoming = [
            ['days' => 1, 'time' => '09:00', 'minutes' => 120, 'type' => '%lefaroplastia%', 'status' => 'confirmada'],
            ['days' => 2, 'time' => '11:30', 'minutes' => 180, 'type' => '%iposucci%', 'status' => 'confirmada'],
            ['days' => 5, 'time' => '08:30', 'minutes' => 90, 'type' => '%inoplastia%', 'status' => 'por_confirmar'],
        ];
        $candidates = Patient::where('id', '!=', $patient->id)->orderBy('id')->take(3)->get();
        foreach ($upcoming as $i => $slot) {
            $futurePatient = $candidates[$i] ?? $patient;
            $futureType = StudyType::where('name', 'like', $slot['type'])->first() ?? $type;
            $start = now()->addDays($slot['days'])->setTimeFromTimeString($slot['time']);
            $exists = Surgery::where('patient_id', $futurePatient->id)->where('scheduled_start', '>', now())->exists();
            if ($exists) {
                continue;
            }
            $futureStudy = Study::create([
                'patient_id' => $futurePatient->id,
                'branch_id' => $branch->id,
                'payer_id' => $payer?->id,
                'doctor_id' => $doctor?->id,
                'study_date' => $start,
                'status' => StudyStatus::AGENDADO,
                'notes' => 'Cirugía programada (demo).',
            ]);
            if ($futureType) {
                $futureStudy->studyTypes()->syncWithoutDetaching([$futureType->id]);
            }
            Surgery::create([
                'study_id' => $futureStudy->id,
                'branch_id' => $branch->id,
                'patient_id' => $futurePatient->id,
                'operating_room_id' => $room->id,
                'surgeon_id' => $surgeon->id,
                'anesthesiologist_id' => $anesth->id,
                'payer_id' => $payer?->id,
                'scheduled_start' => $start,
                'scheduled_end' => $start->copy()->addMinutes($slot['minutes']),
                'estimated_minutes' => $slot['minutes'],
                'status' => $slot['status'],
                'priority' => 'electiva',
                'diagnosis_pre' => 'Valoración preoperatoria completa',
                'procedure_planned' => $futureType?->name ?? 'Procedimiento quirúrgico',
                'anesthesia_type' => 'General balanceada',
                'confirmed_at' => $slot['status'] === 'confirmada' ? now() : null,
                'created_by' => $user?->id,
            ]);
        }
    }

    /**
     * Demo: rueda a HOY (conservando hora) los estudios de las pacientes DEMO
     * insignia (Mariana Demo Quirúrgico y Regina Demo Implantes) para que la Lista de
     * Trabajo y la bandeja las muestren todos los días del demo. No toca estado ni pagos.
     */
    public static function refreshDemoDates(): int
    {
        $ids = \App\Models\Patient::where('paternal_last_name', 'Demo')
            ->whereIn('maternal_last_name', ['Quirúrgico', 'Implantes'])
            ->pluck('id');
        $moved = 0;
        \App\Models\Study::whereIn('patient_id', $ids)->get()->each(function ($s) use (&$moved) {
            $current = \Illuminate\Support\Carbon::parse($s->study_date);
            if ($current->isToday()) {
                return;
            }
            $new = \Illuminate\Support\Carbon::today()->setTime((int) $current->format('H'), (int) $current->format('i'));
            $end = $s->scheduled_end
                ? $new->copy()->addMinutes(max(30, \Illuminate\Support\Carbon::parse($s->scheduled_end)->diffInMinutes($current)))
                : null;
            $s->forceFill(['study_date' => $new, 'scheduled_end' => $end])->save();
            $moved++;
        });

        return $moved;
    }
}
