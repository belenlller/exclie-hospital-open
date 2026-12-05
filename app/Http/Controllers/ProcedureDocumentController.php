<?php

namespace App\Http\Controllers;

use App\Models\AnesthesiaRecord;
use App\Models\AuditLog;
use App\Models\ClinicalNote;
use App\Models\ConsentForm;
use App\Models\NursingKardex;
use App\Models\NursingRecord;
use App\Models\Prescription;
use App\Models\Study;
use App\Models\SurgicalChecklist;
use App\Models\SurgicalNote;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;

/**
 * Impresión de los documentos clínicos del procedimiento sobre el membrete de la clínica
 * (pdf.clinical-layout). Cada documento se renderiza con dompdf y se transmite inline.
 * Acceso a PHI auditado (append-only) en cada generación.
 */
class ProcedureDocumentController extends Controller
{
    /** Carga el estudio con paciente/médico y registra el acceso a PHI. */
    private function study(int $id, string $action): Study
    {
        $study = Study::with(['patient', 'doctor', 'studyTypes'])->findOrFail($id);

        // IDOR: control a nivel de objeto (sucursal / médico asignado), no solo gate de rol.
        \Illuminate\Support\Facades\Gate::authorize('view', $study);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => $action,
            'patient_id' => $study->patient_id,
            'study_id' => $study->id,
            'model_type' => Study::class,
            'model_id' => $study->id,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);

