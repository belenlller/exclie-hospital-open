<?php

namespace App\Http\Controllers;

use App\Models\Study;
use App\Models\StudyType;
use App\Models\Interpretation;
use App\Models\Material;
use App\Models\MaterialStock;
use App\Models\AuditLog;
use App\Models\ResultToken;
use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Mail\InterpretationResultMail;
use App\Services\InterpretationPdfService;
use App\Domain\Ai\Exceptions\AiProviderException;
use App\Domain\Ai\Services\DictationService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Inertia\Inertia;
use Inertia\Response;

class InterpretationController extends Controller
{
    /**
     * Estados de "trabajo" previos a la aprobación: desde cualquiera de ellos se puede avanzar al
     * guardar/aprobar una interpretación. (EN_ESPERA se conserva por datos heredados aún sin migrar.)
     */
    private const PRE_APPROVAL_STATES = [
        StudyStatus::AGENDADO, StudyStatus::EN_PROCESO, StudyStatus::EN_ESPERA,
        StudyStatus::REVISADO, StudyStatus::EN_REVISION,
    ];

    /**
     * Display a list of studies for interpretations.
     */
    public function index(Request $request): Response
    {
        $user = Auth::user();

        // Filters
        $startDate = $request->input('start_date', Carbon::today()->toDateString());
        $endDate = $request->input('end_date', Carbon::today()->toDateString());
        $search = $request->input('search');
        $medicoId = $request->input('medico_id');
        $status = $request->input('status');
        $patientId = $request->input('patient_id'); // paciente seleccionado del autocomplete

        // Búsqueda desacoplada de la fecha (igual que Worklist): con búsqueda y sin
        // fechas explícitas, se busca en todo el histórico. "Limpiar fechas" manda
        // start_date/end_date vacíos explícitos → histórico completo.
        // Si se eligió un PACIENTE, se muestran TODOS sus estudios sin filtro de fecha
        // (tiene estudios de múltiples fechas).
        $hasExplicitDates = $request->filled('start_date') || $request->filled('end_date');
        $clearedDates = $request->has('start_date') && ! $request->filled('start_date');
        $applyDateFilter = ! $patientId && ! $clearedDates && (! $search || $hasExplicitDates);

        // Bandeja del RIS: estudios interpretables. NUNCA agendados (el paciente aún
        // no está en el edificio — requisito PDF punto 7) ni cancelados.
        $query = Study::with(['patient', 'patient.allergies', 'studyTypes.materials:id,name', 'branch', 'interpretations.studyType',
            'payer:id,name,category',
            // «Envía:» de la cabecera del expediente. Sin cargarlo la cabecera decía siempre
            // «A QUIEN CORRESPONDA» aunque el procedimiento tuviera médico (BT-027 lo llena
            // con el del cirujano cuando nadie refiere).
            'doctor:id,name',
            'recoveryRecord.nursingSigner:id,name', 'recoveryRecord.anesthesiaSigner:id,name',
            'anesthesiaRecord', 'admissionRecord', 'surgicalChecklist', 'consentForms', 'nursingRecords.nurse:id,name',
            'labOrders.items', 'labOrders.orderer:id,name',
            'clinicalFiles.uploader:id,name',
            'surgicalNote.author:id,name', 'surgicalNote.secondAssistantSurgeon:id,name',
            'materialConsumptions.material:id,name', 'trays.items.material:id,name', 'diagnoses', 'currentBedAssignment.bed:id,name,area',
            'pathologyStudies.requestedBy:id,name',
            'kardex.meds', 'surgery',
            'interpretations.user:id,name', 'interpretations.reviewer:id,name',
            'clinicalNotes' => fn ($q) => $q->where('is_current', true)
                ->whereIn('type', \App\Http\Controllers\ProcedureClinicalController::EXPEDIENTE_QX_NOTE_TYPES)
                ->with('author:id,name')->orderByDesc('created_at'),
            'prescriptions' => fn ($q) => $q->where('is_current', true)
                ->with('prescriber:id,name')->orderByDesc('created_at')])
            // Bandeja médica: solo estudios que PASARON el registro de recepción (no Agendados) y no
            // cancelados. Los AGENDADO son citas/registros que recepción aún no procesa → fuera de la
            // Bandeja de Procedimientos; al registrarlos recepción pasan a EN_PROCESO y aparecen aquí.
            ->whereNotIn('status', [StudyStatus::CANCELADO->value, StudyStatus::AGENDADO->value]);

        // Scoping por unidad (fuente única): casado a su unidad si no ve todas.
        $branchId = $user->scopedBranch($request->input('branch_id'));
        if ($branchId) {
            $query->where('branch_id', $branchId);
        }

        if ($applyDateFilter && $startDate) {
            $query->whereDate('study_date', '>=', $startDate);
        }
        if ($applyDateFilter && $endDate) {
            $query->whereDate('study_date', '<=', $endDate);
        }

        // Paciente seleccionado del autocomplete → todos sus estudios.
        if ($patientId) {
            $query->where('patient_id', $patientId);
        } elseif ($search) {
            $query->whereHas('patient', function ($q) use ($search) {
                $q->where('first_name', 'like', "%{$search}%")
                    ->orWhere('paternal_last_name', 'like', "%{$search}%")
                    ->orWhere('maternal_last_name', 'like', "%{$search}%");
            });
        }

        // Filtro por médico que interpreta (paridad v1: columna "Médico Asig").
        if ($medicoId) {
            $query->where('radiologist_id', $medicoId);
        }

        // Hospital Escuela — filtro "solo mis asignados": el médico de planta (radiólogo/externo)
        // sin permiso "ver-todos-estudios" solo ve los procedimientos donde es el radiólogo asignado.
        // Maestro y residente SÍ tienen ese permiso (practican sobre todos). Técnico/recepción/admin
        // no son radiólogos y quedan fuera de este candado.
        $radiologistRoles = [UserRole::MEDICO, UserRole::DOCTOR_EXTERNO,
            UserRole::RADIOLOGO_MAESTRO, UserRole::RADIOLOGO_RESIDENTE];
        if (in_array($user->role, $radiologistRoles, true) && ! $user->seesAllStudies()) {
            $query->where('radiologist_id', $user->id);
        }

        // A2 (revisión 2026-11-23): el rol que `StudyPolicy` deja fuera tampoco recibe la
        // bandeja. Esta carga útil lleva notas, consentimientos, enfermería y archivos de cada
        // procedimiento: si la lista los trajera, el candado por objeto no serviría de nada.
        if (\App\Policies\StudyPolicy::excluded($user)) {
            $query->whereRaw('1 = 0');
        }

        if ($status) {
            $query->where('status', $status);
        }

        $studies = $query->orderBy('study_date', 'desc')->get();
        $materials = Material::where('active', true)->get();

        // Catálogos de filtro: médicos que interpretan + estados visibles en la bandeja
        // (todos menos Cancelado, que está excluido). Incluye Agendado (estado de entrada).
        $radiologists = \App\Models\User::where('role', UserRole::MEDICO)
            ->where('active', true)->get(['id', 'name']);
        $statuses = collect(StudyStatus::cases())
            ->reject(fn ($s) => $s === StudyStatus::CANCELADO)
            ->map(fn ($s) => ['value' => $s->value, 'label' => $s->label()])
            ->values();

        return Inertia::render('Interpretations', [
            'studies' => $studies,
            'materials' => $materials,
            'radiologists' => $radiologists,
            'statuses' => $statuses,
            'checklistItems' => \App\Models\SurgicalChecklist::ITEMS,
            'consentTypes' => \App\Models\ConsentForm::TYPES,
            // Plantilla del checklist de decisión de implantes (FDA-style) para prellenar.
            'decisionImplantesTemplate' => \App\Models\ConsentForm::DECISION_IMPLANTES_TEMPLATE,
            // Texto de la clínica por tipo de consentimiento (editable en Doc. Legales).
            'consentTemplates' => \App\Support\ConsentTemplates::all(),
            'admissionTypes' => \App\Models\AdmissionRecord::ADMISSION_TYPES,
            // Laboratorios/preoperatorios: catálogo de estudios y mínimos del semáforo preop.
            'labTests' => \App\Models\LabOrder::TESTS,
            'requiredPreop' => \App\Models\LabOrder::REQUIRED_PREOP,
            'anesthesiaTechniques' => \App\Models\AnesthesiaRecord::TECHNIQUES,
            // Charolas estériles listas para ligarse a una cirugía (19-oct), con su contenido.
            'availableTrays' => \App\Models\SurgicalTray::with('items.material:id,name')
                ->where('active', true)->where('status', 'disponible')->orderBy('code')->get()
                ->map(fn ($t) => [
                    'id' => $t->id, 'code' => $t->code, 'name' => $t->name,
                    'consumibles' => $t->items->where('kind', 'consumible')->map(fn ($i) => ['material_id' => $i->material_id, 'name' => $i->material?->name, 'quantity' => (float) $i->quantity])->values(),
                    'instrumental' => $t->items->where('kind', 'instrumental')->count(),
                ])->values(),
            // Rubros de la captura estructurada de anestesia y recuperación (F3b, NOM-006).
            'anesthesiaCatalog' => \App\Models\AnesthesiaRecord::CATALOG,
            'recoveryCatalog' => [
                'moments' => \App\Models\RecoveryRecord::MOMENTS,
                'aldrete' => \App\Models\RecoveryRecord::ALDRETE,
                'versions' => \App\Models\RecoveryRecord::VERSIONS,
                'vitals' => \App\Models\RecoveryRecord::VITALS,
                'min_score' => \App\Models\RecoveryRecord::minScore(),
            ],
            'surgicalNoteTypes' => collect(\App\Models\ClinicalNote::TYPES)
                ->only(\App\Models\ClinicalNote::SURGICAL_TYPES),
            // Etiquetas de las notas del Expediente Quirúrgico (ingreso/preop/postop/evolución).
            'expedienteNoteTypes' => collect(\App\Models\ClinicalNote::TYPES)
                ->only(\App\Http\Controllers\ProcedureClinicalController::EXPEDIENTE_QX_NOTE_TYPES),
            // Esquemas NOM-004 de campos por tipo de nota + campos de signos vitales.
            'expedienteNoteSchemas' => \App\Http\Controllers\ProcedureClinicalController::NOTE_SCHEMAS,
            'vitalsFields' => \App\Http\Controllers\ProcedureClinicalController::VITALS_FIELDS,
            'kardexRoutes' => \App\Http\Controllers\ProcedureClinicalController::KARDEX_ROUTES,
            // Catálogos de personal quirúrgico para los selects de equipo en Notas Qx.
            'surgeonsCat' => \App\Models\Surgeon::active()->orderBy('name')->get(['id', 'name']),
            'anesthesiologistsCat' => \App\Models\Anesthesiologist::active()->orderBy('name')->get(['id', 'name']),
            'nursesCat' => \App\Models\Nurse::active()->orderBy('name')->get(['id', 'name']),
            // Patólogos del directorio: se SUGIEREN en Histopatología (el estudio guarda el nombre).
            'pathologistsCat' => \App\Models\Pathologist::active()->orderBy('name')->pluck('name'),
            // Médicos credencializados CON SU CÉDULA: la receta de medicamento controlado
            // (fracción I–III del art. 226 LGS) tiene que identificar al médico y su cédula
            // profesional, y esa cédula vive AQUÍ — no se captura otra vez en la receta.
            // Solo id/nombre/cédula: `Doctor` esconde por default lo bancario y fiscal, y
            // esta pantalla la abre media clínica.
            'doctorsCat' => \App\Models\Doctor::active()->orderBy('name')
                ->get(['id', 'name', 'professional_id']),
            'diagnosisKinds' => \App\Models\StudyDiagnosis::KINDS,
            // Vocabulario del set fotográfico protocolizado («Antes / Después»). Vive en el
            // modelo, en un solo sitio: la pantalla no reinventa el catálogo de vistas.
            'photoViews' => \App\Models\ClinicalPhoto::VIEWS,
            'photoBodyAreas' => \App\Models\ClinicalPhoto::BODY_AREAS,
            'woundClassifications' => \App\Models\SurgicalNote::WOUND_CLASSIFICATIONS,
            'availableBeds' => \App\Models\Bed::active()->where('status', 'disponible')
                ->with('branch:id,name')->orderBy('branch_id')->orderBy('name')->get(['id', 'branch_id', 'name', 'area']),
            'canWriteNotes' => \Illuminate\Support\Facades\Gate::allows('escribir-nota-clinica'),
            'canCancel' => \Illuminate\Support\Facades\Gate::allows('cancelar-estudio'),
            'filters' => [
                'start_date' => $applyDateFilter ? $startDate : '',
                'end_date' => $applyDateFilter ? $endDate : '',
                'search' => $search,
                'medico_id' => $medicoId,
                'status' => $status,
                'patient_id' => $patientId ? (int) $patientId : null,
                // Nombre del paciente seleccionado (para mostrar el chip al recargar).
                'patient_label' => $patientId ? optional(\App\Models\Patient::find($patientId))->full_name : null,
            ],
            // Flash de sesión (mismo patrón que Inventory/Agenda) para confirmar el envío de resultados.
            'successMessage' => session('success'),
            'errorMessage' => session('error'),
            // Hospital Escuela: logros recién desbloqueados → la UI dispara confeti + aviso.
            'unlockedAchievements' => session('unlocked', []),
        ]);
    }

