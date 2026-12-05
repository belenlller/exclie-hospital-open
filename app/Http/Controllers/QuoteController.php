<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\PriceList;
use App\Models\Quote;
use App\Models\StudyType;
use App\Models\Surgery;
use App\Models\User;
use App\Services\SuppliesCostService;
use App\Support\Iva;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * Cotizaciones por conceptos: insumos + medicamentos + cargos hospitalarios + honorarios
 * médicos + honorarios de anestesiología, IVA por concepto al final. Documento comercial NO
 * vinculante, previo al cobro.
 *
 * Reglas que no se negocian:
 *  1. **Insumos, medicamentos y cargos hospitalarios los calcula el servidor** (`conceptos()`).
 *     El formulario no manda esos montos y, si los manda, se ignoran.
 *     F2 (16-oct-2026): se cotizan a PRECIO AL PACIENTE — `Material::patientPricePerUse()` ×
 *     cantidad de la receta, separando medicamentos (categoría `is_medication`) — más la
 *     plantilla de cargos hospitalarios del servicio. Antes el renglón de insumos era el COSTO
 *     por uso: eso es lo que le cuesta a la clínica, no lo que paga la paciente. El costo por
 *     uso se sigue guardando en `supplies_cost` para costeo y margen interno.
 *  2. **Los honorarios son del médico**: arrancan del sugerido del servicio y se ajustan aquí,
 *     sin tocar el catálogo.
 *  3. **Anestesiología siempre se guarda y se imprime**, aunque valga cero.
 *  4. 🔴 **La comisión se SUMA al renglón de insumos al mostrar, nunca al guardar**, y solo la
 *     ve administración (`es-admin`): para el resto la llave NO viaja en la respuesta y, si la
 *     mandan, el servidor la descarta.
 *  5. Subtotal/IVA/total se recalculan SIEMPRE aquí, con el IVA POR CONCEPTO de
 *     `App\Support\Iva` (medicamentos 0 %, cargos con su tasa, honorarios e insumos según
 *     configuración). La base e IVA por tasa se guardan en `tax_breakdown`. La comisión va a la
 *     tasa de insumos porque se muestra dentro de ese renglón.
 */
class QuoteController extends Controller
{
    /** Tope de un monto: cabe en decimal(12,2) con holgura para subtotal + IVA. */
    private const MAX_MONTO = 99999999.99;