        return $study;
    }

    private function render(string $view, array $data, string $file)
    {
        // Impreso HTML (membrete de la clínica) — se imprime desde el navegador (window.print).
        // `isBlank` lo consume el layout/los formatos para marcar el FORMATO EN BLANCO.
        return view($view, $data + ['isBlank' => $data['isBlank'] ?? false]);
    }

    /**
     * Instancia vacía del registro, para imprimir el FORMATO EN BLANCO cuando el procedimiento
     * todavía no tiene ese documento capturado.
     *
     * Antes cada uno de estos impresos moría con un 404 crudo ("404 | Not Found", sin membrete
     * ni explicación) en cuanto se pedía desde el menú Imprimir de un procedimiento nuevo — que
     * es justo cuando más se necesita: en el hospital se imprime el formato vacío para llenarlo
     * a mano en el quirófano y digitalizarlo después. Ahora siempre sale la hoja membretada, con
     * los datos que ya haya y los campos restantes en blanco.
     *
     * Los casts a `array` devuelven null en un modelo nuevo y los formatos los recorren, así que
     * se inicializan como arreglo vacío.
     */
    private function blankRecord(string $class)
    {
        $record = new $class();
        foreach ($record->getCasts() as $attribute => $cast) {
            if (in_array($cast, ['array', 'json', 'collection'], true)) {
                $record->setAttribute($attribute, []);
            }
        }

        return $record;
    }

    /**
     * Firma autógrafa (PNG) como data URI para empalmarla en el impreso. Null si no hay.
     * Busca en uploads_disk (firmas del personal quirúrgico) y en 'public' (firmas de User).
     */
    private function signatureDataUri(?string $path): ?string
    {
        if (! $path) {
            return null;
        }
        foreach ([config('filesystems.uploads_disk'), 'public'] as $diskName) {
            $disk = Storage::disk($diskName);
            if ($disk->exists($path)) {
                return 'data:image/png;base64,' . base64_encode($disk->get($path));
            }
        }

        return null;
    }

    /**
     * El médico que firma una receta, o `null` si no hay ninguno identificable.
     *
     * Devolver `null` es una respuesta legítima y deliberada: mejor una línea en blanco para
     * firma autógrafa que el nombre de quien capturó. Lo que no puede pasar es que un documento
     * que debe llevar cédula salga con el nombre de una cuenta administrativa.
     *
     * @return \App\Models\Doctor|\App\Models\Surgeon|null
     */
    private function medicoQueFirmaLaReceta(Prescription $record, Study $study): ?object
    {
        // 1. El médico credencializado que la receta declara (el mismo que usa la receta
        //    controlada). Es el dato correcto por construcción.
        if ($record->doctor_id && ($doctor = $record->doctor)?->professional_id) {
            return $doctor;
        }

        // 2. El cirujano de la cirugía ligada. En una clínica quirúrgica el prescriptor del
        //    postoperatorio es quien operó; su expediente credencializado tiene la cédula de
        //    especialidad, y el catálogo quirúrgico tiene la profesional.
        $cirujano = $study->surgery?->surgeon;
        if ($cirujano?->doctor?->professional_id) {
            return $cirujano->doctor;
        }
        if ($cirujano?->professional_id) {
            return $cirujano;
        }

        // 3. Nadie identificable: la plantilla imprime la línea en blanco.
        return null;
    }

    public function anesthesia(Request $r, int $id)
    {
        $study = $this->study($id, 'PROC_ANESTHESIA_PDF');
        $record = AnesthesiaRecord::where('study_id', $id)->first() ?: $this->blankRecord(AnesthesiaRecord::class);
        $isBlank = ! $record->exists;
        $study->loadMissing('surgery.anesthesiologist');
        $signer = $study->surgery?->anesthesiologist;
        // Firma autógrafa SOLO si el documento está firmado/finalizado.
        $signature = $record->finalized_at ? $this->signatureDataUri($signer?->signature_path) : null;
        $signerName = $signer?->name;
        $signerCedula = $signer?->professional_id;
        // Laboratorios preoperatorios con resultado, para la valoración preanestésica
        // (el formato de referencia los transcribe a mano; aquí se pueblan del sistema).
        $labItems = \App\Models\LabOrderItem::whereHas('order', fn ($q) => $q->where('study_id', $id))
            ->whereNotNull('resulted_at')->orderBy('resulted_at')->get();
        return $this->render('print.procedure.anesthesia', compact('study', 'record', 'signature', 'signerName', 'signerCedula', 'labItems', 'isBlank'), "anestesia-{$id}.pdf");
    }

    /**
     * Valoración pre-anestésica (formato de la clínica p.10). Los laboratorios que el
     * anestesiólogo no transcribió se toman de los resultados capturados en Laboratorios y se
     * marcan como tales en el impreso.
     */
    public function preAnesthesia(Request $r, int $id)
    {
        $study = $this->study($id, 'PROC_PRE_ANESTHESIA_PDF');
        $record = AnesthesiaRecord::where('study_id', $id)->first() ?: $this->blankRecord(AnesthesiaRecord::class);
        $isBlank = ! $record->exists;
        $study->loadMissing(['surgery.anesthesiologist', 'diagnoses']);
        $signer = $study->surgery?->anesthesiologist;
        $signature = $record->finalized_at ? $this->signatureDataUri($signer?->signature_path) : null;
        $signerName = $signer?->name;
        $signerCedula = $signer?->professional_id;
        $labItems = \App\Models\LabOrderItem::whereHas('order', fn ($q) => $q->where('study_id', $id))
            ->whereNotNull('resulted_at')->orderBy('resulted_at')->get();
        $labPrefill = AnesthesiaRecord::labPrefill($labItems);

        return $this->render('print.procedure.pre-anesthesia',
            compact('study', 'record', 'signature', 'signerName', 'signerCedula', 'labPrefill', 'isBlank'),
            "valoracion-preanestesica-{$id}.pdf");
    }

    public function checklist(Request $r, int $id)
    {
        $study = $this->study($id, 'PROC_CHECKLIST_PDF');
        $record = SurgicalChecklist::where('study_id', $id)->first() ?: $this->blankRecord(SurgicalChecklist::class);
        $isBlank = ! $record->exists;
        return $this->render('print.procedure.checklist', compact('study', 'record', 'isBlank'), "cirugia-segura-{$id}.pdf");
    }

    /** Tarjeta(s) de implante de la paciente: una tarjeta tipo cartera por dispositivo. */
    public function implantCard(Request $r, int $id)
    {
        $study = $this->study($id, 'PROC_IMPLANT_CARD_PDF');
        $implants = \App\Models\Implant::where('study_id', $id)->orderBy('id')->get();
        $isBlank = $implants->isEmpty();
        // Tarjeta en blanco: la que se entrega a la paciente con los datos del dispositivo
        // escritos a mano cuando aún no se capturó la trazabilidad.
        if ($isBlank) {
            $implants = collect([$this->blankRecord(\App\Models\Implant::class)]);
        }

        return $this->render('print.procedure.implant-card', compact('study', 'implants', 'isBlank'), "tarjeta-implante-{$id}.pdf");
    }

    public function consent(Request $r, int $id)
    {
        $study = $this->study($id, 'PROC_CONSENT_PDF');
        $records = ConsentForm::where('study_id', $id)->get();
        $isBlank = $records->isEmpty();
        // En blanco se imprime la carta de consentimiento de procedimiento (la que exige
        // NOM-004 §10.1.1 con 5 firmas), con el texto y las firmas por llenar.
        if ($isBlank) {
            $blank = $this->blankRecord(ConsentForm::class);
            $blank->setAttribute('type', 'procedimiento');
            // El formato en blanco sale con el texto de la clínica (plantilla vigente) y los
            // campos por llenar, no con renglones vacíos.
            $blank->setAttribute('content', \App\Support\ConsentTemplates::all()['procedimiento'] ?? null);
            $records = collect([$blank]);
        }
        // Programación (lugar/fecha/hora) y procedimiento planeado para el encabezado
        // del consentimiento — se pueblan de datos, nunca pre-impresos (white label).
        $study->loadMissing(['surgery.surgeon', 'surgery.operatingRoom', 'surgery.branch']);
        return $this->render('print.procedure.consent', compact('study', 'records', 'isBlank'), "consentimiento-{$id}.pdf");
    }

    public function surgicalNote(Request $r, int $id)
    {
        $study = $this->study($id, 'PROC_SURGICAL_NOTE_PDF');
        $record = SurgicalNote::with([
            'surgeonRef', 'assistantSurgeon', 'secondAssistantSurgeon', 'anesthesiologistRef',
            'instrumentista', 'circulante',
        ])->where('study_id', $id)->first() ?: $this->blankRecord(SurgicalNote::class);
        $isBlank = ! $record->exists;
        $study->loadMissing(['surgery.surgeon', 'payer']);
        $signer = $study->surgery?->surgeon;
        // Firma autógrafa SOLO si la nota está firmada/finalizada.
        $signature = $record->finalized_at ? $this->signatureDataUri($signer?->signature_path) : null;
        $signerName = $signer?->name ?? $record->surgeon;
        $signerCedula = $signer?->professional_id;
        $diagnoses = $study->diagnoses()->get();
        return $this->render('print.procedure.surgical-note', compact('study', 'record', 'signature', 'signerName', 'signerCedula', 'diagnoses', 'isBlank'), "nota-quirurgica-{$id}.pdf");
    }

    /**
     * Notas clínicas — lista evolutiva. Sin `?type=` imprime TODO el expediente de notas en
     * orden cronológico; con `?type=` (ingreso, pre_operatoria, evolucion, egreso) imprime
     * solo esa serie, que es lo que pide cada pestaña de la estación.
     */
    public function clinicalNotes(Request $r, int $id)
    {
        $study = $this->study($id, 'PROC_CLINICAL_NOTES_PDF');
        $type = $r->query('type');

        $records = ClinicalNote::with('author')
            ->where('study_id', $id)
            ->where('is_current', true)
            ->when($type, fn ($q) => $q->where('type', $type))
            ->orderBy('created_at')
            ->orderBy('note_group')
            ->get();
        $isBlank = $records->isEmpty();

        $diagnoses = $study->diagnoses()->get();
        // Título del impreso según la serie pedida (cada pestaña imprime lo suyo).
        $noteTypeLabel = $type ? (ClinicalNote::TYPES[$type] ?? $type) : null;

        return $this->render('print.procedure.clinical-notes', compact('study', 'records', 'diagnoses', 'noteTypeLabel', 'isBlank'), "notas-clinicas-{$id}.pdf");
    }

    /**
     * Kárdex de enfermería — ACUMULATIVO: imprime todos los kárdex del procedimiento en orden
     * cronológico. El kárdex es un formato evolutivo (uno por turno/día); imprimir solo el
     * primero dejaba fuera la medicación de los días siguientes.
     */
    public function kardex(Request $r, int $id)
    {
        $study = $this->study($id, 'PROC_KARDEX_PDF');
        $records = NursingKardex::with('meds')->where('study_id', $id)->orderBy('created_at')->get();
        $isBlank = $records->isEmpty();
        // Compatibilidad con la vista actual (un solo kárdex) + lista completa.
        $record = $records->first() ?: $this->blankRecord(NursingKardex::class);
        // Encabezado del papel (p. 13): alergias y procedimiento; sección «Soluciones» del
        // registro de soluciones parenterales/hemoderivados (una sola captura para ambas hojas).
        $study->loadMissing(['patient.allergies', 'surgery']);
        $solutions = \App\Models\NursingSolution::where('study_id', $id)->orderBy('started_at')->orderBy('id')->get();
        $diagnoses = $study->diagnoses()->get();
        return $this->render('print.procedure.kardex', compact('study', 'record', 'records', 'solutions', 'diagnoses', 'isBlank'), "kardex-{$id}.pdf");
    }

    /**
     * Laboratorios y estudios preoperatorios (NOM-026): checklist, solicitudes y resultados
     * con sus valores. Es la hoja que recepción/enfermería archiva en el expediente.
     */
    public function labs(Request $r, int $id)
    {
        $study = $this->study($id, 'PROC_LABS_PDF');
        $orders = \App\Models\LabOrder::with(['items', 'orderer'])
            ->where('study_id', $id)->orderBy('created_at')->get();
        $isBlank = $orders->isEmpty();

        // Semáforo preoperatorio: qué estudios obligatorios ya tienen resultado cargado.
        $loaded = $orders->flatMap(fn ($o) => $o->items->where('status', 'cargado')->pluck('test_key'))->unique();
        $checklist = collect(\App\Models\LabOrder::REQUIRED_PREOP)->map(fn ($key) => [
            'label' => \App\Models\LabOrder::TESTS[$key]['name'] ?? $key,
            'ok' => $loaded->contains($key),
        ])->all();

        return $this->render('print.procedure.labs', compact('study', 'orders', 'checklist', 'isBlank'), "laboratorios-{$id}.pdf");
    }

    /**
     * Índice del expediente documental: todos los archivos anexados (labs externos,
     * valoraciones, interconsultas). Sirve como carátula/acuse de lo que integra el expediente.
     */
    public function files(Request $r, int $id)
    {
        $study = $this->study($id, 'PROC_FILES_PDF');
        $records = \App\Models\ClinicalFile::with('uploader')
            ->where('patient_id', $study->patient_id)
            ->orderBy('created_at')->get();
        $isBlank = $records->isEmpty();
        return $this->render('print.procedure.files', compact('study', 'records', 'isBlank'), "archivos-{$id}.pdf");
    }

    public function nursing(Request $r, int $id)
    {
        $study = $this->study($id, 'PROC_NURSING_PDF');
        $records = NursingRecord::with('nurse')->where('study_id', $id)->get();
        $isBlank = $records->isEmpty();
        // Tiempos del procedimiento y equipo quirúrgico (formato de corta estancia).
        $study->loadMissing(['surgery.surgeon', 'surgery.anesthesiologist']);
        return $this->render('print.procedure.nursing', compact('study', 'records', 'isBlank'), "enfermeria-{$id}.pdf");
    }

    /**
     * Receta médica. Imprime la vigente (es el documento que se entrega y se firma) y, si hay
     * más de una, adjunta el histórico de recetas previas del procedimiento.
     */
    public function prescription(Request $r, int $id)
    {
        $study = $this->study($id, 'PROC_PRESCRIPTION_PDF');
        $records = Prescription::with('prescriber')->where('study_id', $id)->where('is_current', true)->orderBy('id')->get();
        $isBlank = $records->isEmpty();
        $record = $records->last() ?: $this->blankRecord(Prescription::class);
        $previous = $records->slice(0, -1);

        // QUIÉN FIRMA LA RECETA: el médico, no la cuenta que capturó.
        //
        // Antes se imprimía `$record->prescriber`, que es el USUARIO que guardó — a menudo
        // enfermería, el capturista o el administrador. En el beta test del 03-sep-2026 la
        // receta salió firmada por «Admin del Sistema · Cédula profesional: ____» con
        // Midazolam en el renglón. Una receta sin nombre y cédula de médico no es
        // válida (Reglamento de Insumos para la Salud, arts. 28-29) y es lo primero que revisa
        // una verificación de COFEPRIS.
        //
        // El dato correcto ya existía: `prescriptions.doctor_id` (el médico credencializado,
        // de donde sale la cédula) lo usa desde agosto el impreso de receta CONTROLADA. Aquí
        // se usa el mismo, con dos respaldos honestos y ninguna invención:
        //   1. el médico credencializado que la receta declara,
        //   2. el cirujano de la cirugía ligada, si tiene expediente credencializado,
        //   3. nadie: se imprime la línea en blanco para firma autógrafa.
        // Nunca la cuenta que capturó, si esa cuenta no es un médico con cédula.
        $signer = $this->medicoQueFirmaLaReceta($record, $study);
        // Firma autógrafa SOLO si la receta está finalizada Y hay médico identificado.
        $signature = $record->finalized_at && $signer ? $this->signatureDataUri($signer->signature_path ?? null) : null;
        $signerName = $signer?->name;
        $signerCedula = $signer?->professional_id;
        $diagnoses = $study->diagnoses()->get();
        return $this->render('print.procedure.prescription', compact('study', 'record', 'previous', 'signature', 'signerName', 'signerCedula', 'diagnoses', 'isBlank'), "receta-{$id}.pdf");
    }

    /**
     * RECETA DE MEDICAMENTO CONTROLADO (COFEPRIS) — el impreso «para registro» del 29-ago-2026.
     *
     * Es la misma receta del expediente, filtrada a los renglones de fracción I–III y con lo
     * que ese papel exige: médico con cédula (del módulo de médicos credencializados), fracción
     * del medicamento y la cantidad CON LETRA además de número.
     *
     * La cantidad con letra se arma AQUÍ y no en la plantilla: el impreso no calcula: recibe.
     * Y la fracción se lee del CATÁLOGO (`materials.cofepris_fraction`), no del texto que
     * escribió el médico — el nombre de un medicamento no dice de qué fracción es.
     */
    public function controlledPrescription(Request $r, int $id)
    {
        $study = $this->study($id, 'PROC_CONTROLLED_RX_PDF');

        $record = Prescription::with(['prescriber', 'doctor'])
            ->where('study_id', $id)->where('is_current', true)
            ->orderBy('id')->get()->last()
            ?: $this->blankRecord(Prescription::class);

        // Renglones controlados, resueltos contra el catálogo de productos.
        $items = is_array($record->items) ? $record->items : [];
        $ids = array_values(array_filter(array_map(
            fn ($i) => isset($i['material_id']) ? (int) $i['material_id'] : null, $items,
        )));
        $materiales = $ids === []
            ? collect()
            : \App\Models\Material::with('category')->whereIn('id', $ids)->get()->keyBy('id');

        $controlados = [];
        foreach ($items as $it) {
            $material = isset($it['material_id']) ? $materiales->get((int) $it['material_id']) : null;
            if (! $material?->requiresControlBook()) {
                continue;
            }
            $cantidad = (float) ($it['quantity_num'] ?? 0);
            $controlados[] = [
                'medication' => (string) ($it['medication'] ?? $material->name),
                'fraction_label' => $material->fraction()?->label() ?? '—',
                'presentation' => (string) ($it['presentation'] ?? $material->presentation ?? ''),
                'dose' => (string) ($it['dose'] ?? ''),
                'route' => (string) ($it['route'] ?? ''),
                'frequency' => (string) ($it['frequency'] ?? ''),
                'duration' => (string) ($it['duration'] ?? ''),
                'instructions' => (string) ($it['instructions'] ?? ''),
                'quantity_num' => rtrim(rtrim(number_format($cantidad, 2, '.', ''), '0'), '.'),
                // La defensa contra el renglón alterado: «dos (2)» no se puede volver «20».
                'quantity_letra' => \App\Support\CantidadEnLetra::de($cantidad),
                'unit' => (string) ($material->measure_unit ?? ''),
            ];
        }

        // La CÉDULA sale del médico credencializado de la receta; si la receta no lo trae
        // (recetas anteriores a este módulo), se cae al médico del procedimiento. Nunca se
        // captura ni se duplica en `prescriptions`.
        $doctor = $record->doctor ?: $study->doctor;
        $signature = $record->finalized_at ? $this->signatureDataUri($doctor?->signature_path) : null;

        return $this->render('print.procedure.controlled-prescription', [
            'study' => $study,
            'record' => $record,
            'controlados' => $controlados,
            'signature' => $signature,
            'signerName' => $doctor?->name,
            'signerCedula' => $doctor?->professional_id,
            'signerSpecialtyLicense' => $doctor?->specialty_license,
            'isBlank' => ! $record->exists,
        ], "receta-controlada-{$id}.pdf");
    }

    public function materials(Request $r, int $id)
    {
        $study = $this->study($id, 'PROC_MATERIALS_PDF');
        $records = \App\Models\StudyMaterialConsumption::with('material')->where('study_id', $id)->get();
        $isBlank = $records->isEmpty();
        return $this->render('print.procedure.materials', compact('study', 'records', 'isBlank'), "insumos-{$id}.pdf");
    }

    public function implants(Request $r, int $id)
    {
        $study = $this->study($id, 'PROC_IMPLANTS_PDF');
        $records = \App\Models\Implant::where('study_id', $id)->get();
        $isBlank = $records->isEmpty();
        return $this->render('print.procedure.implants', compact('study', 'records', 'isBlank'), "implantes-{$id}.pdf");
    }

    /**
     * HOJA DE TERAPIAS DE REHABILITACIÓN (SPEC §3) — impreso con el membrete de la casa.
     *
     * Dos usos con UNA sola ruta: sin `?session=` imprime la bitácora completa de sesiones
     * del procedimiento (lo que se archiva en el expediente); con `?session=` imprime esa
     * sesión sola, que es la hoja que se entrega o se firma en el consultorio. Una ruta y no
     * dos porque el menú Imprimir de la estación se declara con slugs ESTÁTICOS y el test de
     * paridad (`ProcedureDocumentPrintTest`) exige que cada renglón tenga su ruta con nombre.
     *
     * `session` se filtra POR `study_id` además de por su id: pedir la sesión de otra
     * paciente desde este folio no debe imprimir nada ajeno (IDOR por parámetro).
     */
    public function therapies(Request $r, int $id)
    {
        $study = $this->study($id, 'PROC_THERAPY_PDF');

        $query = \App\Models\TherapySession::with(['therapyType:id,name', 'therapist:id,name'])
            ->where('study_id', $id)
            ->orderBy('scheduled_at');

        if ($r->filled('session')) {
            $query->where('id', (int) $r->input('session'));
        }

        $records = $query->get();
        // Formato EN BLANCO: en el consultorio se imprime la hoja vacía para llenarla a mano.
        $isBlank = $records->isEmpty();

        return $this->render('print.procedure.therapies', compact('study', 'records', 'isBlank'), "terapias-{$id}.pdf");
    }

    /** Hoja de Ingreso/Admisión (NOM-004 + NOM-026). */
    public function admission(Request $r, int $id)
    {
        $study = $this->study($id, 'PROC_ADMISSION_PDF');
        $record = \App\Models\AdmissionRecord::with('admitter:id,name')->where('study_id', $id)->first()
            ?: $this->blankRecord(\App\Models\AdmissionRecord::class);
        $isBlank = ! $record->exists;
        $study->loadMissing(['surgery.surgeon', 'currentBedAssignment.bed']);
        return $this->render('print.procedure.admission', compact('study', 'record', 'isBlank'), "hoja-ingreso-{$id}.pdf");
    }

    /**
     * Nota de egreso/alta (NOM-004 §8.9 + NOM-026): nota estructurada vigente + Aldrete
     * del registro de anestesia + acuse de instrucciones postoperatorias por escrito.
     */
    public function discharge(Request $r, int $id)
    {
        $study = $this->study($id, 'PROC_DISCHARGE_PDF');
        $record = ClinicalNote::with('author')->where('study_id', $id)
            ->where('type', 'egreso')->where('is_current', true)->first()
            ?: $this->blankRecord(ClinicalNote::class);
        $anesthesia = AnesthesiaRecord::where('study_id', $id)->first();
        $prescription = Prescription::where('study_id', $id)->where('is_current', true)->latest('id')->first();

        // «FORMATO EN BLANCO» significa que no hay NADA que imprimir, y este documento se
        // arma de tres fuentes: la nota de egreso, la escala de Aldrete de la hoja de
        // anestesia y las indicaciones al alta de la receta. Mirando sólo la nota, el impreso
        // salía con el aviso «llénese a mano» ENCIMA de un Aldrete 10/10 y seis indicaciones
        // ya capturadas: quien lo lee no sabe si confiar en lo impreso o rellenarlo.
        $isBlank = ! $record->exists
            && ! $anesthesia?->exists
            && empty(array_filter((array) ($prescription?->discharge_instructions ?? [])));
        $signer = $record->author;
        $signature = $record->finalized_at ? $this->signatureDataUri($signer?->signature_path) : null;
        $diagnoses = $study->diagnoses()->get();
        return $this->render('print.procedure.discharge',
            compact('study', 'record', 'anesthesia', 'prescription', 'signature', 'diagnoses', 'isBlank'),
            "nota-egreso-{$id}.pdf");
    }

    /**
     * Ficha de identificación del paciente: carátula del expediente físico
     * (formato del establecimiento, p. 17 y 23-24).
     */
    public function patientIdCard(Request $r, int $id)
    {
        $study = $this->study($id, 'PROC_PATIENT_ID_PDF');
        $study->loadMissing('patient.allergies');
        $admission = \App\Models\AdmissionRecord::where('study_id', $id)->first();

        return $this->render('print.procedure.patient-id-card', compact('study', 'admission'),
            "ficha-identificacion-{$id}.pdf");
    }

    /**
     * Cargas de esterilización (CEYE) ligadas al procedimiento, con sus piezas de instrumental.
     * El enlace carga↔estudio lo registra CEYE (CeyeController::linkStudy).
     */
    private function sterilizationLoads(int $studyId)
    {
        return \App\Models\SterilizationLoad::whereHas('studies', fn ($q) => $q->where('studies.id', $studyId))
            ->with(['warehouse', 'pieces.material'])->orderBy('load_date')->get();
    }

    /**
     * Hoja con indicadores para comprobación de material estéril (formato de la clínica, p. 22).
     * Por paciente: bultos de ropa/campos, charolas, batas, material externo y otros, con el
     * espacio para pegar el testigo. Los bultos no se registran en el sistema: van como casillas
     * para marcar a mano; las cargas de CEYE ligadas al procedimiento salen como referencia.
     */
    public function sterileMaterialCheck(Request $r, int $id)
    {
        $study = $this->study($id, 'PROC_STERILE_CHECK_PDF');
        $study->loadMissing('surgery.surgeon');
        $loads = $this->sterilizationLoads($id);

        return $this->render('print.procedure.sterile-material-check', compact('study', 'loads'),
            "material-esteril-{$id}.pdf");
    }

    /**
     * Formato de registro de indicadores de esterilización (formato de la clínica, p. 23).
     * Por cirugía: una tarjeta por carga ligada (descripción, No. de ciclo, No. de esterilizador
     * y espacio para el testigo), completando con tarjetas en blanco hasta seis.
     */
    public function sterilizationIndicators(Request $r, int $id)
    {
        $study = $this->study($id, 'PROC_STERILIZATION_INDICATORS_PDF');
        $study->loadMissing('surgery.surgeon');
        $loads = $this->sterilizationLoads($id);

        return $this->render('print.procedure.sterilization-indicators', compact('study', 'loads'),
            "indicadores-esterilizacion-{$id}.pdf");
    }

    /**
     * Valoración de enfermería por necesidades humanas, por turnos (formato del
     * establecimiento, p. 8). Hoja de marcar: se imprime pautada y se llena en piso.
     */
    public function nursingAssessment(Request $r, int $id)
    {
        $study = $this->study($id, 'PROC_NURSING_ASSESSMENT_PDF');
        $records = NursingRecord::where('study_id', $id)->orderBy('created_at')->get();
        $isBlank = $records->isEmpty();

        return $this->render('print.procedure.nursing-assessment', compact('study', 'records', 'isBlank'),
            "valoracion-enfermeria-{$id}.pdf");
    }

    /**
     * Atención de enfermería en el proceso quirúrgico: preoperatoria, transoperatoria y
     * cuenta de material e instrumental (formato del establecimiento, p. 13).
     */
    public function perioperativeNursing(Request $r, int $id)
    {
        $study = $this->study($id, 'PROC_PERIOP_NURSING_PDF');
        $study->loadMissing(['surgery.surgeon', 'surgery.anesthesiologist', 'surgery.operatingRoom',
            'patient.allergies', 'patient.antecedents', 'studyTypes']);
        $records = NursingRecord::where('study_id', $id)->orderBy('created_at')->get();
        $isBlank = $records->isEmpty();
        $labItems = \App\Models\LabOrderItem::whereHas('order', fn ($q) => $q->where('study_id', $id))
            ->whereNotNull('resulted_at')->orderBy('resulted_at')->get();

        return $this->render('print.procedure.perioperative-nursing',
            compact('study', 'records', 'labItems', 'isBlank'), "enfermeria-quirurgica-{$id}.pdf");
    }

    /**
     * Atención en la Unidad de Cuidados Posanestésicos (recuperación): signos vitales por
     * tiempo y escala de Aldrete por minuto (formato del establecimiento, p. 14).
     */
    public function pacu(Request $r, int $id)
    {
        $study = $this->study($id, 'PROC_PACU_PDF');
        $study->loadMissing(['surgery.anesthesiologist', 'surgery.surgeon', 'diagnoses', 'patient.allergies',
            'currentBedAssignment.bed']);
        $record = AnesthesiaRecord::where('study_id', $id)->first() ?: $this->blankRecord(AnesthesiaRecord::class);
        $recovery = \App\Models\RecoveryRecord::with(['nursingSigner', 'anesthesiaSigner', 'dischargeAuthorizer'])
            ->where('study_id', $id)->first() ?: $this->blankRecord(\App\Models\RecoveryRecord::class);
        // Sin hoja de recuperación, el registro viejo de anestesia (Aldrete único) todavía se
        // imprime en la columna de entrada: los expedientes anteriores salen como salían.
        $isBlank = ! $record->exists && ! $recovery->exists;
        // Firmas autógrafas solo de la nota YA firmada.
        $nursingSignature = $recovery->nursing_signed_at ? $this->signatureDataUri($recovery->nursingSigner?->signature_path) : null;
        $anesthesiaSignature = $recovery->anesthesia_signed_at ? $this->signatureDataUri($recovery->anesthesiaSigner?->signature_path) : null;
        $minScore = $recovery->discharge_min_score ?? \App\Models\RecoveryRecord::minScore();

        return $this->render('print.procedure.pacu',
            compact('study', 'record', 'recovery', 'nursingSignature', 'anesthesiaSignature', 'minScore', 'isBlank'),
            "ucpa-{$id}.pdf");
    }

    /**
     * Documento legal (Aviso de Privacidad, Carta de Derechos, etc.) impreso sobre membrete
     * y personalizado con los datos del paciente, con acuse de recibo al pie.
     *
     * La Hoja de Ingreso ya registra si el Aviso de Privacidad (LFPDPPP) y la Carta de Derechos
     * Generales de los Pacientes se entregaron, pero no existía forma de IMPRIMIRLOS: el texto
     * vivía solo en la pantalla Doc. Legales. El establecimiento los tiene como formato firmado
     * en papel, así que aquí salen en hoja membretada con la firma de acuse del paciente.
     */
    public function legalDocument(Request $r, int $id, string $code)
    {
        $study = $this->study($id, 'PROC_LEGAL_DOC_PDF');
        $document = \App\Models\LegalDocument::where('code', $code)->where('active', true)->first();
        abort_if(! $document, 404, 'El documento legal solicitado no está configurado en Doc. Legales.');

        // si la Hoja de Ingreso ya registró la entrega, se reimprime la versión ENTREGADA
        // (no la vigente, que pudo cambiar después); si no, la vigente. Al pie va versión + huella.
        $admission = \App\Models\AdmissionRecord::where('study_id', $id)->first();
        $versionId = match ($code) {
            'privacy_notice' => $admission?->privacy_notice_version_id,
            'patient_rights' => $admission?->rights_card_version_id,
            default => null,
        };
        $version = ($versionId ? \App\Models\LegalDocumentVersion::find($versionId) : null)
            ?? $document->currentVersion();

        return $this->render('print.procedure.legal-document', compact('study', 'document', 'version'),
            "{$code}-{$id}.pdf");
    }

    /** Solicitud / orden del procedimiento (datos de la pestaña Datos de Solicitud). */
    public function requestForm(Request $r, int $id)
    {
        $study = $this->study($id, 'PROC_REQUEST_PDF');
        $study->loadMissing(['studyTypes', 'payer', 'branch']);

        return $this->render('print.procedure.request-form', compact('study'), "solicitud-{$id}.pdf");
    }

    /**
     * Hoja de fotografías clínicas (contact sheet). Imágenes embebidas como data URI.
     *
     * 🔴 SOLO las documentales del expediente (`purpose = expediente`). El set
     * protocolizado de «Antes / Después» NO se imprime — regla portada del sistema
     * origen, donde el PDF traía las fotos sin filtro y el set preoperatorio de mama
     * y abdomen acababa saliendo impreso y en el correo del paciente. El filtro va
     * aquí, en la consulta, no en la plantilla: una vista puede olvidarse de filtrar.
     */
    public function photos(Request $r, int $id)
    {
        $study = $this->study($id, 'PROC_PHOTOS_PDF');
        $photos = \App\Models\ClinicalPhoto::where('study_id', $id)
            ->imprimibles()
            ->orderBy('category')->orderBy('captured_at')->get();
        $isBlank = $photos->isEmpty();

        $disk = Storage::disk(config('filesystems.uploads_disk'));
        $photos->each(function ($ph) use ($disk) {
            $ph->data_uri = $disk->exists($ph->path)
                ? 'data:' . ($ph->mime ?? 'image/jpeg') . ';base64,' . base64_encode($disk->get($ph->path))
                : null;
        });
        $categories = \App\Models\ClinicalPhoto::CATEGORIES;

        return $this->render('print.procedure.photos', compact('study', 'photos', 'categories', 'isBlank'), "fotografias-{$id}.pdf");
    }

    public function pathology(Request $r, int $id, \App\Models\PathologyStudy $pathologyStudy)
    {
        $study = $this->study($id, 'PROC_PATHOLOGY_PDF');
        abort_unless($pathologyStudy->study_id === $study->id, 404);
        $record = $pathologyStudy->load('requestedBy');
        // Fotos de patología (macro/micro) del estudio → sección de imágenes del informe.
        $pathologyPhotos = \App\Models\ClinicalPhoto::where('study_id', $study->id)
            ->whereIn('category', ['patologia_macro', 'patologia_micro'])
            ->orderBy('captured_at')->get();
        return $this->render('print.procedure.pathology', compact('study', 'record', 'pathologyPhotos'), "histopatologia-{$pathologyStudy->id}.pdf");
    }

    public function pathologyLabel(Request $r, int $id, \App\Models\PathologyStudy $pathologyStudy)
    {
        $study = $this->study($id, 'PROC_PATHOLOGY_LABEL_PDF');
        abort_unless($pathologyStudy->study_id === $study->id, 404);
        $record = $pathologyStudy;
        return $this->render('print.procedure.pathology-label', compact('study', 'record'), "etiqueta-muestra-{$pathologyStudy->id}.pdf");
    }
}
