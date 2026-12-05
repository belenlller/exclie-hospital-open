<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\LogArea;
use App\Models\LogEntry;
use App\Models\LogEntryAttachment;
use App\Models\LogEntryNote;
use App\Models\LogEntrySignature;
use App\Models\User;
use App\Support\ViewAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * BITÁCORAS POR ÁREA — especificación de la clínica, §3: «aquí se cargarán todas las bitácoras por área,
 * por lo que habrá una pestaña para cada una».
 *
 * ── LO QUE LA SPEC *NO* DICE, Y CÓMO SE RESOLVIÓ ──────────────────────────────────────
 * El documento de la clínica deja una nota entre paréntesis: «(Pedir clasificación de
 * bitácoras a enfermería y biomédica)». Es decir, la lista de áreas todavía no existe.
 * Inventarla y quemarla en código sería fingir que sí, y obligaría a un despliegue el día
 * que la entreguen. Por eso el catálogo `log_areas` es EDITABLE desde esta misma pantalla y
 * el seeder siembra cinco áreas evidentes MARCADAS COMO PROVISIONALES. Cuando enfermería y
 * biomédica den la clasificación definitiva, se captura; no se programa.
 *
 * ── EL PERMISO (SPEC §2) ─────────────────────────────────────────────────────────────
 * «Jefa de enfermería: … bitácoras de todas las áreas». Las demás enfermeras, las de su
 * ámbito. Eso NO se implementa con un rol nuevo (§2 del propio documento recomienda
 * capacidades, no seis roles más en el enum) ni ocultando pestañas — ocultar se salta
 * escribiendo la URL. Se implementa con DOS candados de servidor que se comprueban en cada
 * escritura:
 *
 *   1. `scope.bitacoras_todas` — capacidad del registro de vistas. Quien la tenga escribe en
 *      cualquier área. Se le otorga a la persona que ejerce la jefatura.
 *   2. `log_area_user` — el ámbito. Sin la capacidad anterior, solo se escribe en las áreas
 *      asignadas. Sin áreas asignadas no se escribe en ninguna.
 *
 * LEER es otra cosa: la spec restringe quién SUBE bitácoras, no quién las consulta, y una
 * bitácora sirve precisamente para que el turno siguiente se entere. Quien abre la pantalla
 * lee todas las áreas; escribir es lo que está acotado. La distinción es deliberada y está
 * anclada en pruebas.
 *
 * ── REVISIÓN Y FIRMA (decisiones de producto, 2026-08-29) ─────────────────────────────
 * 1. TODA bitácora se captura A CRITERIO de quien la llena. Aquí NO hay recordatorios, ni
 *    obligación por turno, ni bloqueo por bitácora faltante: eso lo decide la clínica, no
 *    el sistema, y programarlo habría convertido una práctica en un candado.
 * 2. La JEFATURA de enfermería REVISA y COMPLEMENTA. Complementar es AGREGAR
 *    (`log_entry_notes`), nunca reescribir: el texto del capturista se conserva y se ve
 *    quién agregó qué y cuándo. Y revisar NO es un candado: la bitácora sirve aunque nadie
 *    la revise, así que `reviewed_at` es un estado más, no un requisito para nada.
 * 3. La FIRMA es de MÉDICO y JEFATURA, y es DIGITAL: quién, cuándo y SOBRE QUÉ. El «sobre
 *    qué» se guarda como contenido congelado + sha256 (ver `LogEntry::canonicalContent()`),
 *    de modo que si alguien edita la bitácora después, la firma queda marcada NO VIGENTE en
 *    la pantalla y en el impreso. La firma no se borra nunca: si hay que corregir, se agrega
 *    una nota posterior — el mismo criterio de inmutabilidad que ya rige las checadas de
 *    personal y las notas del expediente (NOM-004).
 */
class LogBookController extends Controller
{
    /** Formatos de adjunto aceptados y tope. Lo que llega a una bitácora es papel escaneado. */
    private const ATTACH_RULES = ['file', 'mimes:pdf,png,jpg,jpeg,webp,heic,doc,docx,xlsx', 'max:10240'];