    /**
     * Save/update the interpretation report text.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'study_id' => 'required|exists:studies,id',
            'study_type_id' => 'required|exists:study_types,id',
            'text' => 'required|string',
            'tecnica' => 'nullable|string',
            'impresion' => 'nullable|string',
            'diagnoses' => 'nullable|array', // [{code_system, code, description, is_primary, medical_catalog_id}]
            'draft_seconds' => 'nullable|integer|min:0', // cronómetro no invasivo
            'used_template' => 'nullable|boolean',       // si partió de una plantilla (logros)
            'practice_source_id' => 'nullable|exists:interpretations,id', // práctica adoptada por el maestro
        ]);

        $studyId = $validated['study_id'];
        $studyTypeId = $validated['study_type_id'];
        // Candado de objeto (revisión 2026-11-23): el reporte se escribe solo en el procedimiento
        // que el médico alcanza a ver (su bandeja ya filtra igual).
        Gate::authorize('view', Study::findOrFail($studyId));
        $user = Auth::user();
        // Hospital Escuela: el residente genera interpretaciones de PRÁCTICA (no firma, no oficial).
        $isPractice = $user->role === UserRole::RADIOLOGO_RESIDENTE;

        $payload = [
            'text' => $validated['text'],
            'tecnica' => $validated['tecnica'] ?? null,
            'impresion' => $validated['impresion'] ?? null,
            'diagnoses' => $validated['diagnoses'] ?? null,
            'draft_seconds' => $validated['draft_seconds'] ?? null,
            'used_template' => $validated['used_template'] ?? false,
        ];
        // El maestro puede ADOPTAR la práctica de un residente como base de la oficial (sin reescribir).
        if (! $isPractice && ! empty($validated['practice_source_id'])) {
            $payload['practice_source_id'] = $validated['practice_source_id'];
        }

        DB::transaction(function () use ($studyId, $studyTypeId, $user, $payload, $isPractice) {
            if ($isPractice) {
                // Práctica: NO participa en la unicidad is_current (queda en NULL). Se edita en sitio
                // mientras NO esté calificada; una vez calificada se bloquea → la siguiente es nueva versión.
                $draft = Interpretation::where('study_id', $studyId)
                    ->where('study_type_id', $studyTypeId)
                    ->where('user_id', $user->id)
                    ->where('kind', 'practica')
                    ->whereNull('reviewed_at')
                    ->orderByDesc('version')->first();

                if ($draft) {
                    $draft->update($payload);
                } else {
                    $maxVer = Interpretation::where('study_id', $studyId)
                        ->where('study_type_id', $studyTypeId)
                        ->where('user_id', $user->id)
                        ->where('kind', 'practica')->max('version') ?? 0;
                    Interpretation::create($payload + [
                        'study_id' => $studyId, 'study_type_id' => $studyTypeId,
                        'user_id' => $user->id, 'kind' => 'practica',
                        'is_current' => null, 'version' => $maxVer + 1, 'status' => 9,
                    ]);
                }
                // Máquina acordada: el residente guarda su práctica → estudio a REVISADO (revisado,
                // pendiente de un superior). Solo avanza desde los estados de trabajo previos a aprobar.
                $study = Study::find($studyId);
                if (in_array($study->status, self::PRE_APPROVAL_STATES, true)) {
                    $study->update(['status' => StudyStatus::REVISADO]);
                }
                return;
            }

            // Oficial: una sola vigente por (study, study_type), versionada (verdad del dominio §3).
            $existing = Interpretation::where('study_id', $studyId)
                ->where('study_type_id', $studyTypeId)
                ->where('kind', 'oficial')
                ->where('is_current', true)
                ->first();

            if ($existing) {
                $existing->update(['is_current' => null]);
                $version = $existing->version + 1;
            } else {
                $version = 1;
            }

            Interpretation::create($payload + [
                'study_id' => $studyId, 'study_type_id' => $studyTypeId,
                'user_id' => $user->id, 'kind' => 'oficial',
                'is_current' => true, 'version' => $version, 'status' => 9,
            ]);

            // Médico de planta / maestro guarda borrador → estudio a EN_REVISION (datos sin aprobar).
            $study = Study::find($studyId);
            if (in_array($study->status, self::PRE_APPROVAL_STATES, true)) {
                $study->update(['status' => StudyStatus::EN_REVISION]);
            }
        });

        // Gamificación: recalcular en CADA guardado del residente (no solo al crear) para que los
        // logros se disparen cuando ya cumple los mínimos de calidad. Devuelve logros nuevos → confeti.
        $unlocked = [];
        if ($isPractice) {
            $svc = app(\App\Services\ResidentStatsService::class);
            $svc->refresh($user->id);
            $unlocked = collect($svc->newlyUnlocked)
                ->map(fn ($a) => ['name' => $a->name, 'icon' => $a->icon, 'tier' => $a->tier, 'points' => $a->points])
                ->values()->all();
        }

        return redirect()->back()
            ->with('success', $isPractice ? 'Diagnóstico de práctica guardado.' : 'Diagnóstico guardado como borrador.')
            ->with('unlocked', $unlocked);
    }

    /**
     * Dictado inteligente: el médico graba audio desde el navegador, Gemini lo transcribe y
     * estructura en una sola llamada (Técnica/Hallazgos/Impresión/Diagnósticos CIE). El frontend
     * muestra un preview ("sugerido por IA") para que el médico aplique o descarte — nunca se
     * guarda nada en BD desde aquí, solo se devuelve el JSON para revisión.
     */
    public function dictate(Request $request, DictationService $dictation)
    {
        $request->validate([
            'audio' => 'required|file|max:25600', // 25MB ~ 10 min de audio webm/opus
        ]);

        $audio = $request->file('audio');
        $user = Auth::user();

        try {
            $result = $dictation->transcribeAndStructure(
                audioBinary: file_get_contents($audio->getRealPath()),
                mime: $audio->getMimeType() ?: 'audio/webm',
                userId: $user->id,
                branchId: $user->branch_id ?? null,
            );
        } catch (AiProviderException $e) {
            return response()->json(['error' => $e->getMessage()], $e->getCode() ?: 502);
        }

        return response()->json($result);
    }