    public function index(Request $request)
    {
        $veComisiones = $request->user()->can('es-admin');
        $buscar = trim((string) $request->query('q', ''));

        $quotes = $this->alcance(Quote::query(), $request)
            ->with(['creator:id,name', 'studyType:id,name', 'surgery:id,scheduled_start', 'commissionUser:id,name', 'patient:id,first_name,paternal_last_name,maternal_last_name'])
            ->withCount('items')
            ->when($buscar !== '', fn ($q) => $q->where(function ($w) use ($buscar) {
                $w->where('client_name', 'like', "%{$buscar}%");
                if (ctype_digit($buscar)) {
                    $w->orWhere('id', (int) $buscar);
                }
            }))
            ->latest('id')
            ->limit(200)
            ->get()
            ->map(fn (Quote $q) => [
                'id' => $q->id,
                'client_name' => $q->client_name,
                'patient_id' => $q->patient_id,
                'patient_name' => $q->patient?->full_name,
                'study_type' => $q->studyType?->name,
                'formato_anterior' => $q->esFormatoAnterior(),
                'items_count' => $q->items_count,
                // El estatus que se pinta es el EFECTIVO; el guardado viaja aparte para que el
                // selector muestre lo que hay en la base.
                'status' => $q->estatusEfectivo(),
                'status_guardado' => $q->status,
                'status_label' => Quote::STATUSES[$q->estatusEfectivo()] ?? $q->status,
                'transiciones' => array_values(array_filter(
                    Quote::TRANSITIONS[$q->status] ?? [],
                    fn ($s) => $q->puedePasarA($s),
                )),
                'vencida' => $q->estaVencida(),
                'editable' => $q->esEditable(),
                'valid_until' => $q->valid_until?->toDateString(),
                'created_at' => $q->created_at?->toDateString(),
                'creator' => $q->creator?->name,
                // Lo que se muestra e imprime: material + comisión, un solo número.
                'supplies_total' => $q->insumosVisibles(),
                'medications_total' => (float) $q->medications_total,
                'hospital_charges_total' => (float) $q->hospital_charges_total,
                'doctor_fee' => (float) $q->doctor_fee,
                'anesthesia_fee' => (float) $q->anesthesia_fee,
                'study_type_id' => $q->study_type_id,
                'notes' => $q->notes,
                'subtotal' => (float) $q->subtotal,
                'tax' => (float) $q->tax,
                'total' => (float) $q->total,
                'surgery_id' => $q->surgery_id,
                'surgery_date' => $q->surgery?->scheduled_start?->format('d/m/Y H:i'),
                'pendiente_agendar' => $q->pendienteDeAgendar(),
                // Solo administración; para el resto la llave NO existe.
                ...($veComisiones ? [
                    'commission' => (float) $q->commission,
                    'supplies_only' => (float) $q->supplies_total,
                    // Costo por uso de la receta (margen interno); NULL en cotizaciones previas a F2.
                    'supplies_cost' => $q->supplies_cost !== null ? (float) $q->supplies_cost : null,
                    'commission_user_id' => $q->commission_user_id,
                    'commission_user' => $q->commissionUser?->name,
                ] : []),
            ]);

        return Inertia::render('Quotes', [
            'quotes' => $quotes,
            'services' => $this->servicios($veComisiones),
            'surgeries' => $this->cirugias($request),
            'statuses' => Quote::STATUSES,
            // Tasas para la VISTA PREVIA (el servidor recalcula al guardar).
            'iva' => ['insumos' => Iva::setting('iva_insumos'), 'honorarios' => Iva::honorarios()],
            'veComisiones' => $veComisiones,
            'empleados' => $veComisiones
                ? User::where('active', true)->orderBy('name')->get(['id', 'name'])
                : [],
            'filters' => ['q' => $buscar],
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validar($request);

        $quote = DB::transaction(function () use ($data, $request) {
            [$patientId, $clientName] = $this->cliente($data);

            $quote = new Quote([
                'branch_id' => $request->user()->branch_id,
                'patient_id' => $patientId,
                'client_name' => $clientName,
                'status' => 'borrador',
                'created_by' => Auth::id(),
            ]);
            $this->aplicarMontos($quote, $data, $request);
            $quote->save();

            return $quote;
        });

        $this->bitacora($request, 'QUOTE_CREATE', "Cotización #{$quote->id} para {$quote->client_name}: \${$quote->total}", $quote, null);

        $ligada = $quote->patient_id && empty($data['patient_id'])
            ? " Se ligó al expediente de {$quote->client_name} porque el nombre coincide con una paciente del padrón."
            : '';

        return back()->with('success', "Cotización #{$quote->id} creada.{$ligada}");
    }

    /** Corregir un BORRADOR. Lo enviado ya lo vio alguien: se rechaza y se hace otra. */
    public function update(Request $request, Quote $quote)
    {
        $this->autorizarAlcance($request, $quote);

        if (! $quote->esEditable() || $quote->esFormatoAnterior()) {
            throw ValidationException::withMessages(['status' => 'Solo se corrige una cotización en borrador.']);
        }

        $data = $this->validar($request);
        $antes = $quote->only(['client_name', 'patient_id', 'study_type_id', 'doctor_fee', 'anesthesia_fee', 'commission', 'total', 'valid_until']);

        DB::transaction(function () use ($quote, $data, $request) {
            [$patientId, $clientName] = $this->cliente($data);
            $quote->fill(['patient_id' => $patientId, 'client_name' => $clientName]);
            $this->aplicarMontos($quote, $data, $request);
            $quote->save();
        });

        $this->bitacora($request, 'QUOTE_UPDATE', "Cotización #{$quote->id} corregida: \${$quote->total}", $quote, $antes);

        return back()->with('success', "Cotización #{$quote->id} actualizada.");
    }

    public function updateStatus(Request $request, Quote $quote)
    {
        $this->autorizarAlcance($request, $quote);

        $data = $request->validate([
            'status' => ['required', 'in:'.implode(',', Quote::STATUSES_EDITABLES)],
        ]);

        if ($data['status'] === $quote->status) {
            return back();
        }

        if (! $quote->puedePasarA($data['status'])) {
            $motivo = $data['status'] === 'aceptada' && $quote->estaVencida()
                ? 'La vigencia ya pasó: no se puede aceptar ese precio. Haz una cotización nueva.'
                : 'No se puede pasar de «'.Quote::STATUSES[$quote->status].'» a «'.Quote::STATUSES[$data['status']].'».';

            throw ValidationException::withMessages(['status' => $motivo]);
        }

        $antes = $quote->status;
        $quote->update(['status' => $data['status']]);

        $this->bitacora($request, 'QUOTE_STATUS', "Cotización #{$quote->id}: {$antes} → {$quote->status}", $quote, ['status' => $antes]);

        return back()->with('success', 'Estatus actualizado.');
    }

    /** Amarra la cotización a un evento de AgendaQX — o la suelta. */
    public function linkSurgery(Request $request, Quote $quote)
    {
        $this->autorizarAlcance($request, $quote);

        $data = $request->validate(['surgery_id' => 'nullable|integer|exists:surgeries,id']);
        $surgery = isset($data['surgery_id']) ? Surgery::find($data['surgery_id']) : null;

        // Revisión 2026-11-25 (B4): la cirugía también tiene que estar en el alcance de quien
        // liga. Antes se ligaba la cotización a la cirugía de OTRA unidad y, si la cotización
        // no tenía paciente, heredaba el expediente de aquella (y su nombre en el listado).
        if ($surgery && ! $request->user()->can('ver-todas-sucursales')
            && $surgery->branch_id !== null && (int) $surgery->branch_id !== (int) $request->user()->branch_id) {
            abort(403, 'Esa cirugía es de otra unidad.');
        }

        // La cirugía tiene que ser de la misma paciente: amarrar el presupuesto de una a la
        // cirugía de otra cruzaría dos expedientes.
        if ($surgery && $quote->patient_id && $surgery->patient_id && $surgery->patient_id !== $quote->patient_id) {
            throw ValidationException::withMessages(['surgery_id' => 'Esa cirugía es de otra paciente.']);
        }

        $antes = $quote->surgery_id;
        $quote->surgery_id = $surgery?->id;
        // Un prospecto que ya se agendó YA es paciente: la cotización se liga a su expediente.
        if ($surgery && ! $quote->patient_id && $surgery->patient_id) {
            $quote->patient_id = $surgery->patient_id;
        }
        $quote->save();

        $this->bitacora($request, 'QUOTE_LINK_SURGERY', $surgery
            ? "Cotización #{$quote->id} ligada a la cirugía #{$surgery->id}"
            : "Cotización #{$quote->id} desligada de su cirugía", $quote, ['surgery_id' => $antes]);

        return back()->with('success', 'Cotización actualizada.');
    }

    /** Solo se descarta un borrador, y no se borra: queda con `deleted_at` y en la bitácora. */
    public function destroy(Request $request, Quote $quote)
    {
        $this->autorizarAlcance($request, $quote);

        if (! $quote->esEditable()) {
            throw ValidationException::withMessages(['status' => 'Solo se elimina un borrador. Una cotización enviada o aceptada se marca como rechazada.']);
        }

        $this->bitacora($request, 'QUOTE_DELETE', "Cotización #{$quote->id} eliminada: {$quote->client_name}", $quote, null);
        $quote->delete();

        return back()->with('success', 'Cotización eliminada.');
    }

    /** Impresión membretada. Imprime lo GUARDADO, no recalcula. */
    public function print(Request $request, Quote $quote)
    {
        $this->autorizarAlcance($request, $quote);

        $quote->load(['items', 'studyType', 'surgery', 'creator:id,name', 'branch']);
        $this->bitacora($request, 'QUOTE_PRINT', "Cotización #{$quote->id} impresa", $quote, null);

        return view('print.quote', [
            'quote' => $quote,
            // Solo para cotizaciones anteriores a F2 (IVA único al 16 %).
            'iva_pct' => 16,
        ]);
    }

    // ── Internos ──────────────────────────────────────────────────────────────

    private function validar(Request $request): array
    {
        $monto = ['numeric', 'min:0', 'max:'.self::MAX_MONTO, 'decimal:0,2'];

        return $request->validate([
            'client_name' => 'required_without:patient_id|nullable|string|max:255',
            'patient_id' => 'nullable|integer|exists:patients,id',
            'study_type_id' => 'required|integer|exists:study_types,id',
            'valid_until' => 'nullable|date|after_or_equal:today',
            'doctor_fee' => ['required', ...$monto],
            'anesthesia_fee' => ['required', ...$monto],
            'notes' => 'nullable|string|max:1000',
            // `supplies_total` NO se valida porque NO se acepta: se calcula aquí.
            'commission' => ['nullable', ...$monto],
            'commission_user_id' => 'nullable|integer|exists:users,id',
        ], [
            'study_type_id.required' => 'Elige el procedimiento: de su receta salen los insumos.',
            'valid_until.after_or_equal' => 'La vigencia no puede ser una fecha pasada.',
            '*.decimal' => 'Máximo dos decimales.',
        ]);
    }

    /**
     * [patient_id, client_name]. Con paciente del padrón, el nombre es el del EXPEDIENTE: antes
     * se podía ligar a una paciente e imprimir a nombre de otra. Sin paciente, se intenta la
     * liga por nombre y el mensaje de éxito avisa que ocurrió.
     */
    private function cliente(array $data): array
    {
        if (! empty($data['patient_id'])) {
            $p = Patient::find($data['patient_id']);
            // Revisión de seguridad 2026-11-25: ligar e imprimir a nombre de un expediente pide
            // poder verlo (PatientPolicy), no solo conocer su número.
            abort_unless($p && \Illuminate\Support\Facades\Gate::allows('view', $p), 403, 'No tienes acceso a ese expediente.');

            return [$p->id, $p->full_name];
        }

        $nombre = trim(preg_replace('/\s+/', ' ', (string) $data['client_name']));

        return [self::pacienteQueCoincide($nombre), $nombre];
    }

    /** Montos: conceptos del servidor, honorarios del formulario, comisión solo de admin. */
    private function aplicarMontos(Quote $quote, array $data, Request $request): void
    {
        $studyType = StudyType::with(self::RELACIONES_CONCEPTOS)->findOrFail($data['study_type_id']);
        $c = $this->conceptos($studyType);

        $veComisiones = $request->user()->can('es-admin');
        $commission = $veComisiones ? round((float) ($data['commission'] ?? 0), 2) : (float) ($quote->commission ?? 0);
        $commissionUser = $veComisiones ? ($data['commission_user_id'] ?? null) : $quote->commission_user_id;

        $doctorFee = round((float) $data['doctor_fee'], 2);
        $anesthesiaFee = round((float) $data['anesthesia_fee'], 2);

        // Bases por tasa: las de la receta y la plantilla + comisión (tasa de insumos: se muestra
        // dentro de ese renglón) + honorarios.
        $bases = $c['bases'];
        foreach ([[Iva::setting('iva_insumos'), $commission], [Iva::honorarios(), $doctorFee + $anesthesiaFee]] as [$rate, $monto]) {
            $k = Iva::key($rate);
            $bases[$k] = ($bases[$k] ?? 0.0) + $monto;
        }
        $tot = Iva::totales($bases);

        // La comisión entra al subtotal —la paciente la paga— pero guardada aparte.
        $subtotal = round($c['supplies'] + $c['medications'] + $c['hospital'] + $commission + $doctorFee + $anesthesiaFee, 2);
        $tax = $tot['tax'];

        $quote->fill([
            'study_type_id' => $studyType->id,
            'valid_until' => $data['valid_until'] ?? null,
            'supplies_total' => $c['supplies'],
            'medications_total' => $c['medications'],
            'hospital_charges_total' => $c['hospital'],
            'supplies_cost' => $c['supplies_cost'],
            'tax_breakdown' => $tot['breakdown'],
            'doctor_fee' => $doctorFee,
            'anesthesia_fee' => $anesthesiaFee,
            'commission' => $commission,
            'commission_user_id' => $commissionUser,
            'subtotal' => $subtotal,
            'tax' => $tax,
            'total' => round($subtotal + $tax, 2),
            'notes' => $data['notes'] ?? null,
        ]);
    }

    /** Lo que `conceptos()` necesita cargado: receta con categoría y plantilla de cargos. */
    private const RELACIONES_CONCEPTOS = ['materials.category', 'hospitalCharges'];

    /**
     * F2 · Los conceptos que calcula el SERVIDOR para un servicio, a precio al paciente:
     *  · insumos     = Σ precio por uso × cantidad de la receta (no medicamentos),
     *  · medicamentos = lo mismo, de los productos de categoría medicamento,
     *  · cargos hospitalarios = Σ precio × cantidad de la plantilla (vigentes),
     * con sus bases sin IVA agrupadas por tasa (`App\Support\Iva`), y el costo por uso de la
     * receta para el margen interno.
     *
     * @return array{supplies: float, medications: float, hospital: float, supplies_cost: float, bases: array<string, float>}
     */
    private function conceptos(StudyType $studyType): array
    {
        $out = ['supplies' => 0.0, 'medications' => 0.0, 'hospital' => 0.0, 'bases' => []];
        $sumar = function (string $concepto, float $rate, float $monto) use (&$out) {
            $out[$concepto] += $monto;
            $k = Iva::key($rate);
            $out['bases'][$k] = ($out['bases'][$k] ?? 0.0) + $monto;
        };

        foreach ($studyType->materials as $m) {
            $monto = round((float) ($m->pivot->quantity ?? 1) * $m->patientPricePerUse(), 2);
            $sumar($m->isMedication() ? 'medications' : 'supplies', Iva::forMaterial($m), $monto);
        }
        foreach ($studyType->hospitalCharges as $hc) {
            if (! $hc->active || $hc->retired_at !== null) {
                continue;
            }
            $sumar('hospital', Iva::forHospitalCharge($hc), round((float) $hc->pivot->quantity * (float) $hc->price, 2));
        }

        foreach (['supplies', 'medications', 'hospital'] as $k) {
            $out[$k] = round($out[$k], 2);
        }
        $out['supplies_cost'] = app(SuppliesCostService::class)->forRecipe($studyType->materials);

        return $out;
    }

    /** Servicios activos con sus conceptos ya calculados (vista previa; el servidor recalcula). */
    private function servicios(bool $veComisiones)
    {
        $publico = Payer::where('name', 'Público en General')->value('id');

        $tipos = StudyType::where('active', true)
            ->with(self::RELACIONES_CONCEPTOS)
            ->orderBy('name')
            ->get();

        $precios = $publico
            ? PriceList::where('payer_id', $publico)->whereIn('study_type_id', $tipos->pluck('id'))->pluck('price', 'study_type_id')
            : collect();

        return $tipos->map(fn (StudyType $s) => [
            'id' => $s->id,
            'name' => $s->name,
            ...(function () use ($s) {
                $c = $this->conceptos($s);

                return [
                    'supplies_total' => $c['supplies'],
                    'medications_total' => $c['medications'],
                    'hospital_charges_total' => $c['hospital'],
                    // Bases sin IVA por tasa de los conceptos fijos (vista previa del IVA).
                    'bases' => $c['bases'],
                ];
            })(),
            'recipe_count' => $s->materials->count(),
            // Referencia: el precio de lista del tarifario (Público en General, s/IVA).
            'list_price' => (float) ($precios[$s->id] ?? 0),
            'suggested_doctor_fee' => (float) $s->suggested_doctor_fee,
            'suggested_anesthesia_fee' => (float) $s->suggested_anesthesia_fee,
            ...($veComisiones ? ['suggested_commission' => (float) $s->suggested_commission] : []),
        ])->values();
    }

    /** Cirugías recientes y próximas a las que se puede amarrar una cotización. */
    private function cirugias(Request $request)
    {
        $q = Surgery::with('patient:id,first_name,paternal_last_name,maternal_last_name')
            ->whereDate('scheduled_start', '>=', now()->subMonths(3))
            ->orderByDesc('scheduled_start')
            ->limit(200);

        if (! $request->user()->can('ver-todas-sucursales')) {
            $q->where('branch_id', $request->user()->branch_id);
        }

        return $q->get()->map(fn (Surgery $s) => [
            'id' => $s->id,
            'patient_id' => $s->patient_id,
            'label' => trim(($s->patient?->full_name ?? 'Sin paciente')
                .' · '.$s->scheduled_start?->format('d/m/Y H:i')
                .($s->procedure_planned ? ' · '.$s->procedure_planned : '')),
        ]);
    }

    /** Cada unidad ve sus cotizaciones; el consolidado es de quien puede ver todas. */
    private function alcance(Builder $q, Request $request): Builder
    {
        if ($request->user()->can('ver-todas-sucursales')) {
            return $q;
        }

        $branch = $request->user()->branch_id;

        return $branch === null ? $q->whereNull('branch_id') : $q->where('branch_id', $branch);
    }

    private function autorizarAlcance(Request $request, Quote $quote): void
    {
        if ($request->user()->can('ver-todas-sucursales')) {
            return;
        }

        abort_if($quote->branch_id !== null && $quote->branch_id !== $request->user()->branch_id, 403);
    }

    private function bitacora(Request $request, string $action, string $description, Quote $quote, ?array $antes): void
    {
        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => $action,
            'description' => $description,
            'patient_id' => $quote->patient_id,
            'model_type' => Quote::class,
            'model_id' => $quote->id,
            'old_values' => $antes,
            'new_values' => $action === 'QUOTE_PRINT' ? null : $quote->only(['status', 'client_name', 'patient_id', 'study_type_id', 'surgery_id', 'total']),
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
    }

    /**
     * La paciente del padrón cuyo nombre completo coincide con el texto escrito — y sólo si es
     * UNA. Con dos coincidencias no se liga: adivinar de cuál se trata es peor que no ligar.
     *
     * Se filtra en SQL por el nombre de pila y los apellidos (antes se cargaba todo el modelo Patient,
     * el padrón entero con PHI, en cada alta) y se compara el nombre completo ya normalizado.
     */
    private static function pacienteQueCoincide(string $nombre): ?int
    {
        $buscado = mb_strtolower($nombre);
        if ($buscado === '') {
            return null;
        }

        $partes = array_values(array_filter(explode(' ', $buscado)));
        // Revisión de seguridad 2026-11-25: solo entre los pacientes que quien cotiza alcanza. Antes
        // el aviso «se ligó a la paciente…» decía si un nombre cualquiera estaba en el padrón de
        // todo el hospital.
        $usuario = auth()->user();
        $candidatos = ($usuario ? \App\Policies\PatientPolicy::constrain(Patient::query(), $usuario) : Patient::query()->whereRaw('1 = 0'))
            // Apellido o nombre de pila entre las palabras escritas (un nombre compuesto como
            // «María José» sigue entrando por el apellido).
            ->where(fn ($w) => $w->whereIn(DB::raw('LOWER(paternal_last_name)'), $partes)
                ->orWhereIn(DB::raw('LOWER(first_name)'), $partes))
            ->limit(200)
            ->get(['id', 'first_name', 'paternal_last_name', 'maternal_last_name']);

        $coincidencias = $candidatos->filter(fn ($p) => mb_strtolower(preg_replace('/\s+/', ' ', trim((string) $p->full_name))) === $buscado);

        return $coincidencias->count() === 1 ? $coincidencias->first()->id : null;
    }
}