    /**
     * Pantalla del módulo: la tira de pestañas (una por área), el histórico filtrado y —
     * para quien administra— el catálogo de áreas y la asignación de ámbitos.
     */
    public function index(Request $request)
    {
        $user = $request->user();

        $filters = $request->validate([
            'area' => ['nullable', 'integer', 'exists:log_areas,id'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'q' => ['nullable', 'string', 'max:120'],
        ]);

        $areas = LogArea::withCount('entries')
            ->with('users:id,name')
            ->orderBy('sort')->orderBy('name')
            ->get();

        $query = LogEntry::with([
            'area:id,name',
            'equipment:id,name',
            'responsibleUser:id,name',
            'author:id,name',
            'reviewer:id,name',
            'notes',
            'signatures',
            'attachments:id,log_entry_id,original_name,mime,size_bytes',
        ]);

        if (! empty($filters['area'])) {
            $query->where('log_area_id', (int) $filters['area']);
        }
        // whereDate en LOS DOS extremos: `logged_at` es DATETIME y un `<=` contra la fecha
        // pelada se come el último día completo (todo lo posterior a las 00:00 se pierde).
        if (! empty($filters['from'])) {
            $query->whereDate('logged_at', '>=', Carbon::parse($filters['from'])->toDateString());
        }
        if (! empty($filters['to'])) {
            $query->whereDate('logged_at', '<=', Carbon::parse($filters['to'])->toDateString());
        }
        if (! empty($filters['q'])) {
            $needle = '%'.$filters['q'].'%';
            $query->where(function ($q) use ($needle) {
                $q->where('title', 'like', $needle)
                    ->orWhere('content', 'like', $needle)
                    ->orWhere('responsible_name', 'like', $needle);
            });
        }

        $entries = $query->orderByDesc('logged_at')->orderByDesc('id')
            ->paginate(25)->withQueryString()
            ->through(fn (LogEntry $e) => $this->row($e));

        return Inertia::render('LogBook', [
            'areas' => $areas->map(fn (LogArea $a) => [
                'id' => (int) $a->id,
                'name' => $a->name,
                'description' => (string) ($a->description ?? ''),
                'sort' => (int) $a->sort,
                'active' => (bool) $a->active,
                'provisional' => (bool) $a->provisional,
                'kind' => (string) ($a->kind ?? 'general'),
                'retired' => $a->retired_at !== null,
                'entries_count' => (int) $a->entries_count,
                'user_ids' => $a->users->pluck('id')->map(fn ($id) => (int) $id)->values(),
            ])->values(),
            'entries' => $entries,
            'filters' => [
                'area' => isset($filters['area']) ? (int) $filters['area'] : null,
                'from' => $filters['from'] ?? '',
                'to' => $filters['to'] ?? '',
                'q' => $filters['q'] ?? '',
            ],
            // Qué áreas puede ESCRIBIR este usuario. La pantalla la usa para no ofrecer un
            // botón que el servidor va a rechazar; el candado real está en cada acción.
            'writableAreaIds' => $this->writableAreaIds($user),
            'seesAllAreas' => (bool) $user?->seesAllLogAreas(),
            // Personal al que se puede asignar ámbito / poner como responsable del turno.
            'staff' => User::where('active', true)->orderBy('name')->get(['id', 'name'])
                ->map(fn (User $u) => ['id' => (int) $u->id, 'name' => $u->name])->values(),
            'caps' => ViewAccess::capabilities($user)['menu.bitacoras'] ?? [],
            // Administrar el CATÁLOGO de áreas es gestión de catálogos, no de enfermería:
            // la jefa sube bitácoras en todas las áreas, pero no inventa áreas nuevas.
            'canManageAreas' => (bool) $user?->can('gestionar-catalogos'),
            // JEFATURA: revisa, complementa y firma por enfermería. Es la misma capacidad
            // `scope.bitacoras_todas` — no se estrena un permiso más para la misma persona.
            'esJefatura' => (bool) $user?->isLogBookChief(),
            // La otra mitad de la firma. Sí es capacidad propia: es otra persona.
            'puedeFirmarMedico' => (bool) $user?->can('firmar-bitacora-medico'),
            // Biomédica: equipos del catálogo y el formato de inspección (normas).
            'equipment' => \App\Models\Equipment::with('operatingRoom:id,name')->where('active', true)->orderBy('name')
                ->get(['id', 'name', 'code', 'serial_number', 'operating_room_id', 'critical_for_or', 'service_status', 'next_maintenance_on'])
                ->map(fn ($q) => [
                    'id' => $q->id, 'name' => $q->name, 'code' => $q->code, 'room' => $q->operatingRoom?->name,
                    'critical' => (bool) $q->critical_for_or, 'out' => $q->isOutOfService(),
                    'next' => $q->next_maintenance_on?->format('d/m/Y'),
                ])->values(),
            'inspectionProtocol' => \App\Support\Biomedical\InspectionProtocol::forScreen(),
            'notice' => 'Las áreas marcadas como PROVISIONALES las supuso el sistema para que la pantalla no naciera vacía. '
                .'La clasificación definitiva la dan enfermería y biomédica (SPEC §3): cuando la entreguen se captura aquí y se quita la marca.',
        ]);
    }

    // ── Bitácoras ────────────────────────────────────────────────────────────

    /** Registra una bitácora en un área. El ámbito se comprueba SIEMPRE en el servidor. */
    public function store(Request $request)
    {
        $data = $request->validate([
            'log_area_id' => ['required', 'integer', 'exists:log_areas,id'],
            'logged_at' => ['required', 'date'],
            'shift' => ['nullable', 'string', 'max:20'],
            'title' => ['nullable', 'string', 'max:160'],
            'content' => ['required', 'string', 'max:8000'],
            'responsible_user_id' => ['nullable', 'integer', 'exists:users,id'],
            'responsible_name' => ['nullable', 'string', 'max:120'],
            'files' => ['nullable', 'array', 'max:10'],
            'files.*' => self::ATTACH_RULES,
            // Biomédica (19-oct): equipo + formato de inspección (opcionales; la bitácora sigue libre).
            'equipment_id' => ['nullable', 'integer', 'exists:equipment,id'],
            'inspection' => ['nullable', 'array'],
        ]);

        $this->authorizeArea($request, (int) $data['log_area_id']);

        $entry = LogEntry::create([
            'log_area_id' => (int) $data['log_area_id'],
            'logged_at' => Carbon::parse($data['logged_at']),
            'shift' => $data['shift'] ?? null,
            'title' => $data['title'] ?? null,
            'content' => $data['content'],
            // Si no se nombra responsable, lo es quien captura: una bitácora sin responsable
            // no sirve de nada en una revisión.
            'responsible_user_id' => $data['responsible_user_id'] ?? Auth::id(),
            'responsible_name' => $data['responsible_name'] ?? null,
            'created_by' => Auth::id(),
            'equipment_id' => $data['equipment_id'] ?? null,
            'inspection' => \App\Support\Biomedical\InspectionProtocol::sanitize($data['inspection'] ?? null),
        ]);
        \App\Services\BiomedicalStatus::apply($entry);

        foreach ((array) $request->file('files', []) as $file) {
            $this->attach($entry, $file);
        }

        return back()->with('success', 'Bitácora registrada.');
    }

    /** Corrige una bitácora ya capturada (incluido moverla de área). */
    public function update(Request $request, LogEntry $logEntry)
    {
        $data = $request->validate([
            'log_area_id' => ['required', 'integer', 'exists:log_areas,id'],
            'logged_at' => ['required', 'date'],
            'shift' => ['nullable', 'string', 'max:20'],
            'title' => ['nullable', 'string', 'max:160'],
            'content' => ['required', 'string', 'max:8000'],
            'responsible_user_id' => ['nullable', 'integer', 'exists:users,id'],
            'responsible_name' => ['nullable', 'string', 'max:120'],
            'equipment_id' => ['nullable', 'integer', 'exists:equipment,id'],
            'inspection' => ['nullable', 'array'],
        ]);

        // Las DOS áreas: la de origen (de la que se saca) y la de destino. Comprobar solo
        // una permitiría mover una bitácora hacia o desde un área fuera del ámbito.
        $this->authorizeArea($request, (int) $logEntry->log_area_id);
        $this->authorizeArea($request, (int) $data['log_area_id']);
        $this->authorizeOwnerOrChief($request, $logEntry);

        // Huella ANTES de tocar nada: es lo que permite decir en la bitácora de auditoría
        // qué firma dejó de corresponder por culpa de esta edición.
        $eraFirmada = $logEntry->isSigned();
        $digestPrevio = $logEntry->contentDigest();
        $areaPrevia = (int) $logEntry->log_area_id;

        $logEntry->update([
            'log_area_id' => (int) $data['log_area_id'],
            'logged_at' => Carbon::parse($data['logged_at']),
            'shift' => $data['shift'] ?? null,
            'title' => $data['title'] ?? null,
            'content' => $data['content'],
            'responsible_user_id' => $data['responsible_user_id'] ?? $logEntry->responsible_user_id,
            'responsible_name' => $data['responsible_name'] ?? null,
            'equipment_id' => $data['equipment_id'] ?? null,
            'inspection' => \App\Support\Biomedical\InspectionProtocol::sanitize($data['inspection'] ?? null),
        ]);
        \App\Services\BiomedicalStatus::apply($logEntry);

        // Editar una bitácora FIRMADA es posible, pero no puede ser silencioso: las firmas
        // quedan marcadas NO VIGENTES por el hash (la pantalla y el impreso lo gritan) y el
        // hecho queda en la bitácora de auditoría con quién lo hizo. La firma NO se borra:
        // es constancia de que ese día se firmó otro texto.
        if ($eraFirmada && $digestPrevio !== $logEntry->fresh()->contentDigest()) {
            AuditLog::create([
                'user_id' => Auth::id(),
                'action' => 'LOGBOOK_SIGNED_ENTRY_EDITED',
                'description' => 'Se modificó la bitácora #'.$logEntry->id.' DESPUÉS de firmada: '
                    .'las firmas registradas quedan NO VIGENTES.',
                'model_type' => LogEntry::class,
                'model_id' => $logEntry->id,
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            return back()->with('success', 'Bitácora actualizada. OJO: estaba firmada, y las firmas quedaron marcadas como NO VIGENTES.');
        }

        // Revisión 2026-11-25: TODA corrección deja rastro, no solo la de una bitácora firmada.
        // Antes se podía reescribir en silencio lo que capturó otra persona: la bitácora es
        // evidencia ante verificación sanitaria y su historia no puede depender de la memoria.
        $digestNuevo = $logEntry->fresh()->contentDigest();
        if ($digestPrevio !== $digestNuevo || $areaPrevia !== (int) $logEntry->log_area_id) {
            AuditLog::create([
                'user_id' => Auth::id(),
                'action' => 'LOGBOOK_ENTRY_EDITED',
                'description' => 'Se corrigió la bitácora #'.$logEntry->id.' (capturada por el usuario #'.($logEntry->created_by ?? '—').').',
                'model_type' => LogEntry::class,
                'model_id' => $logEntry->id,
                'old_values' => ['digest' => $digestPrevio, 'log_area_id' => $areaPrevia],
                'new_values' => ['digest' => $digestNuevo, 'log_area_id' => (int) $logEntry->log_area_id],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        }

        return back()->with('success', 'Bitácora actualizada.');
    }

    /**
     * Baja de una bitácora. Los archivos del disco se van con ella (si no, quedan huérfanos).
     *
     * Una bitácora FIRMADA no se borra, ni por administración: es registro con valor
     * probatorio ante verificación sanitaria, y borrarlo se llevaría también las firmas —
     * que es justo lo que no debe poder desaparecer. Si está mal, se agrega una nota
     * posterior; el mismo criterio que ya rige las checadas de personal y la NOM-004.
     */
    public function destroy(Request $request, LogEntry $logEntry)
    {
        $this->authorizeArea($request, (int) $logEntry->log_area_id);
        $this->authorizeOwnerOrChief($request, $logEntry);

        abort_if(
            $logEntry->isSigned(),
            403,
            'Esta bitácora está firmada: no se borra. Si hay que corregirla, agregue una nota posterior.',
        );

        // Revisión 2026-11-25: el borrado deja rastro con la huella de lo que se borró.
        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'LOGBOOK_ENTRY_DELETED',
            'description' => 'Se borró la bitácora #'.$logEntry->id.' del área #'.$logEntry->log_area_id
                .' (capturada por el usuario #'.($logEntry->created_by ?? '—').', '.$logEntry->attachments->count().' adjunto(s)).',
            'model_type' => LogEntry::class,
            'model_id' => $logEntry->id,
            'old_values' => ['digest' => $logEntry->contentDigest(), 'logged_at' => $logEntry->logged_at?->toIso8601String()],
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        foreach ($logEntry->attachments as $attachment) {
            Storage::disk($this->uploadsDisk())->delete($attachment->file_path);
        }
        $logEntry->delete();

        return back()->with('success', 'Bitácora eliminada.');
    }

    // ── Revisión de la jefatura y complementos ───────────────────────────────

    /**
     * COMPLEMENTAR: la jefatura AGREGA sin borrar lo del capturista (decisión 2 del responsable del producto).
     *
     * El `kind` lo decide el servidor con el hecho, no el formulario: si la bitácora ya tiene
     * firma, lo que se escriba es una ACLARACIÓN posterior a la firma y así queda etiquetado
     * para siempre. Una etiqueta que eligiera el usuario podría mentir sobre el momento.
     */
    public function storeNote(Request $request, LogEntry $logEntry)
    {
        // El candado ANTES de validar: quien no es jefatura no tiene por qué enterarse de
        // qué campos acepta este formulario.
        $this->authorizeChief($request);

        $data = $request->validate([
            'body' => ['required', 'string', 'max:8000'],
        ]);

        $user = $request->user();
        $note = $logEntry->notes()->create([
            'kind' => $logEntry->isSigned() ? LogEntryNote::KIND_ACLARACION : LogEntryNote::KIND_COMPLEMENTO,
            'body' => $data['body'],
            'author_id' => $user?->id,
            // Congelado al escribir: el rastro debe seguir diciendo quién agregó qué aunque
            // esa persona se dé de baja del sistema después.
            'author_name' => $user?->name,
        ]);

        return back()->with('success', $note->isAclaracion()
            ? 'Nota posterior agregada. La bitácora estaba firmada: el texto firmado no se tocó.'
            : 'Complemento agregado. El texto del capturista se conserva.');
    }

    /**
     * REVISADA / SIN REVISAR. No es un candado y no bloquea nada: la bitácora sirve aunque
     * nadie la revise. Es un estado adicional que dice «la jefatura ya la vio», con nombre y
     * hora, y se puede quitar porque marcarla por error no debería costar una nota jurada.
     */
    public function review(Request $request, LogEntry $logEntry)
    {
        $this->authorizeChief($request);

        $request->validate(['reviewed' => ['nullable', 'boolean']]);

        $marcar = $request->boolean('reviewed', true);
        $logEntry->update([
            'reviewed_at' => $marcar ? now() : null,
            'reviewed_by' => $marcar ? Auth::id() : null,
        ]);

        return back()->with('success', $marcar ? 'Bitácora marcada como revisada.' : 'Se quitó la marca de revisada.');
    }

    // ── Firma digital (médico + jefatura de enfermería) ──────────────────────

    /**
     * FIRMAR. Registra QUIÉN, CUÁNDO y SOBRE QUÉ.
     *
     * El «sobre qué» es la cadena canónica de la bitácora congelada (`signed_content`) y su
     * sha256 (`content_hash`). Si después alguien edita la bitácora, el hash deja de cuadrar
     * y la firma se muestra NO VIGENTE en pantalla y en el impreso: ese es el mecanismo por
     * el que una bitácora firmada no se puede modificar en silencio.
     *
     * No hay ruta para borrar una firma, y no la habrá. Si el texto cambió, se firma otra vez
     * y queda un renglón NUEVO — el anterior se conserva como constancia de lo que se firmó
     * aquel día. Sobrescribir una firma sería poder reescribir la historia.
     */
    public function sign(Request $request, LogEntry $logEntry)
    {
        $data = $request->validate([
            'role' => ['required', 'string', Rule::in([LogEntrySignature::ROLE_MEDICO, LogEntrySignature::ROLE_JEFATURA])],
        ]);

        $user = $request->user();
        abort_unless(
            (bool) $user?->canSignLogEntryAs($data['role']),
            403,
            'No tiene la firma de bitácoras para ese rol.',
        );

        // Ya firmada Y vigente por ese rol: no se firma dos veces lo mismo. Si la firma
        // quedó NO VIGENTE porque el texto cambió, sí se puede volver a firmar — el nuevo
        // renglón cubre el texto nuevo y el viejo se queda donde está.
        if ($logEntry->hasCurrentSignature($data['role'])) {
            return back()->withErrors([
                'role' => 'Esta bitácora ya tiene la firma vigente de '
                    .(LogEntrySignature::ROLE_LABELS[$data['role']] ?? $data['role']).'.',
            ]);
        }

        $contenido = $logEntry->canonicalContent();
        $firma = $logEntry->signatures()->create([
            'role' => $data['role'],
            'user_id' => $user->id,
            'signer_name' => $user->name,
            'signed_at' => now(),
            'content_hash' => hash('sha256', $contenido),
            'signed_content' => $contenido,
        ]);

        AuditLog::create([
            'user_id' => $user->id,
            'action' => 'LOGBOOK_SIGNED',
            'description' => 'Firma digital ('.$firma->roleLabel().') de la bitácora #'.$logEntry->id
                .' · huella '.$firma->shortHash(),
            'model_type' => LogEntry::class,
            'model_id' => $logEntry->id,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return back()->with('success', 'Bitácora firmada como '.$firma->roleLabel().'.');
    }

    // ── Impreso por área y periodo ───────────────────────────────────────────

    /**
     * IMPRESO de la bitácora por área y periodo, membretado con la papelería de la casa
     * (`ClinicIdentity`, la única fuente del membrete) y con las firmas al pie.
     *
     * Es un documento que SALE del sistema, así que deja rastro en la bitácora de auditoría
     * — mismo criterio que el registro de jornada del art. 132.
     */
    public function print(Request $request)
    {
        $filters = $request->validate([
            'area' => ['nullable', 'integer', 'exists:log_areas,id'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);

        $desde = isset($filters['from']) ? Carbon::parse($filters['from']) : Carbon::now()->startOfMonth();
        $hasta = isset($filters['to']) ? Carbon::parse($filters['to']) : Carbon::now()->endOfMonth();

        $area = ! empty($filters['area']) ? LogArea::find((int) $filters['area']) : null;

        $query = LogEntry::with(['area', 'responsibleUser', 'author', 'reviewer', 'notes.author', 'signatures', 'attachments']);
        if ($area) {
            $query->where('log_area_id', $area->id);
        }
        // whereDate en LOS DOS extremos: `logged_at` es DATETIME y un `<=` contra la fecha
        // pelada se comería el último día completo del periodo.
        $query->whereDate('logged_at', '>=', $desde->toDateString())
            ->whereDate('logged_at', '<=', $hasta->toDateString());

        $entries = $query->orderBy('logged_at')->orderBy('id')->get();

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'LOGBOOK_PRINT',
            'description' => 'Impresión de bitácoras ('.($area?->name ?? 'todas las áreas').') del '
                .$desde->toDateString().' al '.$hasta->toDateString().' ('.$entries->count().' registros)',
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return view('print.logbook.area-log', [
            'area' => $area,
            'entries' => $entries,
            // Fechas ya formateadas EN EL SERVIDOR: la vista no reinterpreta zonas.
            'desde' => $desde->format('d/m/Y'),
            'hasta' => $hasta->format('d/m/Y'),
        ]);
    }

    // ── Adjuntos ─────────────────────────────────────────────────────────────

    /** Agrega adjuntos a una bitácora existente. */
    public function storeAttachment(Request $request, LogEntry $logEntry)
    {
        $request->validate([
            'files' => ['required', 'array', 'max:10'],
            'files.*' => self::ATTACH_RULES,
        ]);

        $this->authorizeArea($request, (int) $logEntry->log_area_id);

        foreach ((array) $request->file('files', []) as $file) {
            $this->attach($logEntry, $file);
        }

        return back()->with('success', 'Adjunto cargado.');
    }

    /**
     * Descarga. Pasa por el controlador y NO por disco público: una bitácora de recuperación
     * puede traer la hoja del turno con nombres de pacientes, y `public/` no pregunta quién eres.
     * Para leer basta con alcanzar la pantalla — el ámbito acota escribir, no consultar.
     */
    public function downloadAttachment(LogEntryAttachment $attachment)
    {
        $disk = Storage::disk($this->uploadsDisk());
        abort_unless($disk->exists($attachment->file_path), 404);

        return $disk->download($attachment->file_path, $attachment->original_name ?: 'adjunto');
    }

    public function destroyAttachment(Request $request, LogEntryAttachment $attachment)
    {
        $this->authorizeArea($request, (int) $attachment->entry->log_area_id);

        $this->authorizeOwnerOrChief($request, $attachment->entry);

        // Un adjunto de una bitácora FIRMADA es parte de lo que se firmó: no se retira.
        // Agregar más sí se puede (agregar nunca borra evidencia); quitar, no.
        abort_if(
            $attachment->entry->isSigned(),
            403,
            'La bitácora está firmada: sus adjuntos ya no se retiran.',
        );

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'LOGBOOK_ATTACHMENT_DELETED',
            'description' => 'Se retiró el adjunto «'.($attachment->original_name ?: 'adjunto').'» de la bitácora #'.$attachment->log_entry_id.'.',
            'model_type' => LogEntry::class,
            'model_id' => $attachment->log_entry_id,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        Storage::disk($this->uploadsDisk())->delete($attachment->file_path);
        $attachment->delete();

        return back()->with('success', 'Adjunto eliminado.');
    }

    // ── Catálogo de áreas (lo que evita tener que tocar código) ───────────────

    public function storeArea(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80', Rule::unique('log_areas', 'name')],
            'description' => ['nullable', 'string', 'max:255'],
            'sort' => ['nullable', 'integer', 'min:0', 'max:9999'],
        ]);

        // Un área capturada A MANO nace CONFIRMADA: la escribió una persona de la clínica,
        // no la supuso el seeder. `provisional` marca suposiciones, no antigüedad.
        LogArea::create([
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'sort' => $data['sort'] ?? ((int) LogArea::max('sort') + 10),
            'active' => true,
            'provisional' => false,
        ]);

        return back()->with('success', 'Área de bitácora agregada.');
    }

    /** Renombrar, reordenar, activar/desactivar y — sobre todo — CONFIRMAR una provisional. */
    public function updateArea(Request $request, LogArea $logArea)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80', Rule::unique('log_areas', 'name')->ignore($logArea->id)],
            'description' => ['nullable', 'string', 'max:255'],
            'sort' => ['nullable', 'integer', 'min:0', 'max:9999'],
            'active' => ['nullable', 'boolean'],
            'provisional' => ['nullable', 'boolean'],
        ]);

        $logArea->update([
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'sort' => $data['sort'] ?? $logArea->sort,
            'active' => $request->boolean('active', $logArea->active),
            'provisional' => $request->boolean('provisional', $logArea->provisional),
        ]);

        return back()->with('success', 'Área actualizada.');
    }

    /**
     * Baja del área. Con bitácoras históricas NO se borra: se RETIRA (mismo criterio que el
     * resto de los catálogos). Borrarla se llevaría el histórico, que es justo lo que una
     * bitácora existe para conservar — y la FK `restrict` lo impediría con un error feo.
     */
    public function destroyArea(LogArea $logArea)
    {
        if ($logArea->entries()->exists()) {
            $logArea->update(['active' => false, 'retired_at' => now()]);

            return back()->with('success', 'El área tiene bitácoras registradas: se retiró en vez de borrarse (el histórico se conserva).');
        }

        $logArea->users()->detach();
        $logArea->delete();

        return back()->with('success', 'Área eliminada.');
    }

    /** Ámbito: qué personas cubren esta área («las demás enfermeras, las de su ámbito»). */
    public function saveAreaUsers(Request $request, LogArea $logArea)
    {
        $data = $request->validate([
            'user_ids' => ['present', 'array'],
            'user_ids.*' => ['integer', 'exists:users,id'],
        ]);

        $logArea->users()->sync($data['user_ids']);

        return back()->with('success', 'Ámbito del área actualizado.');
    }

    // ── Interno ──────────────────────────────────────────────────────────────

    /**
     * EL CANDADO. 403 si el usuario no puede escribir en esa área.
     *
     * Se llama en TODA escritura (alta, edición, borrado, adjuntos) y no en el render: una
     * pestaña oculta se alcanza escribiendo la URL, un `abort` no.
     */
    private function authorizeArea(Request $request, int $areaId): void
    {
        abort_unless(
            (bool) $request->user()?->canWriteLogArea($areaId),
            403,
            'No tiene esa área en su ámbito de bitácoras.',
        );
    }

    /**
     * Corregir o borrar lo que capturó OTRA persona (revisión 2026-11-25). El ámbito del área
     * dice dónde se escribe; no hace a nadie dueño de lo que escribieron los demás. Lo corrige
     * o lo borra quien lo capturó, la jefatura (que revisa y responde por todas las áreas) o
     * el administrador. Para lo ajeno, el resto agrega un complemento o una bitácora nueva.
     */
    private function authorizeOwnerOrChief(Request $request, LogEntry $entry): void
    {
        $user = $request->user();
        abort_unless(
            $user && ((int) $entry->created_by === (int) $user->id || $user->isLogBookChief() || $user->can('es-admin')),
            403,
            'Esta bitácora la capturó otra persona: la corrige quien la capturó o la jefatura.',
        );
    }

    /**
     * EL OTRO CANDADO: revisar y complementar son atribuciones de la JEFATURA de enfermería
     * (decisión 2 del responsable del producto). No se comprueba el ámbito del área a propósito: la jefatura,
     * por definición, cubre todas — la capacidad `scope.bitacoras_todas` ES la jefatura.
     */
    private function authorizeChief(Request $request): void
    {
        abort_unless(
            (bool) $request->user()?->isLogBookChief(),
            403,
            'Revisar y complementar bitácoras es de la jefatura de enfermería.',
        );
    }

    /** IDs de las áreas donde este usuario puede escribir (para la UI, no para autorizar). */
    private function writableAreaIds(?User $user): array
    {
        if (! $user) {
            return [];
        }
        if ($user->seesAllLogAreas()) {
            return LogArea::pluck('id')->map(fn ($id) => (int) $id)->values()->all();
        }

        return $user->logAreas()->pluck('log_areas.id')->map(fn ($id) => (int) $id)->values()->all();
    }

    private function attach(LogEntry $entry, $file): void
    {
        $entry->attachments()->create([
            'file_path' => $file->store('bitacoras', $this->uploadsDisk()),
            'original_name' => $file->getClientOriginalName(),
            'mime' => $file->getClientMimeType(),
            'size_bytes' => $file->getSize(),
            'uploaded_by' => Auth::id(),
        ]);
    }

    /** Fila con la fecha y la hora YA FORMATEADAS en el servidor (el cliente no reinterpreta zonas). */
    private function row(LogEntry $e): array
    {
        return [
            'id' => (int) $e->id,
            'log_area_id' => (int) $e->log_area_id,
            'area' => $e->area?->name ?? '—',
            'date' => $e->logged_at?->format('d/m/Y'),
            'time' => $e->logged_at?->format('H:i'),
            'logged_at' => $e->logged_at?->format('Y-m-d\TH:i'),
            'shift' => (string) ($e->shift ?? ''),
            'title' => (string) ($e->title ?? ''),
            'content' => (string) $e->content,
            'equipment_id' => $e->equipment_id ? (int) $e->equipment_id : null,
            'equipment' => $e->equipment?->name,
            'inspection' => $e->inspection,
            'responsible' => $e->responsibleLabel(),
            'responsible_user_id' => $e->responsible_user_id ? (int) $e->responsible_user_id : null,
            'responsible_name' => (string) ($e->responsible_name ?? ''),
            'author' => $e->author?->name ?? '—',
            // REVISIÓN de la jefatura. Estado adicional, NUNCA requisito: la bitácora sirve
            // igual sin revisar (decisión 2 del responsable del producto).
            'reviewed' => $e->reviewed_at !== null,
            'reviewed_at' => $e->reviewed_at?->format('d/m/Y H:i'),
            'reviewer' => $e->reviewer?->name,
            // COMPLEMENTOS: lo agregado sin borrar lo del capturista, con su autor y su hora.
            'notes' => $e->notes->map(fn (LogEntryNote $n) => [
                'id' => (int) $n->id,
                'kind' => (string) $n->kind,
                'body' => (string) $n->body,
                'author' => $n->authorLabel(),
                'at' => $n->created_at?->format('d/m/Y H:i'),
            ])->values(),
            // FIRMAS. `current` es lo que delata que la bitácora cambió después de firmada.
            'signatures' => $e->signatures->map(fn (LogEntrySignature $s) => [
                'id' => (int) $s->id,
                'role' => (string) $s->role,
                'role_label' => $s->roleLabel(),
                'signer' => (string) $s->signer_name,
                'at' => $s->signed_at?->format('d/m/Y H:i'),
                'hash' => $s->shortHash(),
                'current' => $s->isCurrent($e),
            ])->values(),
            'signed' => $e->signatures->isNotEmpty(),
            'attachments' => $e->attachments->map(fn (LogEntryAttachment $a) => [
                'id' => (int) $a->id,
                'name' => $a->original_name ?: 'adjunto',
                'mime' => (string) ($a->mime ?? ''),
                'size_kb' => (int) round(((int) $a->size_bytes) / 1024),
            ])->values(),
        ];
    }

    /** Disco privado de subidas (el mismo que usan los PDF/XML de facturación). */
    private function uploadsDisk(): string
    {
        return (string) config('filesystems.uploads_disk', 'local');
    }
}