    /**
     * "El Residente": chat que responde con base en TODO el histórico del paciente (no solo el
     * estudio abierto) — antecedentes, alergias, diagnósticos y notas de sus demás procedimientos.
     */
    public function residentChat(Request $request, \App\Domain\Ai\Services\ResidentChatService $resident)
    {
        $data = $request->validate([
            'study_id' => 'required|exists:studies,id',
            'message' => 'required|string|max:2000',
            'history' => 'nullable|array',
            'history.*.role' => 'required_with:history|string|in:user,assistant',
            'history.*.text' => 'required_with:history|string',
        ]);

        $study = Study::with('patient')->findOrFail($data['study_id']);
        // Candado de objeto (revisión 2026-11-23): el Residente le manda a la IA el histórico
        // del paciente y devuelve su resumen; sin esto, cualquier número de procedimiento servía.
        Gate::authorize('view', $study);
        $user = Auth::user();

        try {
            $result = $resident->reply(
                currentStudy: $study,
                message: $data['message'],
                history: $data['history'] ?? [],
                userId: $user->id,
                branchId: $user->branch_id ?? null,
            );
        } catch (AiProviderException $e) {
            return response()->json(['error' => $e->getMessage()], $e->getCode() ?: 502);
        }

        return response()->json($result);
    }

