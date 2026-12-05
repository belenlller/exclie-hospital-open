<?php

namespace App\Http\Controllers;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Doctor;
use App\Models\FeeRule;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\PriceList;
use App\Models\Study;
use App\Models\StudyCost;
use App\Models\StudyType;
use App\Models\User;
use App\Models\ResultToken;
use App\Mail\InterpretationResultMail;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class WorklistController extends Controller
{
    /**
     * Display the main worklist dashboard.
     */
    public function index(Request $request): Response
    {
        $user = Auth::user();

        // 1. Get Filters — scoping por unidad (fuente única): casado a su unidad si no ve todas.
        $branchId = $user->scopedBranch($request->input('branch_id'));

        $startDate = $request->input('start_date', Carbon::today()->toDateString());
        $endDate = $request->input('end_date', Carbon::today()->toDateString());
        $status = $request->input('status');
        $search = $request->input('search');
        // Origen del trabajo: null = ambas agendas · 'consultorio' = alta directa de la
        // Lista de Trabajo (la agenda estándar del HIS base: POST /studies) · 'qx' = AgendaQX.
        // La Lista de Trabajo es UNA sola; esto solo la rebana.
        $origin = in_array($request->input('origin'), ['consultorio', 'qx'], true)
            ? $request->input('origin')
            : null;

        // Búsqueda desacoplada de la fecha: si el usuario busca por nombre y NO fijó
        // fechas, se busca en todo el histórico (antes "Judy" devolvía vacío por el
        // default a hoy). Sin búsqueda, sí se aplica el rango (operación diaria).
        //
        // Misma razón para el filtro de QUIRÓFANO: la cirugía electiva se programa con
        // días o semanas de anticipación, así que una ventana de "hoy" la deja
        // sistemáticamente fuera. Al pedir explícitamente el origen `qx` sin fechas se
        // ABRE la ventana y se muestra toda la programación quirúrgica.
        $hasExplicitDates = $request->filled('start_date') || $request->filled('end_date');
        $applyDateFilter = (! $search && $origin !== 'qx') || $hasExplicitDates;

        // 2. Query Studies
        $studiesQuery = Study::with([
            'patient',
            'branch',
            'payer',
            'doctor',
            'technician:id,name',
            'radiologist:id,name',
            // Datos quirúrgicos (estudios creados por AgendaQX): equipo + detalle del procedimiento.
            // FUSIÓN DE AGENDAS: la cirugía ya nace como estudio (AgendaQxController::store),
            // pero sin sus datos de quirófano la fila no se distingue de un procedimiento de
            // consultorio. `surgery.*` carga la cirugía completa (quirófano, cirujano, estatus).
            'surgery.surgeon:id,name',
            'surgery.assistantSurgeon:id,name',
            'surgery.secondAssistantSurgeon:id,name',
            'surgery.anesthesiologist:id,name',
            'surgery.instrumentista:id,name',
            'surgery.circulante:id,name',
            'surgery.operatingRoom:id,name',
            'studyTypes',
            'costs.studyType',
            // F2 · cargos vigentes de la cuenta desglosada (para armarla sin una consulta por fila).
            'charges' => fn ($q) => $q->whereNull('voided_at'),
            'payments',
            'invoices:id,type,status,uuid,folio', // indicador facturado/no + tipo (CFDI)
            // Laboratorios y archivos: recepción los captura desde su propio panel (si espera
            // a Procedimientos, los estudios del paciente no entran al expediente a tiempo).
            'labOrders.items',
            'labOrders.orderer:id,name',
            'clinicalFiles.uploader:id,name',
            // Órdenes de solicitud adjuntas (tab Solicitud): la hoja con la que llega el paciente.
            'requestFiles.uploader:id,name',
            'consentForms:id,study_id,type,signed_at',
            'anesthesiaRecord:id,study_id,pre_assessment,pre_eval',
        ]);

        if ($branchId) {
            $studiesQuery->where('branch_id', $branchId);
        }

        if ($applyDateFilter && $startDate) {
            $studiesQuery->whereDate('study_date', '>=', $startDate);
        }
        if ($applyDateFilter && $endDate) {
            $studiesQuery->whereDate('study_date', '<=', $endDate);
        }

        // Rebanada por agenda de origen. Un estudio "es de quirófano" si tiene cirugía
        // ligada (AgendaQX la crea con el estudio en la misma transacción); si no, es de
        // consultorio. No hay bandera cacheada que se pueda desincronizar.
        if ($origin === 'qx') {
            $studiesQuery->whereHas('surgery');
        } elseif ($origin === 'consultorio') {
            $studiesQuery->whereDoesntHave('surgery');
        }

        if ($status) {
            $studiesQuery->where('status', $status);
        }

        if ($search) {
            $studiesQuery->where(function ($q) use ($search) {
                $q->whereHas('patient', function ($pq) use ($search) {
                    $pq->where('first_name', 'like', "%{$search}%")
                        ->orWhere('paternal_last_name', 'like', "%{$search}%")
                        ->orWhere('maternal_last_name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%");
                })->orWhere('notes', 'like', "%{$search}%")
                  ->orWhere('placeholder_reason', 'like', "%{$search}%");
            });
        }

        // Fetch paginated or complete results (let's get latest first)
        $studies = $studiesQuery->orderBy('study_date', 'desc')->get();

        // F2 · LA CUENTA de cada estudio, armada por el servidor (StudyAccountService): es lo que
        // pinta «Total s/IVA», el desglose y la vista previa del POS. En paquete son los
        // study_costs de siempre; en desglosada, los cargos vigentes + cafetería.
        $accountService = app(\App\Services\StudyAccountService::class);
        foreach ($studies as $std) {
            $std->setAttribute('cuenta', $accountService->preview($std));
        }
        // LIS (B2): marcar filas con analitos capturables — el botón "Capturar
        // resultados" solo aparece si algún tipo de estudio de la orden tiene
        // catálogo de analitos (una consulta, no N+1).
        $labTypeIds = \App\Models\Analyte::where('active', true)->distinct()->pluck('study_type_id');
        $studies->each(fn ($s) => $s->setAttribute(
            'has_lab',
            $s->studyTypes->pluck('id')->intersect($labTypeIds)->isNotEmpty(),
        ));

        // 3. Calculate Server-Side KPIs (Today's statistics)
        $todayStart = Carbon::today();
        $todayEnd = Carbon::today()->endOfDay();

        $todayQuery = Study::whereBetween('study_date', [$todayStart, $todayEnd]);
        if ($branchId) {
            $todayQuery->where('branch_id', $branchId);
        }

        $todayStudies = $todayQuery->get();
        $todayCount = $todayStudies->count();

        // Cash collection today (from payments registered today)
        $todayPaymentsQuery = \App\Models\Payment::whereBetween('created_at', [$todayStart, $todayEnd]);
        if ($branchId) {
            $todayPaymentsQuery->where('branch_id', $branchId);
        }
        $todayCollection = (float) $todayPaymentsQuery->sum('total');

        // Unpaid counts and totals
        $pendingPaymentsCount = 0;
        $pendingPaymentsTotal = 0.0;

        foreach ($studies as $std) {
            if (!$std->isPaid()) {
                $pendingPaymentsCount++;
                // s/IVA, como siempre; ahora de la cuenta (desglosada incluida).
                $pendingPaymentsTotal += (float) $std->cuenta['subtotal'];
            }
        }

        // Programación quirúrgica VIVA (de hoy en adelante), en el alcance del usuario: es
        // exactamente lo que la ventana diaria esconde. Cancelada y reprogramada no cuentan
        // (la reprogramada deja otra cirugía en su nueva fecha).
        $qxUpcoming = \App\Models\Surgery::whereNotNull('study_id')
            ->whereDate('scheduled_start', '>=', Carbon::today()->toDateString())
            ->whereNotIn('status', ['cancelada', 'reprogramada'])
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->count();

        // 4. Retrieve Catalog data for drawer and filters
        $branches = Branch::all();
        $payers = Payer::where('active', true)->get();
        $studyTypes = StudyType::where('active', true)->with('modality')->get();
        $doctors = Doctor::active()->get();

        // 5. Build StudyTypes with custom payer pricing mapped directly
        // This helps the frontend easily show the matching cost when changing payer and study type.
        $pricingMatrix = PriceList::all()->groupBy('study_type_id')->map(function ($group) {
            return $group->keyBy('payer_id')->map(fn ($item) => (float) $item->price);
        });

        // 6. TARJETA CLIENTE FRECUENTE (M6): el saldo de los pacientes de la lista, para
        // que la caja pueda ofrecer el canje sin una consulta por fila.
        $loyalty = app(\App\Domain\Loyalty\Services\LoyaltyService::class);

        // M1 · Pacientes RECIENTES: es el listado que PatientPicker muestra AL ABRIR el
        // drawer de registro, sin teclear nada. Antes el buscador arrancaba vacío con
        // «escriba al menos 2 caracteres» y quien no recordaba el nombre exacto se
        // quedaba mirando la nada (AgendaQX ya tenía el comportamiento bueno).
        // Desde el 2º carácter el componente consulta /patients/autocomplete, que sí ve
        // el padrón completo; esto son solo los últimos 50 registrados.
        $recentPatients = Patient::orderBy('created_at', 'desc')
            ->limit(50)
            ->get()
            ->map(fn (Patient $p) => [
                'id' => $p->id,
                'first_name' => $p->first_name,
                'paternal_last_name' => $p->paternal_last_name,
                'maternal_last_name' => $p->maternal_last_name,
                'full_name' => $p->fullName,
                'age' => $p->age,
                'birth_date' => $p->birth_date?->toDateString(),
                'phone_primary' => $p->phone_primary,
                'address' => $p->address,
                'label' => "{$p->fullName} · ".($p->phone_primary ?: 'sin teléfono'),
            ]);

        return Inertia::render('Worklist', [
            'studies' => $studies,
            'patients' => $recentPatients,
            'filters' => [
                'branch_id' => $branchId,
                'start_date' => $startDate,
                'end_date' => $endDate,
                'status' => $status,
                'search' => $search,
                'origin' => $origin,
                // Los campos de fecha siguen mostrando su valor aunque NO se hayan aplicado
                // (búsqueda por texto, o agenda QX sin fechas): esto se lo dice a la UI para
                // que avise, en vez de que el filtro parezca mentir.
                'date_filter_applied' => $applyDateFilter,
            ],
            // F2 · tasa de cafetería: la caja teclea el ticket CON IVA y el POS lo muestra así.
            'ivaCafeteria' => \App\Support\Iva::cafeteria(),
            'kpis' => [
                'today_count' => $todayCount,
                'today_collection' => $todayCollection,
                'pending_count' => $pendingPaymentsCount,
                'pending_total' => $pendingPaymentsTotal,
                // Cirugías programadas de hoy en adelante: la operación quirúrgica no cabe
                // en la ventana de "hoy" y sin esto no se ve que existe.
                'qx_upcoming' => $qxUpcoming,
            ],
            // Catálogo de estudios de laboratorio para el panel de recepción (mismos que la
            // estación clínica: una sola fuente de verdad).
            'labTests' => \App\Models\LabOrder::TESTS,
            'requiredPreop' => \App\Models\LabOrder::REQUIRED_PREOP,
            'catalogs' => [
                'branches' => $branches,
                'payers' => $payers,
                'studyTypes' => $studyTypes,
                'doctors' => $doctors,
                // Asignación de recepción (paridad v1: técnico y médico que interpreta)
                'technicians' => User::where('role', UserRole::TECNICO)->where('active', true)->get(['id', 'name']),
                'radiologists' => User::where('role', UserRole::MEDICO)->where('active', true)->get(['id', 'name']),
                'pricingMatrix' => $pricingMatrix,
                'statuses' => collect(StudyStatus::cases())->map(fn ($s) => [
                    'value' => $s->value,
                    'label' => $s->label(),
                ]),
                // Motivos de descuento (catálogo) para el selector del POS.
                'discountReasons' => \App\Models\DiscountReason::where('active', true)
                    ->orderBy('sort_order')->orderBy('name')->get(['id', 'name']),
                // Multi-RFC: empresas madre + sus RFC hijos, para elegir con cuál se timbra
                // al facturar un cobro desde la lista de trabajo.
                'emisores' => \App\Models\Emisor::billingOptions(),
                // Formas de pago del v1 (PaymentMethod) + bancos (catálogo v1) para el POS.
                'paymentMethods' => \App\Enums\PaymentMethod::options(),
                'banks' => [
                    'BANORTE', 'BBVA BANCOMER', 'BANAMEX', 'SANTANDER', 'HSBC', 'SCOTIABANK',
                    'BANBAJÍO', 'INBURSA', 'BANREGIO', 'BANCO AZTECA', 'BANCOPPEL', 'OTRO',
                ],
                // M6 · TARJETA CLIENTE FRECUENTE. `public_payer_id` es la ÚNICA
                // dependencia que acumula/canjea; `balances` trae el saldo de los
                // pacientes visibles en UNA consulta (no una por fila). El % por servicio
                // viaja en `studyTypes.points_percent`, que ya va arriba.
                'loyalty' => [
                    'public_payer_id' => $loyalty->publicPayer()?->id,
                    'method' => \App\Enums\PaymentMethod::PUNTOS->value,
                    'point_value' => \App\Domain\Loyalty\Services\LoyaltyService::POINT_VALUE,
                    'default_percent' => \App\Domain\Loyalty\Services\LoyaltyService::DEFAULT_POINTS_PERCENT,
                    'tax_factor' => \App\Domain\Loyalty\Services\LoyaltyService::ACCRUAL_TAX_FACTOR,
                    'balances' => $loyalty->balancesFor(
                        $studies->pluck('patient_id')->filter()->unique()->values()->all()
                    ),
                ],
            ],
        ]);
    }

    /**
     * Autocomplete patients search.
     */
    public function autocompletePatients(Request $request)
    {
        $search = $request->input('q');
        if (strlen($search) < 2) {
            return response()->json([]);
        }

        // Búsqueda vía Scout (Meilisearch o database engine según SCOUT_DRIVER);
        // withCount añade la cantidad de estudios.
        $patients = Patient::search($search)
            ->query(fn ($q) => $q->withCount('studies'))
            ->take(10)
            ->get()
            ->map(function ($patient) {
                return [
                    'id' => $patient->id,
                    'first_name' => $patient->first_name,
                    'paternal_last_name' => $patient->paternal_last_name,
                    'maternal_last_name' => $patient->maternal_last_name,
                    'full_name' => $patient->fullName,
                    'gender' => $patient->gender,
                    'birth_date' => $patient->birth_date ? $patient->birth_date->toDateString() : null,
                    'age' => $patient->age,
                    'studies_count' => $patient->studies_count,
                    'email' => $patient->email,
                    'phone_primary' => $patient->phone_primary,
                    'phone_secondary' => $patient->phone_secondary,
                    'address' => $patient->address,
                    'state' => $patient->state,
                    'municipality' => $patient->municipality,
                    'civil_status' => $patient->civil_status,
                    'occupation' => $patient->occupation,
                    // Etiqueta enriquecida: nombre · edad · nacimiento · # estudios
                    'label' => "{$patient->fullName} · {$patient->age} años · "
                        . ($patient->birth_date ? $patient->birth_date->format('d/m/Y') : 's/f')
                        . " · {$patient->studies_count} estudios",
                ];
            });

        return response()->json($patients);
    }

    /**
     * Autocomplete doctors search.
     */
    public function autocompleteDoctors(Request $request)
    {
        $search = $request->input('q');
        if (strlen($search) < 2) {
            return response()->json([]);
        }

        $doctors = Doctor::active()
            ->where('name', 'like', "%{$search}%")
            ->orWhere('specialty', 'like', "%{$search}%")
            ->limit(10)
            ->get()
            ->map(function ($doc) {
                return [
                    'id' => $doc->id,
                    'name' => $doc->name,
                    'label' => "{$doc->name} ({$doc->specialty})",
                ];
            });

        return response()->json($doctors);
    }

    /**
     * Create a new Study and Patient if necessary.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            // Patient details
            'patient_id' => 'nullable|exists:patients,id',
            'first_name' => 'required_without:patient_id|nullable|string|max:255',
            'paternal_last_name' => 'required_without:patient_id|nullable|string|max:255',
            'maternal_last_name' => 'nullable|string|max:255',
            'gender' => 'required_without:patient_id|nullable|string|in:M,F',
            'birth_date' => 'required_without:patient_id|nullable|date',
            'phone_primary' => 'required_without:patient_id|nullable|string',
            'phone_secondary' => 'nullable|string',
            'curp' => 'nullable|string|max:18',
            'email' => 'nullable|email|max:255',
            'address' => 'nullable|string',
            'state' => 'nullable|string',
            'municipality' => 'nullable|string',
            'civil_status' => 'nullable|string',
            'occupation' => 'nullable|string',

            // Study details
            'branch_id' => 'required|exists:branches,id',
            'payer_id' => 'required|exists:payers,id',
            'doctor_id' => 'nullable|exists:doctors,id',
            'doctor_name' => 'nullable|string|max:255', // If doctor is not in db, auto-create
            'study_type_ids' => 'required|array|min:1',
            'study_type_ids.*' => 'exists:study_types,id',
            'placeholder_reason' => 'nullable|string|max:255',
            'notes' => 'nullable|string',
        ]);

        // M1 · La Lista de Trabajo es la agenda ESTÁNDAR (no quirúrgica) de la clínica:
        // aquí recepción registra el procedimiento de consultorio. Lo quirúrgico se
        // programa en AgendaQX, que además crea el registro de `surgeries` (quirófano,
        // equipo, tiempos, checklist de cirugía segura) que este alta no crea.
        // La compuerta vive en el SERVIDOR: filtrar el buscador de la pantalla no basta,
        // un POST directo colaría la cirugía sin su hoja de programación.
        if ($rechazo = $this->rechazoPorServicioQuirurgico($validated['study_type_ids'])) {
            return redirect()->back()->withInput()->withErrors(['study_type_ids' => $rechazo]);
        }

        DB::beginTransaction();

        try {
            // 1. Resolve or Create Patient
            if ($validated['patient_id']) {
                $patient = Patient::findOrFail($validated['patient_id']);
            } else {
                $patient = Patient::create([
                    'first_name' => $validated['first_name'],
                    'paternal_last_name' => $validated['paternal_last_name'],
                    'maternal_last_name' => $validated['maternal_last_name'] ?? null,
                    'gender' => $validated['gender'],
                    'birth_date' => $validated['birth_date'],
                    'phone_primary' => $validated['phone_primary'],
                    'phone_secondary' => $validated['phone_secondary'] ?? null,
                    'curp' => isset($validated['curp']) ? strtoupper($validated['curp']) : null,
                    'email' => $validated['email'] ?? null,
                    'address' => $validated['address'] ?? null,
                    'state' => $validated['state'] ?? null,
                    'municipality' => $validated['municipality'] ?? null,
                    'civil_status' => $validated['civil_status'] ?? null,
                    'occupation' => $validated['occupation'] ?? null,
                ]);

                AuditLog::create([
                    'user_id' => Auth::id(),
                    'action' => 'PATIENT_CREATE',
                    'patient_id' => $patient->id,
                    'description' => "Paciente creado: {$patient->fullName}",
                    'ip_address' => $request->ip(),
                    'user_agent' => $request->userAgent(),
                ]);
            }

            // 2. Resolve Doctor (or create if doctor_name is provided)
            // `?? null`: son reglas `nullable`, así que la clave NO existe en $validated
            // cuando el cliente no la manda. La pantalla siempre la manda, pero un POST
            // sin médico solicitante reventaba con "Undefined array key" disfrazado de
            // «Error al registrar estudio» (lo destaparon los tests de M1).
            $doctorId = $validated['doctor_id'] ?? null;
            if (!$doctorId && !empty($validated['doctor_name'])) {
                // ANTES DE CREAR, BUSCAR.
                //
                // Este campo aceptaba texto libre y creaba un médico nuevo sin mirar si ya
                // existía. «Dr. Vargas», «Dr. E. Vargas» y «Emiliano Vargas Sotelo» se volvían
                // TRES médicos en el catálogo, sin cédula y sin expediente, y el reporte de
                // productividad por médico se partía en tres. Con la duplicación que ya arrastra
                // el equipo quirúrgico, esto la multiplica.
                //
                // La comparación es por nombre normalizado —sin acentos, sin mayúsculas, sin
                // títulos ni puntuación— y se hace en PHP a propósito: hacerla en SQL dependería
                // de la colación del motor, y esa es exactamente la clase de suposición que ya
                // dio un susto en este proyecto (la suite en SQLite, la clínica en MySQL).
                $doctor = $this->medicoYaRegistrado($validated['doctor_name']);

                if ($doctor) {
                    $doctorId = $doctor->id;
                } else {
                    $doctor = Doctor::create([
                        'name' => $validated['doctor_name'],
                        'specialty' => 'General / Desconocido',
                        'active' => true,
                    ]);
                    $doctorId = $doctor->id;

                    AuditLog::create([
                        'user_id' => Auth::id(),
                        'action' => 'DOCTOR_CREATE',
                        'description' => "Médico creado desde el registro de estudio, SIN credencializar "
                            ."(sin cédula ni expediente): {$doctor->name}. Completar en /medicos.",
                        'ip_address' => $request->ip(),
                        'user_agent' => $request->userAgent(),
                    ]);
                }
            }

            // 3. Create Study
            $study = Study::create([
                'patient_id' => $patient->id,
                'branch_id' => $validated['branch_id'],
                'payer_id' => $validated['payer_id'],
                'doctor_id' => $doctorId,
                'study_date' => Carbon::now(),
                // Crear un estudio en recepción = REGISTRO DE RECEPCIÓN (paciente presente) → EN_PROCESO,
                // con lo que entra a la Bandeja de Procedimientos (/interpretations). Las citas de Agenda nacen
                // AGENDADO y solo aparecen para los médicos cuando recepción las registra (ver update()).
                'status' => StudyStatus::EN_PROCESO,
                'placeholder_reason' => $validated['placeholder_reason'] ?? null,
                'notes' => $validated['notes'] ?? null,
            ]);

            // 4. Attach study types and calculate costs server-side
            $study->studyTypes()->attach($validated['study_type_ids']);
            $this->buildStudyCosts($study, $validated['study_type_ids'], (int) $validated['payer_id']);

            // Create Audit Log
            AuditLog::create([
                'user_id' => Auth::id(),
                'action' => 'STUDY_CREATE',
                'patient_id' => $patient->id,
                'study_id' => $study->id,
                'description' => "Estudio registrado exitosamente. Folio/ID: {$study->id} para paciente: {$patient->fullName}",
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            DB::commit();

            return redirect()->back()->with('success', 'Estudio registrado correctamente.');

        } catch (\Exception $e) {
            DB::rollBack();
            return redirect()->back()->withErrors([
                'error' => 'Error al registrar estudio: ' . $e->getMessage()
            ]);
        }
    }

    /**
     * GUARDAR de recepción (paridad v1 editarestudio, MainController:571).
     * Verifica/asigna datos del estudio y marca al paciente "en el edificio":
     * AGENDADO (8) → EN_PROCESO (1). Mejora sobre el v1 (que ponía 1 SIEMPRE):
     * no regresa estudios que ya avanzaron en el ciclo (9/10/3/4).
     */
    public function update(Request $request, int $id)
    {
        $study = Study::with('studyTypes')->findOrFail($id);
        // Candado de objeto (revisión 2026-11-23): la bandeja ya acota por unidad; la edición
        // por número de procedimiento no lo hacía.
        \Illuminate\Support\Facades\Gate::authorize('view', $study);

        $validated = $request->validate([
            'patient_id' => 'required|exists:patients,id',
            'payer_id' => 'required|exists:payers,id',
            'doctor_id' => 'nullable|exists:doctors,id',
            'technician_id' => 'nullable|exists:users,id',
            'radiologist_id' => 'nullable|exists:users,id',
            'study_date' => 'required|date',
            'study_type_ids' => 'required|array|min:1',
            'study_type_ids.*' => 'exists:study_types,id',
            'notes' => 'nullable|string',
        ]);

        // M1 · Misma compuerta que en el alta, con una excepción necesaria: el estudio que
        // NACIÓ de una cirugía (AgendaQX lo crea con su servicio quirúrgico ya pegado)
        // pasa por este mismo GUARDAR de recepción, y no puede rechazarse a sí mismo.
        // Así que se toleran los quirúrgicos YA ligados y se bloquea agregar uno nuevo.
        $yaLigados = $study->studyTypes->pluck('id')->all();
        $nuevos = array_values(array_diff(
            array_map('intval', $validated['study_type_ids']),
            array_map('intval', $yaLigados),
        ));
        if ($rechazo = $this->rechazoPorServicioQuirurgico($nuevos)) {
            return redirect()->back()->withErrors(['study_type_ids' => $rechazo]);
        }

        DB::beginTransaction();

        try {
            $statusBefore = $study->status;

            $study->update([
                'patient_id' => $validated['patient_id'],
                'payer_id' => $validated['payer_id'],
                // Mismas reglas `nullable` que en store(): la clave puede no venir.
                'doctor_id' => $validated['doctor_id'] ?? null,
                'technician_id' => $validated['technician_id'] ?? null,
                'radiologist_id' => $validated['radiologist_id'] ?? null,
                'study_date' => Carbon::parse($validated['study_date']),
                'notes' => $validated['notes'] ?? null,
            ]);

            // Sincronizar estudios solicitados + recalcular costos server-side si cambió algo.
            $newTypeIds = collect($validated['study_type_ids'])->map(fn ($v) => (int) $v)->sort()->values();
            $currentTypeIds = $study->studyTypes->pluck('id')->sort()->values();
            $payerChanged = (int) $study->getOriginal('payer_id') !== (int) $validated['payer_id'];

            // Si el total persistido es $0 (tarifa faltante al agendar, corregida después en el
            // catálogo), se reconstruye aunque tipo/convenio no hayan cambiado — de lo contrario el
            // estudio queda cobrable en $0 para siempre. Ver BETA-TEST-SONNET5.md §2.1.
            // (Sin contar la cafetería: un procedimiento en $0 con consumo de cafetería sigue en $0.)
            $cafId = \App\Support\Cafeteria::id();
            $totalWasZero = (float) $study->costs->when($cafId, fn ($c) => $c->where('study_type_id', '!=', $cafId))->sum('price') <= 0.0;

            if ($newTypeIds->all() !== $currentTypeIds->all() || $payerChanged || $totalWasZero) {
                $study->studyTypes()->sync($newTypeIds);
                // El consumo de cafetería capturado en caja NO sale de los servicios: se preserva.
                \App\Support\Cafeteria::sinCafeteria($study->costs())->delete();
                $this->buildStudyCosts($study, $newTypeIds->all(), (int) $validated['payer_id']);
            }

            // REGISTRO DE RECEPCIÓN: al guardar una cita AGENDADA (el paciente llegó), el estudio pasa
            // a EN_PROCESO y recién entonces aparece en la Bandeja de Procedimientos (/interpretations). Los
            // médicos NO ven Agendados (decisión de producto, 2026-06-25).
            if ($statusBefore === StudyStatus::AGENDADO) {
                $study->update(['status' => StudyStatus::EN_PROCESO]);
            }

            AuditLog::create([
                'user_id' => Auth::id(),
                'action' => 'STUDY_RECEPTION_SAVE',
                'patient_id' => $study->patient_id,
                'study_id' => $study->id,
                'description' => $statusBefore === StudyStatus::AGENDADO
                    ? "Recepción confirmó llegada del paciente (Agendado → En proceso), estudio #{$study->id}"
                    : "Recepción actualizó datos del estudio #{$study->id}",
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            DB::commit();

            return redirect()->back()->with('success', $statusBefore === StudyStatus::AGENDADO
                ? 'Paciente recibido: el estudio pasó a "En proceso".'
                : 'Estudio actualizado correctamente.');
        } catch (\Exception $e) {
            DB::rollBack();
            return redirect()->back()->withErrors(['error' => 'Error al guardar: ' . $e->getMessage()]);
        }
    }

    /**
     * Entrega de resultados (paridad v1 entregarestudio + ENTREGADOA):
     * APROBADO (11) o RETRASO (5) → ENTREGADO (4) capturando a quién se entrega.
     * (Máquina acordada 2026-06-24: el estudio aprobado/firmado es lo que se entrega; "Para entrega"
     * es la pestaña de recepción sobre los APROBADOS sin entregar.)
     */
    public function deliver(Request $request, int $id)
    {
        $validated = $request->validate([
            'delivered_to' => 'required|string|max:255',
            'channel' => 'nullable|in:persona,email,whatsapp', // canal de entrega
        ]);

        $study = Study::with('patient')->findOrFail($id);
        // IDOR: control a nivel de objeto (sucursal / médico asignado).
        \Illuminate\Support\Facades\Gate::authorize('view', $study);

        // Aprobado/Retraso = primera entrega; Entregado = RE-ENVÍO manual (recepción reenvía la
        // interpretación firmada por correo/WhatsApp). No se permite entregar sin firma.
        if (! in_array($study->status, [StudyStatus::APROBADO, StudyStatus::RETRASO, StudyStatus::ENTREGADO], true)) {
            return redirect()->back()->withErrors([
                'error' => 'Solo se pueden enviar resultados de estudios aprobados (firmados).',
            ]);
        }

        // Entrega por CORREO: adjunta el PDF tokenizado al paciente (mismo enlace de result_tokens, 72h).
        if (($validated['channel'] ?? null) === 'email') {
            $interp = $study->interpretations()->where('status', 11)->where('is_current', true)
                ->latest('id')->first();
            if (! $interp || ! $study->patient->email) {
                return redirect()->back()->withErrors(['error' => 'El paciente no tiene correo o no hay reporte aprobado.']);
            }
            if (! \Illuminate\Support\Facades\Route::has('results.token')) {
                return redirect()->back()->withErrors(['error' => 'El portal de resultados no está disponible en este sistema.']);
            }
            $token = ResultToken::issueFor($study);
            Mail::to($study->patient->email)->send(new InterpretationResultMail($interp, \App\Support\PublicUrl::route('results.token', ['token' => $token->token])));
        }

        $study->update([
            'status' => StudyStatus::ENTREGADO,
            'delivered_to' => $validated['delivered_to'],
            'delivered_at' => Carbon::now(),
        ]);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'STUDY_DELIVER',
            'patient_id' => $study->patient_id,
            'study_id' => $study->id,
            'description' => "Resultados del estudio #{$study->id} entregados a: {$validated['delivered_to']}",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', 'Entrega registrada correctamente.');
    }

    /**
     * Devuelve el enlace tokenizado de resultados (para compartir por WhatsApp desde la entrega de
     * recepción) + el correo/teléfono del paciente. Solo si hay reporte aprobado. JSON.
     */
    public function resultLink(Request $request, int $id)
    {
        $study = Study::with('patient')->findOrFail($id);
        // IDOR: control a nivel de objeto (sucursal / médico asignado). Y emitir el enlace del
        // portal es ENTREGAR (revisión 2026-11-25): `StudyPolicy::shareResults`.
        \Illuminate\Support\Facades\Gate::authorize('shareResults', $study);
        $interp = $study->interpretations()->where('status', 11)->where('is_current', true)
            ->latest('id')->first();
        if (! $interp) {
            return response()->json(['error' => 'El estudio no tiene un reporte aprobado.'], 422);
        }
        if (! \Illuminate\Support\Facades\Route::has('results.token')) {
            return response()->json(['error' => 'El portal de resultados no está disponible en este sistema.'], 422);
        }
        $token = ResultToken::issueFor($study);

        return response()->json([
            'url' => \App\Support\PublicUrl::route('results.token', ['token' => $token->token]),
            // La vigencia viaja con el enlace: el mensaje que se le manda al paciente le dice
            // hasta cuándo sirve, y ese dato lo sabe el servidor, no la pantalla.
            'expires_at' => $token->expires_at?->toIso8601String(),
            'patient_email' => $study->patient->email,
            'patient_phone' => $study->patient->phone ?? $study->patient->cell_phone ?? null,
        ]);
    }

    /**
     * M1 · ¿Alguno de estos servicios es de QUIRÓFANO? Devuelve el mensaje de rechazo
     * (que dice A DÓNDE va el servicio, no solo que aquí no va) o null si todos son de
     * consultorio. La clasificación vive en `study_types.is_qx`, editable en Catálogos.
     */
    private function rechazoPorServicioQuirurgico(array $studyTypeIds): ?string
    {
        if (empty($studyTypeIds)) {
            return null;
        }

        $quirurgicos = StudyType::whereIn('id', $studyTypeIds)->quirurgico()->pluck('name');

        if ($quirurgicos->isEmpty()) {
            return null;
        }

        return 'El servicio «'.$quirurgicos->implode('», «').'» es de quirófano: se programa en AgendaQX '
            .'(/agenda-qx), que le asigna sala, equipo y hoja de programación quirúrgica. '
            .'Aquí solo se registran servicios de consultorio.';
    }

    /**
     * Costos por estudio (precio por dependencia + honorarios por reglas de datos).
     * Server-side SIEMPRE; usado por store() y update().
     */
    private function buildStudyCosts(Study $study, array $studyTypeIds, int $payerId): void
    {
        app(\App\Services\StudyCostService::class)->build($study, $studyTypeIds, $payerId);
    }

    /**
     * ¿Ya existe este médico en el catálogo, escrito de otra forma?
     *
     * Normaliza quitando acentos, mayúsculas, puntuación y los títulos de cortesía («Dr.»,
     * «Dra.», «Med.»), y compara el resto. Con eso «Dr. Vargas» y «dr vargas» son el mismo, y
     * «Emiliano Vargas Sotelo» y «Vargas Sotelo Emiliano» también, porque se comparan las
     * palabras ordenadas y no la cadena.
     *
     * Deliberadamente NO intenta ser listo con nombres parciales: «Dr. Vargas» y «Emiliano
     * Vargas Sotelo» siguen siendo dos. Fundir esos dos es una decisión clínica —puede haber dos
     * Vargas— y la toma una persona desde /medicos, no un `LIKE`.
     */
    private function medicoYaRegistrado(string $nombre): ?Doctor
    {
        $normaliza = function (string $t): string {
            $t = mb_strtolower(trim($t));
            $t = strtr($t, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
            $t = preg_replace('/\b(dr|dra|med|lic|mtro|mtra)\b\.?/u', '', $t);
            $t = preg_replace('/[^a-z0-9 ]/u', ' ', $t);
            $palabras = array_filter(explode(' ', preg_replace('/\s+/', ' ', trim($t))));
            sort($palabras);

            return implode(' ', $palabras);
        };

        $buscado = $normaliza($nombre);

        if ($buscado === '') {
            return null;
        }

        return Doctor::all()->first(fn (Doctor $d) => $normaliza((string) $d->name) === $buscado);
    }

}
