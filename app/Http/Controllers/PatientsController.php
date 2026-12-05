<?php

namespace App\Http\Controllers;

use App\Enums\StudyStatus;
use App\Models\AuditLog;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Setting;
use App\Models\Study;
use App\Models\StudyType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PatientsController extends Controller
{
    /** Chips de segmentación admitidas (whitelist: lo que no esté aquí no llega al SQL). */
    private const CHIPS = ['frecuentes', 'sin6m', 'sin12m', 'nuevos', 'hoy'];

    /**
     * Lada de país de esta instalación. La clínica opera en México y la normalización de
     * teléfonos de abajo (521 / 52 / 1) es la mexicana: si algún día el sistema se
     * instala fuera, ESTA constante y esa normalización se cambian juntas.
     */
    private const COUNTRY_CODE = '52';

    /** Tope de filas del export: un CSV es un archivo, no un volcado de la base. */
    private const EXPORT_LIMIT = 5000;

    /**
     * HISTÓRICO DE PACIENTES — herramienta de RETENCIÓN, no un buscador.
     *
     * Cada paciente sale con su PRIMER procedimiento, su ÚLTIMO y el TOTAL, calculados
     * en UNA sola consulta agregada. De esos tres números viven las chips: con un clic,
     * recepción tiene la lista de a quién llamar.
     *
     * Por qué esta pantalla deja de usar Scout: Meilisearch devuelve ids ordenados por
     * relevancia, no agregados; MIN/MAX/COUNT con GROUP BY y HAVING solo salen del SQL.
     * El autocomplete (`/patients/autocomplete`) sigue por Scout y no se toca.
     *
     * El INNER JOIN es deliberado: quien no tiene procedimientos no tiene historia que
     * segmentar. Para que los recién dados de alta no «desaparezcan» (y recepción crea
     * que el alta falló) se conservan DOS vías de búsqueda general: el interruptor
     * «padrón completo» de esta misma pantalla (`padron=1`, LEFT JOIN) y el autocomplete,
     * que sigue viendo a TODOS los pacientes.
     */
    public function index(Request $request): Response
    {
        $filters = $this->historyFilters($request);

        $patients = $this->historyQuery($filters)->paginate(15)->withQueryString();

        // El enlace de WhatsApp se calcula en el SERVIDOR, fila por fila: si el teléfono
        // no normaliza a 10 dígitos queda en null y la vista NO pinta el botón — un
        // enlace roto delante del paciente es peor que ningún enlace.
        $patients->getCollection()->transform(function (Patient $p) {
            $p->whatsapp_url = $this->whatsappUrl($p->phone_primary ?: $p->phone_secondary);

            return $p;
        });

        return Inertia::render('Patients', [
            'patients' => $patients,
            'filters' => $filters,
            'catalogs' => [
                'payers' => Payer::where('active', true)->orderBy('name')->get(['id', 'name']),
                'studyTypes' => StudyType::where('active', true)->orderBy('name')->get(['id', 'name']),
            ],
            'bloodTypes' => Patient::BLOOD_TYPES,
            'preRegistrosPendientes' => \App\Models\PatientRegistration::where('status', 'enviado')->count(),
        ]);
    }

    /**
     * Exporta el histórico a CSV con LOS MISMOS filtros de la pantalla.
     *
     * Compartir `historyFilters()` + `historyQuery()` con `index()` ES la garantía de que
     * se exporta lo que se ve: no hay una segunda consulta que pueda desviarse.
     */
    public function exportHistory(Request $request): StreamedResponse
    {
        $filters = $this->historyFilters($request);
        $rows = $this->historyQuery($filters)->limit(self::EXPORT_LIMIT)->get();

        // 🔴 Cliente vivo: esto es una extracción MASIVA de datos personales de pacientes
        // reales. NOM-024 / LFPDPPP piden saber quién la hizo y con qué recorte; sin este
        // registro el archivo sale del sistema sin dejar huella.
        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'PATIENT_HISTORY_EXPORT',
            'description' => 'Export CSV del histórico de pacientes ('.$rows->count().' filas)',
            'new_values' => array_filter($filters, fn ($v) => $v !== null && $v !== '' && $v !== false),
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        $callback = function () use ($rows) {
            $file = fopen('php://output', 'w');
            // BOM UTF-8: sin él Excel abre el archivo como Latin-1 y muestra Ã± por ñ.
            fwrite($file, "\xEF\xBB\xBF");
            fputcsv($file, [
                'Expediente', 'Paciente', 'Sexo', 'Edad', 'Teléfono', 'Correo', 'WhatsApp',
                'Primer procedimiento', 'Último procedimiento', 'Total de procedimientos',
            ]);

            foreach ($rows as $p) {
                $telefono = $p->phone_primary ?: ($p->phone_secondary ?: '');
                // Celdas seguras (revisión 2026-11-25): nombre y correo pueden venir del
                // pre-registro PÚBLICO del portal; un `=...` se abría en Excel como fórmula.
                fputcsv($file, \App\Support\CsvCell::row([
                    $p->id,
                    trim($p->paternal_last_name.' '.($p->maternal_last_name ?? '').', '.$p->first_name),
                    $p->gender,
                    $p->age,
                    $telefono,
                    $p->email ?? '',
                    $this->whatsappUrl($telefono) ?? '',
                    substr((string) $p->first_study, 0, 10),
                    substr((string) $p->last_study, 0, 10),
                    (int) $p->studies_count,
                ]));
            }

            fclose($file);
        };

        return response()->stream($callback, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="historico-pacientes.csv"',
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
            'Pragma' => 'no-cache',
        ]);
    }

    /**
     * Filtros del histórico ya saneados. Nada que no pase por aquí llega al SQL: las
     * listas cerradas se validan contra whitelist y las fechas contra formato.
     */
    private function historyFilters(Request $request): array
    {
        $chip = $request->input('chip');

        // MEDIDO EN ESTE ÁRBOL antes de escribir el filtro: `patients.gender` es un
        // string libre con default 'Otro' y la base guarda AMBOS vocabularios —
        // 'M'/'F'/'O' desde el alta de recepción (PatientsController::store, quickStore,
        // WorklistController) y 'Masculino'/'Femenino'/'Otro' desde LegacyMigrationSeeder
        // (la carga real de este cliente) y DemoFillSeeder. Un whitelist por igualdad
        // exacta contra 'M'/'F' habría filtrado a VACÍO EN SILENCIO sobre los pacientes
        // migrados. Por eso se compara por INICIAL en mayúsculas.
        $gender = strtoupper(substr(trim((string) $request->input('gender')), 0, 1));

        $search = trim((string) $request->input('search', ''));

        return [
            'search' => $search,
            'chip' => in_array($chip, self::CHIPS, true) ? $chip : null,
            'from' => $this->fecha($request->input('from')),
            'to' => $this->fecha($request->input('to')),
            'payer_id' => $this->entero($request->input('payer_id'), 1),
            'study_type_id' => $this->entero($request->input('study_type_id'), 1),
            'gender' => in_array($gender, ['M', 'F', 'O'], true) ? $gender : null,
            'age_min' => $this->entero($request->input('age_min'), 0, 130),
            'age_max' => $this->entero($request->input('age_max'), 0, 130),
            // BUSCAR POR NOMBRE INCLUYE SIEMPRE EL PADRÓN COMPLETO.
            //
            // La pantalla es una herramienta de segmentación, y por eso su lista por defecto sólo
            // trae a quien tiene procedimientos: sin historia no hay nada que segmentar. Pero
            // ESCRIBIR UN NOMBRE es otro acto — es buscar a una persona concreta—, y ahí el mismo
            // recorte se volvía una trampa: recepción daba de alta a una paciente, la buscaba de
            // inmediato, y no la encontraba, porque una recién dada de alta nunca tiene
            // procedimientos. La reacción natural es volver a capturarla → expedientes duplicados.
            //
            // El aviso de la pantalla («usa Ver padrón completo») sólo salía cuando la búsqueda no
            // devolvía NADA, y en el caso real devolvía a otra paciente parecida. Así que ni
            // aparecía ni avisaba.
            'padron' => $request->boolean('padron') || $search !== '',
        ];
    }

    /** Fecha 'Y-m-d' o null. El regex corre ANTES de Carbon: nada raro llega al parser. */
    private function fecha(mixed $value): ?string
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        try {
            $d = Carbon::createFromFormat('Y-m-d', $value);
        } catch (\Throwable) {
            return null;
        }

        // Ida y vuelta: PHP «arregla» los desbordes en silencio ('2026-02-31' → 3 de marzo)
        // y un filtro que se mueve solo es peor que uno que no se aplica.
        return $d->format('Y-m-d') === $value ? $d->toDateString() : null;
    }

    /** Entero dentro de [min,max] o null. `$request->integer()` no sirve: convierte basura en 0. */
    private function entero(mixed $value, int $min, ?int $max = null): ?int
    {
        if (! is_numeric($value)) {
            return null;
        }

        $n = (int) $value;

        return ($n < $min || ($max !== null && $n > $max)) ? null : $n;
    }

    /**
     * LA consulta: primer procedimiento, último y total por paciente, agregados en una
     * sola pasada. Traducida a Eloquent con parámetros ligados de punta a punta — el
     * WHERE por concatenación de strings del legacy es inyección de manual y no se copia.
     */
    private function historyQuery(array $f): Builder
    {
        $q = Patient::query()
            ->select('patients.*')
            ->selectRaw('MIN(studies.study_date) as first_study')
            ->selectRaw('MAX(studies.study_date) as last_study')
            ->selectRaw('COUNT(studies.id) as studies_count')
            ->groupBy('patients.id');

        // Revisión de seguridad 2026-11-25: el padrón y el histórico enseñan solo a los pacientes
        // que PatientPolicy deja abrir (su unidad, o sin ningún episodio), y cuentan solo los
        // procedimientos de la unidad de quien consulta: fechas y totales de otra unidad también
        // dicen dónde se atendió alguien.
        $usuario = auth()->user();
        \App\Policies\PatientPolicy::constrain($q, $usuario);
        $unidad = $usuario->seesAllBranches() ? null : ($usuario->branch_id ?? -1);

        // Los recortes que hablan de PROCEDIMIENTOS. En el padrón viajan a la condición
        // del JOIN (y no al WHERE) para que un paciente sin procedimientos siga saliendo
        // aunque haya un rango de fechas puesto.
        $recorteEstudios = function ($j) use ($f, $unidad) {
            if ($unidad !== null) {
                $j->where('studies.branch_id', $unidad);
            }
            // DECISIÓN DE DOMINIO de este árbol (aquí divergimos del hermano): un
            // procedimiento CANCELADO no es una visita. Contarlo pondría a un paciente
            // que canceló como «vino la semana pasada» y lo sacaría de la lista de a
            // quién llamar — justo al revés de para lo que sirve esta pantalla. Los
            // AGENDADOS sí cuentan: a quien ya tiene cita no hay que llamarlo a agendar.
            $j->where('studies.status', '!=', StudyStatus::CANCELADO->value);

            if ($f['from']) {
                $j->whereDate('studies.study_date', '>=', $f['from']);
            }
            if ($f['to']) {
                // whereDate en AMBOS extremos: `study_date` es DATETIME y un `<= 'Y-m-d'`
                // a secas perdería todo lo capturado después de la medianoche del último día.
                $j->whereDate('studies.study_date', '<=', $f['to']);
            }
            if ($f['payer_id']) {
                $j->where('studies.payer_id', $f['payer_id']);
            }
            if ($f['study_type_id']) {
                // Un procedimiento tiene N servicios: el filtro va por la PIVOTE, con
                // EXISTS crudo y parámetro ligado (EXISTS se comporta igual en MySQL y en
                // SQLite, así que la misma expresión sirve dentro del JOIN y del WHERE).
                $j->whereRaw(
                    'EXISTS (SELECT 1 FROM study_study_type WHERE study_study_type.study_id = studies.id'
                    .' AND study_study_type.study_type_id = ?)',
                    [$f['study_type_id']]
                );
            }
        };

        if ($f['padron']) {
            // Padrón completo: la vía de búsqueda general. LEFT JOIN para que el paciente
            // recién dado de alta aparezca (con 0 procedimientos) en vez de «desaparecer».
            $q->leftJoin('studies', function ($j) use ($recorteEstudios) {
                $j->on('studies.patient_id', '=', 'patients.id');
                $recorteEstudios($j);
            });
        } else {
            // INNER JOIN a propósito: sin procedimientos no hay historia que segmentar.
            $q->join('studies', 'studies.patient_id', '=', 'patients.id');
            $recorteEstudios($q);
        }

        $this->aplicaBusqueda($q, $f['search']);

        // Recortes que hablan del PACIENTE (valen igual en histórico y en padrón).
        if ($f['gender']) {
            // Por inicial y en mayúsculas: cubre 'F' y 'Femenino' con la misma consulta.
            // UPPER + SUBSTR existen igual en MySQL y en SQLite: no hace falta partir por driver.
            $q->whereRaw("UPPER(SUBSTR(COALESCE(patients.gender,''), 1, 1)) = ?", [$f['gender']]);
        }
        if ($f['age_min'] !== null) {
            // Edad ≥ min  ⟺  nació a más tardar hoy - min años (el cumpleaños de hoy entra).
            $q->whereDate('patients.birth_date', '<=', now()->subYears($f['age_min'])->toDateString());
        }
        if ($f['age_max'] !== null) {
            // Edad ≤ max  ⟺  nació después de hoy - (max+1) años (el día del cumpleaños entra).
            $q->whereDate('patients.birth_date', '>=', now()->subYears($f['age_max'] + 1)->addDay()->toDateString());
        }

        $this->aplicaChip($q, $f['chip']);

        return $f['padron']
            // El padrón es un directorio: se lee por nombre. (Ordenarlo por `last_study`
            // DESC mandaría justo a los recién dados de alta —sin fecha— al final.)
            ? $q->orderBy('patients.paternal_last_name')->orderBy('patients.first_name')
            : $q->orderByDesc('last_study')->orderBy('patients.id');
    }

    /**
     * Búsqueda de DOS VÍAS.
     *
     * Numérica (dígitos y separadores): expediente EXACTO, y además teléfono normalizado
     * —quitando guiones, espacios y paréntesis en el propio SQL, porque la gente teclea
     * 625-111-00-22 y la BD guarda 6251110022— pero SOLO desde 7 dígitos: sin ese umbral,
     * buscar el expediente «1» devuelve media ciudad (todo teléfono lleva un 1 en algún
     * lado) y la búsqueda por expediente deja de servir.
     *
     * Textual: nombre y apellidos sueltos, más el nombre completo en LOS DOS ÓRDENES con
     * CONCAT. Nunca `||`: en MySQL (producción) `||` es OR lógico y la búsqueda por nombre
     * completo devolvería cualquier cosa — un bug que solo se ve fuera de SQLite.
     */
    private function aplicaBusqueda(Builder $q, string $term): void
    {
        if ($term === '') {
            return;
        }

        $digits = preg_replace('/\D+/', '', $term);
        $esNumerica = $digits !== '' && $digits === preg_replace('/[\s\-().+]+/', '', $term);

        if ($esNumerica) {
            $buscaTelefono = strlen($digits) >= 7;

            $q->where(function ($w) use ($digits, $buscaTelefono) {
                $w->where('patients.id', (int) $digits);

                if (! $buscaTelefono) {
                    return;
                }

                foreach (['phone_primary', 'phone_secondary'] as $columna) {
                    $w->orWhereRaw(
                        "REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(patients.{$columna},''),' ',''),'-',''),'(',''),')','') LIKE ?",
                        ['%'.$digits.'%']
                    );
                }
            });

            return;
        }

        $like = '%'.$term.'%';

        $q->where(function ($w) use ($like) {
            $w->where('patients.first_name', 'like', $like)
                ->orWhere('patients.paternal_last_name', 'like', $like)
                ->orWhere('patients.maternal_last_name', 'like', $like)
                ->orWhere('patients.email', 'like', $like)
                ->orWhereRaw(
                    "CONCAT(patients.first_name,' ',patients.paternal_last_name,' ',COALESCE(patients.maternal_last_name,'')) LIKE ?",
                    [$like]
                )
                ->orWhereRaw(
                    "CONCAT(patients.paternal_last_name,' ',COALESCE(patients.maternal_last_name,''),' ',patients.first_name) LIKE ?",
                    [$like]
                );
        });
    }

    /**
     * Las chips van en HAVING, NUNCA en WHERE: comparan AGREGADOS, y un WHERE los
     * evaluaría fila por fila (cada procedimiento suelto) en vez de por paciente.
     *
     * La semántica es sagrada y confundirla manda a recepción a «recuperar» pacientes
     * activos: «sin venir» mira el ÚLTIMO procedimiento (quien regresó no está perdido)
     * y «nuevos» mira el PRIMERO (quien ya venía no es nuevo).
     */
    private function aplicaChip(Builder $q, ?string $chip): void
    {
        match ($chip) {
            'frecuentes' => $q->havingRaw('COUNT(studies.id) >= 10'),
            'sin6m' => $q->havingRaw('MAX(studies.study_date) < ?', [now()->subMonths(6)->toDateString()]),
            'sin12m' => $q->havingRaw('MAX(studies.study_date) < ?', [now()->subMonths(12)->toDateString()]),
            'nuevos' => $q->havingRaw('MIN(studies.study_date) >= ?', [now()->subMonth()->toDateString()]),
            // Rango explícito [hoy 00:00, mañana 00:00) en vez de DATE(MAX(...)): no depende
            // de la función de fecha del motor y toma el día completo.
            'hoy' => $q->havingRaw('MAX(studies.study_date) >= ? AND MAX(studies.study_date) < ?', [
                now()->startOfDay()->toDateTimeString(),
                now()->addDay()->startOfDay()->toDateTimeString(),
            ]),
            default => null,
        };
    }

    /**
     * Teléfono → enlace de WhatsApp, calculado en el SERVIDOR.
     *
     * Normaliza las ladas que la gente teclea en México (+52 1 …, 52 …, 1 …) hasta dejar
     * 10 dígitos. Si no lo consigue devuelve null y el botón NO se pinta.
     * El saludo lleva la identidad de ESTA instalación (Configuración → Empresa), no un
     * nombre de cliente quemado en el código.
     */
    private function whatsappUrl(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);
        $lada = self::COUNTRY_CODE;

        if (strlen($digits) === 13 && str_starts_with($digits, $lada.'1')) {
            $digits = substr($digits, 3);
        } elseif (strlen($digits) === 12 && str_starts_with($digits, $lada)) {
            $digits = substr($digits, 2);
        } elseif (strlen($digits) === 11 && str_starts_with($digits, '1')) {
            $digits = substr($digits, 1);
        }

        if (strlen($digits) !== 10) {
            return null;
        }

        $empresa = trim((string) Setting::get('company_name', '')) ?: (string) config('app.name');
        $texto = rawurlencode("Hola, le escribimos de {$empresa}. Queremos saber cómo ha seguido y apoyarle con su siguiente cita.");

        return 'https://wa.me/'.$lada.$digits.'?text='.$texto;
    }

    /**
     * Store or update a patient.
     */
    public function store(Request $request)
    {
        $request->validate([
            'id' => 'nullable|exists:patients,id',
            'first_name' => 'required|string|max:100',
            'paternal_last_name' => 'required|string|max:100',
            'maternal_last_name' => 'nullable|string|max:100',
            'gender' => 'required|in:M,F,O',
            // CURP: llave de identidad de persona para SIRES/NOM-024 y para el CFDI.
            //
            // Se acepta vacía —el sistema no puede exigir lo que la paciente no traiga— pero
            // si viene, tiene que ser una CURP y ser de ELLA:
            //  · formato oficial (RENAPO): 4 letras, 6 dígitos de fecha, H/M, 5 de entidad y
            //    consonantes, y los 2 de homoclave/verificador. Antes pasaba «PRUEBA123».
            //  · única entre expedientes vivos. El formulario de alta arrastraba la CURP de la
            //    paciente anterior y el servidor la aceptaba: dos expedientes con la misma CURP
            //    real, producidos capturando dos pacientes seguidas. El defecto de
            //    pantalla ya se corrigió; esta regla es la que impide que vuelva por cualquier
            //    otro camino (importación, API, formulario viejo en caché).
            'curp' => [
                'nullable', 'string', 'size:18',
                'regex:/^[A-Z]{4}\d{6}[HM][A-Z]{5}[A-Z0-9]\d$/i',
                Rule::unique('patients', 'curp')->ignore($request->input('id')),
            ],
            // Había DOS reglas para el mismo dato: aquí `required|date` (floja) y en la
            // edición `before_or_equal:today`. Se dio de alta a una paciente con nacimiento en
            // 2030 y la lista la mostró con «-3 años». La regla de ENTRADA era la débil, que es
            // justo donde el dato se crea.
            'birth_date' => 'required|date|before_or_equal:today',
            'state' => 'required|string|max:100',
            'municipality' => 'required|string|max:100',
            'address' => 'nullable|string|max:500',
            'phone_primary' => 'required|string|max:20',
            'phone_secondary' => 'nullable|string|max:20',
            'occupation' => 'nullable|string|max:150',
            'civil_status' => 'nullable|string|max:50',
            'blood_type' => ['nullable', Rule::in(Patient::BLOOD_TYPES)],
            'email' => 'nullable|email|max:150',
            'referred_by' => 'nullable|string|max:255',
            'medical_history' => 'nullable|array',
        ]);

        // M7 (revisión 2026-11-23): la ruta pide `cap:menu.pacientes,crear`, y con un `id` en
        // el cuerpo este mismo método EDITA un expediente existente. Dar de alta no es
        // corregir: con `id` se exige además la capacidad de editar de la pantalla y la
        // policy del paciente (el capturista «solo agregar» y cualquiera con solo `crear`
        // quedan fuera de la edición).
        if ($request->filled('id')) {
            $existente = Patient::findOrFail($request->input('id'));
            abort_unless(\App\Support\ViewAccess::allowsCap($request->user(), 'menu.pacientes', 'editar'), 403,
                'Tu puesto puede dar de alta pacientes, pero no modificar un expediente existente.');
            \Illuminate\Support\Facades\Gate::authorize('update', $existente);
        }

        Patient::updateOrCreate(
            ['id' => $request->id],
            $request->all()
        );

        // El aviso dice A QUIÉN se guardó: «Paciente guardado» no distingue entre haber
        // capturado a la paciente correcta y haber capturado dos veces a la misma.
        $guardado = Patient::find($request->id) ?? Patient::latest('id')->first();
        $nombre = $guardado?->fullName ?? 'la paciente';

        $aviso = "Se guardó a {$nombre}.";

        // Cirugía estética con una menor de edad no se bloquea desde aquí —hay procedimientos
        // legítimos y hay tutores— pero tampoco pasa en silencio.
        if ($guardado?->birth_date && $guardado->birth_date->age < 18) {
            $aviso .= ' Atención: es menor de edad ('.$guardado->birth_date->age.' años).';
        }

        return redirect()->back()->with('success', $aviso);
    }

    /**
     * Pantallas desde las que se da de alta a un paciente (B6, revisión 2026-11-23). El alta
     * rápida (`PatientPicker`) vive en la Lista de Trabajo, AgendaQX/Agendas y Consulta
     * Externa; el alta completa y el escaneo de identificación, en Pacientes y en la Lista de
     * Trabajo. Quien puede «crear» en cualquiera de ellas puede registrar a la paciente que
     * está recibiendo; quien solo mira (o no entra) no.
     */
    public const PATIENT_REGISTRATION_VIEWS = ['menu.pacientes', 'menu.worklist', 'menu.agenda_qx', 'menu.consulta_externa'];

    public static function canRegisterPatients(?\App\Models\User $user): bool
    {
        foreach (self::PATIENT_REGISTRATION_VIEWS as $key) {
            if (\App\Support\ViewAccess::allowsCap($user, $key, 'crear')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Alta rápida desde la agenda (paridad v1: botón REGISTRAR del modal de cita).
     * Captura mínima: nombre, apellido y teléfono; lo demás se completa cuando el
     * paciente llega (GUARDAR de recepción). Devuelve JSON para seleccionarlo
     * de inmediato en el autocomplete del modal.
     */
    public function quickStore(Request $request)
    {
        // B6 (revisión 2026-11-23): estaba abierta a cualquier autenticado.
        abort_unless(self::canRegisterPatients($request->user()), 403,
            'Tu puesto no da de alta pacientes.');

        $validator = \Illuminate\Support\Facades\Validator::make($request->all(), [
            'first_name' => 'required|string|max:100',
            'paternal_last_name' => 'required|string|max:100',
            'maternal_last_name' => 'nullable|string|max:100',
            'phone_primary' => 'required|string|max:20',
            // Obligatoria (revisión 2026-11-25): la columna es NOT NULL y sin fecha el alta
            // rápida daba 500. Cambiar la columna no sería una migración aditiva; además la
            // fecha es el segundo factor del portal de resultados y la base de la edad.
            'birth_date' => 'required|date|before_or_equal:today',
            'gender' => 'nullable|in:M,F,O',
        ], [
            'birth_date.required' => 'Escriba la fecha de nacimiento del paciente.',
        ]);
        // El buscador llama por `fetch`: un error de validación tiene que volver como JSON con
        // su mensaje (la app solo convierte a JSON las rutas de firma; aquí respondía con una
        // redirección y la pantalla decía «Error de red»).
        if ($validator->fails()) {
            return response()->json(['message' => $validator->errors()->first(), 'errors' => $validator->errors()], 422);
        }
        $validated = $validator->validated();

        $patient = Patient::create([
            ...$validated,
            'gender' => $validated['gender'] ?? 'O',
            // Defaults geográficos del centro; se corrigen al verificar datos en recepción.
            'state' => 'CHIHUAHUA',
            'municipality' => 'CHIHUAHUA',
        ]);

        return response()->json([
            'id' => $patient->id,
            'full_name' => $patient->full_name,
            'age' => $patient->age,
            'birth_date' => $patient->birth_date?->toDateString(),
            'phone_primary' => $patient->phone_primary,
            'studies_count' => 0,
            'label' => "{$patient->full_name} · " . ($patient->age !== null ? "{$patient->age} años · " : '')
                . "{$patient->phone_primary} · paciente nuevo",
        ], 201);
    }

    public function history(Request $request, $id = null)
    {
        $id = $id ?? $request->query('id');
        if (!$id) {
            return response()->json(['error' => 'ID de paciente requerido.'], 400);
        }
        $patient = Patient::findOrFail($id);
        // Revisión 2026-11-25: el modal del historial no revisaba el objeto (bastaba el número) y
        // traía los procedimientos y pagos de todas las unidades.
        \Illuminate\Support\Facades\Gate::authorize('view', $patient);
        $studies = \App\Policies\StudyPolicy::constrain(Study::with(['branch', 'studyTypes', 'payments']), $request->user())
            ->where('patient_id', $patient->id)
            ->orderBy('study_date', 'desc')
            ->get();

        return response()->json([
            'patient' => $patient,
            'studies' => $studies
        ]);
    }

    /**
     * Pantallas que usan el buscador de pacientes (`PatientPicker`): Lista de Trabajo, AgendaQX,
     * Consulta Externa, Cotizaciones y el padrón. Quien no abre ninguna no busca pacientes (M2).
     */
    private const GATES_DEL_BUSCADOR = ['ver-pacientes', 'ver-worklist', 'ver-agenda-qx', 'gestionar-consulta-externa', 'facturar'];

    /**
     * Autocomplete de pacientes (Scout) — compartido por agenda, agenda-qx, consulta externa,
     * cotizaciones y la bandeja de Procedimientos (`/interpretations/patients/search`).
     *
     * Devuelve solo lo que esas pantallas pintan (revisión 2026-11-25, minimización de M2 de
     * otro sistema de la familia): `PatientPicker` muestra nombre, edad, teléfono y procedimientos; la Lista de Trabajo,
     * al elegir, nombre, teléfono y domicilio. Antes salían también correo, segundo teléfono, estado,
     * municipio, estado civil y ocupación de hasta diez pacientes por consulta, sin que nadie los
     * usara. Prueba: PatientAutocompleteMinimizationTest.
     */
    public function autocomplete(Request $request)
    {
        $porBandeja = $request->routeIs('interpretations.patients-search');
        abort_unless($porBandeja || \Illuminate\Support\Facades\Gate::any(self::GATES_DEL_BUSCADOR), 403);

        $search = (string) $request->input('q');
        if (strlen($search) < 2) {
            return response()->json([]);
        }

        // A2 (revisión 2026-11-23): el rol que `PatientPolicy` y `StudyPolicy` dejan fuera del
        // expediente tampoco busca pacientes por nombre (esta respuesta lleva domicilio,
        // teléfonos y correo). Se monta también como `/interpretations/patients/search`.
        if (\App\Policies\StudyPolicy::excluded($request->user())) {
            return response()->json([]);
        }
        $conContacto = \Illuminate\Support\Facades\Gate::allows('ver-pacientes');
        $usuario = $request->user();

        // Revisión de seguridad 2026-11-25 (PatientPolicy por unidad). La bandeja de Procedimientos
        // solo encuentra a quien el usuario alcanza. El buscador de las pantallas de alta (agenda,
        // Lista de Trabajo, consulta, cotización) sigue encontrando a la persona en todas las
        // unidades, para que una paciente que llega a otra unidad no se duplique; pero de quien
        // no tiene episodios en la unidad de quien busca solo devuelve lo que identifica (nombre,
        // sexo, edad y nacimiento): ni contacto ni cuántos procedimientos tiene.
        $enAlcance = fn () => \App\Policies\PatientPolicy::constrain(Patient::query(), $usuario)->select('patients.id');

        $patients = Patient::search($search)
            ->query(fn ($q) => $porBandeja ? \App\Policies\PatientPolicy::constrain($q, $usuario) : $q)
            ->take(10)
            ->get();
        $alcanzables = \App\Policies\PatientPolicy::seesAll($usuario)
            ? $patients->pluck('id')->all()
            : $enAlcance()->whereIn('patients.id', $patients->pluck('id'))->pluck('patients.id')->all();
        $conteos = \App\Policies\StudyPolicy::constrain(Study::query(), $usuario)
            ->whereIn('patient_id', $alcanzables)->selectRaw('patient_id, COUNT(*) as n')->groupBy('patient_id')->pluck('n', 'patient_id');

        $patients = $patients
            ->map(function ($patient) use ($conContacto, $alcanzables, $conteos) {
                if (! in_array($patient->id, $alcanzables, true)) {
                    return [
                        'id' => $patient->id,
                        'first_name' => $patient->first_name,
                        'paternal_last_name' => $patient->paternal_last_name,
                        'maternal_last_name' => $patient->maternal_last_name,
                        'full_name' => $patient->fullName,
                        'gender' => $patient->gender,
                        'age' => $patient->age,
                        'otra_unidad' => true,
                        'label' => "{$patient->fullName} · {$patient->age} años · "
                            .($patient->birth_date ? $patient->birth_date->format('d/m/Y') : 's/f')
                            .' · expediente en otra unidad',
                    ];
                }
                $patient->studies_count = (int) ($conteos[$patient->id] ?? 0);

                return [
                    'id' => $patient->id,
                    'first_name' => $patient->first_name,
                    'paternal_last_name' => $patient->paternal_last_name,
                    'maternal_last_name' => $patient->maternal_last_name,
                    'full_name' => $patient->fullName,
                    'gender' => $patient->gender,
                    'age' => $patient->age,
                    'studies_count' => $patient->studies_count,
                    'label' => "{$patient->fullName} · {$patient->age} años · "
                        . ($patient->birth_date ? $patient->birth_date->format('d/m/Y') : 's/f')
                        . " · {$patient->studies_count} estudios",
                ] + ($conContacto ? [
                    'phone_primary' => $patient->phone_primary,
                    'address' => $patient->address,
                ] : []);
            });

        return response()->json($patients);
    }

    /**
     * Autocomplete de médicos (referente / cirujano).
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
}