    /**
     * Califica (0-100) la interpretación de PRÁCTICA de un residente — doble interpretación.
     * Solo el maestro (gestionar-docencia). Si el maestro entrega texto corregido, este se
     * registra como la interpretación OFICIAL v2, preservando ambas (NOM-004: nada se sobrescribe).
     */
    public function grade(Request $request, $id)
    {
        if (! \Illuminate\Support\Facades\Gate::allows('gestionar-docencia')) {
            abort(403);
        }

        $validated = $request->validate([
            'grade' => 'required|integer|min:0|max:100',
            'corrective_note' => 'nullable|string',
            'corrected_text' => 'nullable|string',
            'corrected_tecnica' => 'nullable|string',
            'corrected_impresion' => 'nullable|string',
            'corrected_diagnoses' => 'nullable|array',
        ]);

        $practice = Interpretation::where('kind', 'practica')->findOrFail($id);
        Gate::authorize('view', $practice->study);
        $maestro = Auth::user();

        DB::transaction(function () use ($practice, $maestro, $validated) {
            $practice->update([
                'grade' => $validated['grade'],
                'corrective_note' => $validated['corrective_note'] ?? null,
                'reviewed_by' => $maestro->id,
                'reviewed_at' => Carbon::now(),
            ]);

            // Doble interpretación: el texto corregido del maestro se vuelve la OFICIAL v2.
            if (! empty($validated['corrected_text'])) {
                $existing = Interpretation::where('study_id', $practice->study_id)
                    ->where('study_type_id', $practice->study_type_id)
                    ->where('kind', 'oficial')->where('is_current', true)->first();
                $version = $existing ? $existing->version + 1 : 1;
                if ($existing) {
                    $existing->update(['is_current' => null]);
                }

                Interpretation::create([
                    'study_id' => $practice->study_id,
                    'study_type_id' => $practice->study_type_id,
                    'user_id' => $maestro->id,
                    'text' => $validated['corrected_text'],
                    'tecnica' => $validated['corrected_tecnica'] ?? $practice->tecnica,
                    'impresion' => $validated['corrected_impresion'] ?? $practice->impresion,
                    'diagnoses' => $validated['corrected_diagnoses'] ?? $practice->diagnoses,
                    'kind' => 'oficial', 'is_current' => true, 'version' => $version,
                    'status' => 9, 'practice_source_id' => $practice->id,
                ]);

                $study = Study::find($practice->study_id);
                if ($study->status == StudyStatus::EN_PROCESO) {
                    $study->update(['status' => StudyStatus::EN_REVISION]);
                }
            }

            // Gamificación (Fase 3): la calificación recalcula stats y dispara logros/anti-logros.
            app(\App\Services\ResidentStatsService::class)->recordGrade($practice->fresh());
        });

        return redirect()->back()->with('success', "Práctica calificada: {$validated['grade']}/100.");
    }

    /**
     * Approve the interpretation.
     */
    public function approve(Request $request, $id)
    {
        $interpretation = Interpretation::findOrFail($id);
        // Candado de objeto (revisión 2026-11-23): aprobar es firmar el reporte; solo en el
        // procedimiento que el usuario alcanza a ver.
        Gate::authorize('view', $interpretation->study);

        DB::transaction(function () use ($interpretation) {
            $interpretation->update([
                'status' => 11, // Aprobado
                'approved_at' => Carbon::now(),
                'approved_by' => Auth::id(), // quien APRUEBA (puede no ser el autor)
            ]);

            // Sello criptográfico del contenido aprobado (cadena tamper-evident).
            app(\App\Services\DocumentSealService::class)->sealDocument($interpretation);

            // El estudio pasa a APROBADO (firmado) cuando TODAS las interpretaciones oficiales vigentes
            // que existen están aprobadas (por study_type real, no por tipos teóricos del catálogo).
            // APROBADO es el mismo momento en que entra a la cola de entrega de recepción (pestaña
            // "Para entrega" en /main).
            $study = $interpretation->study;
            $typesWithInterp = Interpretation::where('study_id', $study->id)
                ->where('kind', 'oficial')->where('is_current', true)
                ->distinct()->count('study_type_id');
            $approvedTypes = Interpretation::where('study_id', $study->id)
                ->where('kind', 'oficial')->where('is_current', true)->where('status', 11)
                ->distinct()->count('study_type_id');

            if ($approvedTypes > 0 && $approvedTypes >= $typesWithInterp) {
                $study->update(['status' => StudyStatus::APROBADO]);
            }
        });

        return redirect()->back()->with('success', 'Diagnóstico aprobado de forma exitosa.');
    }

    /**
     * Marca que un MÉDICO (radiólogo / maestro / residente) ABRIÓ el estudio en /interpretations:
     * AGENDADO → EN_PROCESO (máquina acordada 2026-06-24). Idempotente y silencioso (devuelve 204);
     * no toca estudios que ya avanzaron ni a usuarios que no son médicos.
     */
    public function open(Request $request, Study $study)
    {
        Gate::authorize('view', $study);

        $doctorRoles = [UserRole::MEDICO, UserRole::DOCTOR_EXTERNO,
            UserRole::RADIOLOGO_MAESTRO, UserRole::RADIOLOGO_RESIDENTE];

        if (in_array(Auth::user()->role, $doctorRoles, true)
            && in_array($study->status, [StudyStatus::AGENDADO, StudyStatus::EN_ESPERA], true)) {
            $study->update(['status' => StudyStatus::EN_PROCESO]);
        }

        return response()->noContent();
    }

    /**
     * Cancela un estudio con motivo (p. ej. el paciente no toleró el estudio). Lo hace el personal
     * administrativo/operativo (gate cancelar-estudio: admin/administrativo/recepción/técnico), NO los
     * médicos. El cobro se CONSERVA (el reembolso, si aplica, lo gestiona admin aparte).
     */
    public function cancel(Request $request, Study $study)
    {
        // Candado de objeto (revisión 2026-11-23): solo procedimientos de su unidad.
        Gate::authorize('view', $study);

        $validated = $request->validate([
            'cancel_reason' => 'required|string|max:1000',
        ]);

        if (in_array($study->status, [StudyStatus::ENTREGADO, StudyStatus::CANCELADO], true)) {
            return redirect()->back()->withErrors(['error' => 'No se puede cancelar un estudio ya entregado o cancelado.']);
        }

        $study->update([
            'status' => StudyStatus::CANCELADO,
            'cancel_reason' => $validated['cancel_reason'],
            'cancelled_at' => Carbon::now(),
            'cancelled_by' => Auth::id(),
        ]);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'STUDY_CANCELLED',
            'patient_id' => $study->patient_id,
            'study_id' => $study->id,
            'new_values' => ['cancel_reason' => $validated['cancel_reason']],
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', 'Estudio cancelado.');
    }

    /**
     * Genera y transmite el PDF de resultados (dompdf) de la versión vigente
     * de la interpretación. Incluye firma + cédula del médico y QR tokenizado.
     */
    public function showPdf(Request $request, $id, InterpretationPdfService $pdfService)
    {
        $interpretation = Interpretation::with(['study.patient', 'studyType'])->findOrFail($id);
        // IDOR: el PDF de resultados solo para quien alcanza el procedimiento.
        \Illuminate\Support\Facades\Gate::authorize('view', $interpretation->study);

        $pdf = $pdfService->build($interpretation);

        // Bitácora de acceso a PHI (append-only).
        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'INTERPRETATION_PDF_VIEW',
            'patient_id' => $interpretation->study->patient_id,
            'study_id' => $interpretation->study_id,
            'model_type' => Interpretation::class,
            'model_id' => $interpretation->id,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return $pdf->stream($pdfService->filename($interpretation));
    }

    /**
     * Envía por correo al paciente el PDF de resultados (paridad con el
     * enviarinterpretacion del legacy: PDF adjunto + enlace tokenizado).
     */
    public function sendEmail(Request $request, $id, InterpretationPdfService $pdfService)
    {
        $interpretation = Interpretation::with(['study.patient', 'studyType'])->findOrFail($id);
        // IDOR: el PDF de resultados solo para quien alcanza el procedimiento, y mandarlo al
        // paciente es ENTREGAR (revisión 2026-11-25): `StudyPolicy::shareResults`.
        \Illuminate\Support\Facades\Gate::authorize('shareResults', $interpretation->study);
        $study = $interpretation->study;
        $patient = $study->patient;

        // Solo se entregan reportes aprobados (el borrador no es un resultado oficial).
        if ((int) $interpretation->status !== StudyStatus::APROBADO->value) {
            return redirect()->back()->with('error', 'Solo se pueden enviar reportes aprobados.');
        }

        if (! $patient->email) {
            return redirect()->back()->with('error', 'El paciente no tiene correo electrónico registrado.');
        }

        // El correo lleva el mismo enlace tokenizado (result_tokens, 72 h) que codifica el QR del PDF.
        if (! \Illuminate\Support\Facades\Route::has('results.token')) {
            return redirect()->back()->withErrors(['error' => 'El portal de resultados no está disponible en este sistema.']);
        }
        $token = ResultToken::issueFor($study);
        $portalUrl = \App\Support\PublicUrl::route('results.token', ['token' => $token->token]);

        Mail::to($patient->email)->send(new InterpretationResultMail($interpretation, $portalUrl));

        // Bitácora del envío de PHI (append-only). El detalle va en new_values
        // porque audit_log no tiene columna description (deuda conocida).
        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'RESULT_EMAIL_SENT',
            'patient_id' => $patient->id,
            'study_id' => $study->id,
            'model_type' => Interpretation::class,
            'model_id' => $interpretation->id,
            'new_values' => [
                'email' => $patient->email,
                'interpretation_version' => $interpretation->version,
            ],
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', "Resultados enviados a {$patient->email}.");
    }
}
