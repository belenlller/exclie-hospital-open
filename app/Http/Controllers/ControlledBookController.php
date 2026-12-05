<?php

namespace App\Http\Controllers;

use App\Enums\CofeprisFraction;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\ControlledSubstanceEntry;
use App\Models\Material;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

/**
 * LIBRO DE CONTROL de estupefacientes y psicotrópicos (COFEPRIS) — consulta e IMPRESO.
 *
 * decisión de producto del 29-ago-2026. El libro es el documento que una revisión pide para
 * las fracciones I, II y III del art. 226 de la Ley General de Salud: renglones consecutivos
 * por medicamento y periodo, cada uno con su saldo, y los totales del periodo al pie.
 *
 * ── EL LIBRO NO SE ESCRIBE DESDE AQUÍ ────────────────────────────────────────────────────
 * Este controlador SOLO lee e imprime. Los asientos los crea `ControlledSubstanceBookService`
 * desde donde ocurren los hechos: al finalizar una receta y al mover el almacén. No existe
 * ruta de alta, edición ni borrado de asientos, y es a propósito — un libro de control que se
 * puede editar a mano no prueba nada, y la primera pregunta de una revisión es justamente si
 * alguien pudo corregirlo después.
 *
 * ── CADA IMPRESIÓN DEJA BITÁCORA ─────────────────────────────────────────────────────────
 * Mismo criterio que el registro de jornada del art. 132 LFT que ya está implementado: es un
 * documento que SALE del sistema con nombres de pacientes y medicamentos controlados. Quién
 * lo imprimió, cuándo y de qué periodo queda en `audit_log`.
 *
 * ── PERMISO ──────────────────────────────────────────────────────────────────────────────
 * `gestionar-inventario` (el gate del almacén/farmacia, que es quien lleva el libro) más la
 * vista propia `menu.libro_controlados`, que es la que un perfil puede conceder o quitar sin
 * tocar código. No estrena gate: quien lleva el libro es quien lleva el almacén.
 */
class ControlledBookController extends Controller
{
    /** Tope duro del periodo consultable. Un rango abierto trae el histórico completo. */
    private const MAX_DIAS = 366;

    /** Pantalla del libro: filtros, renglones con saldo corriente y totales del periodo. */
    public function index(Request $request): Response
    {
        [$desde, $hasta, $filtros] = $this->periodoYFiltros($request);
        $user = Auth::user();
        $branchId = $user?->scopedBranch($filtros['branch_id']);

        $asientos = $this->asientos($desde, $hasta, $filtros, $branchId);

        // Revisión 2026-11-25 (I4): el libro lleva NOMBRES de pacientes con psicotrópicos y
        // estupefacientes. Imprimirlo ya dejaba rastro; consultarlo en pantalla, no.
        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'CONTROLLED_BOOK_VIEWED',
            'description' => 'Consulta del libro de control de medicamentos controlados '
                .$desde->toDateString().' a '.$hasta->toDateString()
                .($filtros['material_id'] ? ' · material #'.$filtros['material_id'] : '')
                .($filtros['fraction'] ? ' · fracción '.$filtros['fraction'] : '')
                .' · '.$asientos->count().' renglón(es)',
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return Inertia::render('ControlledBook', [
            'entries' => $asientos->map(fn (ControlledSubstanceEntry $e) => $this->row($e))->values(),
            'totals' => $this->totales($asientos),
            'filters' => [
                'desde' => $desde->toDateString(),
                'hasta' => $hasta->toDateString(),
                'material_id' => $filtros['material_id'],
                'fraction' => $filtros['fraction'],
                'branch_id' => $branchId,
            ],
            // Solo los productos que EXIGEN libro: ofrecer el catálogo entero invitaría a
            // buscar en el libro cosas que por definición no están.
            'materials' => Material::whereIn('cofepris_fraction', [1, 2, 3])
                ->orderBy('name')
                ->get(['id', 'name', 'presentation', 'cofepris_fraction'])
                ->map(fn (Material $m) => [
                    'id' => (int) $m->id,
                    'name' => $m->name,
                    'presentation' => (string) ($m->presentation ?? ''),
                    'fraction' => (int) $m->cofepris_fraction,
                    'fraction_label' => $m->fraction()?->label() ?? '—',
                ])->values(),
            'fractions' => array_values(array_filter(
                CofeprisFraction::catalog(),
                fn (array $f) => $f['control_book'],
            )),
            'branches' => $this->branchesVisibles($user),
            'branchLocked' => ! (bool) $user?->seesAllBranches(),
            'notice' => 'El libro se alimenta solo: cada receta finalizada con medicamento de fracción I–III y cada '
                .'movimiento de almacén de esos productos deja su asiento. Aquí no se capturan ni se corrigen renglones.',
        ]);
    }

    /**
     * IMPRESO del libro por periodo y por medicamento (o por fracción), con el membrete de la
     * casa (`ClinicIdentity`), renglones consecutivos, saldo corriente y totales del periodo.
     *
     * Se imprime por el diálogo del navegador, misma papelería que el resto (print.layout).
     */
    public function print(Request $request)
    {
        [$desde, $hasta, $filtros] = $this->periodoYFiltros($request);
        $user = Auth::user();
        $branchId = $user?->scopedBranch($filtros['branch_id']);

        $asientos = $this->asientos($desde, $hasta, $filtros, $branchId);

        // El impreso agrupa POR MEDICAMENTO: así es como se lleva un libro de control en
        // papel (una sección por sustancia) y así es como se revisa.
        $bloques = $asientos->groupBy('material_id')->map(function ($grupo) {
            $primero = $grupo->first();

            return [
                'material' => $primero->material_name,
                'presentation' => $primero->presentation,
                'fraction' => $primero->fraction()?->label() ?? '—',
                'rows' => $grupo->values(),
                'totales' => $this->totales($grupo),
            ];
        })->values();

        $material = $filtros['material_id'] ? Material::find($filtros['material_id']) : null;

        // Cada impresión deja rastro: es un documento que SALE del sistema (mismo criterio
        // que el registro de jornada del art. 132 LFT).
        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'CONTROLLED_BOOK_PRINTED',
            'description' => 'Libro de control de medicamentos controlados '
                .$desde->toDateString().' a '.$hasta->toDateString()
                .($material ? ' · '.$material->name : '')
                .($filtros['fraction'] ? ' · fracción '.$filtros['fraction'] : ''),
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return view('print.controlled-book', [
            'bloques' => $bloques,
            'desde' => $desde->toDateString(),
            'hasta' => $hasta->toDateString(),
            'branch' => $branchId ? Branch::find($branchId) : null,
            'material' => $material,
            'fraction' => $filtros['fraction'],
            'totales' => $this->totales($asientos),
            // Deliberadamente NO se llama `isBlank`: esa bandera del layout imprime el aviso
            // de «formato en blanco para llenar a mano y digitalizar al expediente», que no
            // tiene sentido en un libro de control — aquí un periodo vacío es un periodo sin
            // movimientos, no un formato pendiente de llenar.
            'sinMovimientos' => $asientos->isEmpty(),
            // Hora de generación formateada EN SERVIDOR, en la zona de la aplicación.
            'generado' => Carbon::now()->format('Y-m-d H:i'),
        ]);
    }

    // ── Interno ──────────────────────────────────────────────────────────────

    /**
     * Periodo y filtros validados. El periodo por default es el mes en curso, que es como se
     * cierra un libro de control.
     *
     * @return array{0: Carbon, 1: Carbon, 2: array{material_id: ?int, fraction: ?int, branch_id: ?int}}
     */
    private function periodoYFiltros(Request $request): array
    {
        $data = $request->validate([
            'desde' => ['nullable', 'date'],
            'hasta' => ['nullable', 'date'],
            'material_id' => ['nullable', 'integer', 'exists:materials,id'],
            // Solo I, II y III: las demás fracciones no tienen libro que consultar.
            'fraction' => ['nullable', 'integer', 'in:1,2,3'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
        ]);

        $desde = Carbon::parse($data['desde'] ?? now()->startOfMonth()->toDateString())->startOfDay();
        $hasta = Carbon::parse($data['hasta'] ?? now()->toDateString())->startOfDay();

        abort_if($hasta->lt($desde) || $desde->diffInDays($hasta) > self::MAX_DIAS, 422,
            'Periodo inválido (máximo un año por consulta).');

        return [$desde, $hasta, [
            'material_id' => isset($data['material_id']) ? (int) $data['material_id'] : null,
            'fraction' => isset($data['fraction']) ? (int) $data['fraction'] : null,
            'branch_id' => isset($data['branch_id']) ? (int) $data['branch_id'] : null,
        ]];
    }

    /**
     * Los asientos del periodo, en ORDEN CONSECUTIVO (fecha y luego id).
     *
     * `whereDate` en LOS DOS extremos: `occurred_at` es DATETIME y un `<=` contra la fecha
     * pelada se comería el último día completo — el renglón de las 14:00 del día de cierre
     * desaparecería del libro.
     *
     * @param  array{material_id: ?int, fraction: ?int, branch_id: ?int}  $filtros
     * @return \Illuminate\Database\Eloquent\Collection<int, ControlledSubstanceEntry>
     */
    private function asientos(Carbon $desde, Carbon $hasta, array $filtros, ?int $branchId)
    {
        return ControlledSubstanceEntry::controlled()
            ->whereDate('occurred_at', '>=', $desde->toDateString())
            ->whereDate('occurred_at', '<=', $hasta->toDateString())
            ->when($filtros['material_id'], fn ($q, $id) => $q->where('material_id', $id))
            ->when($filtros['fraction'], fn ($q, $f) => $q->where('cofepris_fraction', $f))
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
            ->orderBy('material_id')
            ->orderBy('occurred_at')
            ->orderBy('id')
            ->get();
    }

    /**
     * Totales del periodo. Se separan las tres columnas porque significan cosas distintas:
     * PRESCRITO no descuenta existencia (la receta puede surtirse en otra farmacia, o no
     * surtirse), SALIDAS sí, y ENTRADAS son devoluciones o correcciones a la baja del
     * consumo. Sumarlas juntas produciría un total que no cuadra con ningún almacén.
     *
     * @param  \Illuminate\Support\Collection<int, ControlledSubstanceEntry>  $asientos
     * @return array<string, float|int>
     */
    private function totales($asientos): array
    {
        $por = fn (string $mov) => round((float) $asientos
            ->where('movement', $mov)->sum(fn ($e) => (float) $e->quantity), 2);

        return [
            'prescrito' => $por(ControlledSubstanceEntry::MOV_PRESCRIPCION),
            'salidas' => $por(ControlledSubstanceEntry::MOV_SALIDA),
            'entradas' => $por(ControlledSubstanceEntry::MOV_ENTRADA),
            'asientos' => $asientos->count(),
            // El saldo con el que cierra el periodo: el del ÚLTIMO renglón, que es el que el
            // almacén dejó escrito. No se recalcula sumando: si se recalculara, el libro
            // tendría su propia aritmética y podría contradecir al inventario.
            'saldo_final' => $asientos->isEmpty() ? null : round((float) $asientos->last()->balance_after, 2),
        ];
    }

    /** Fila con fecha y hora YA FORMATEADAS en el servidor (el cliente no reinterpreta zonas). */
    private function row(ControlledSubstanceEntry $e): array
    {
        return [
            'id' => (int) $e->id,
            'date' => $e->occurred_at?->format('d/m/Y'),
            'time' => $e->occurred_at?->format('H:i'),
            'material' => $e->material_name,
            'presentation' => (string) ($e->presentation ?? ''),
            'fraction' => (int) $e->cofepris_fraction,
            'fraction_label' => $e->fraction()?->label() ?? '—',
            'movement' => $e->movement,
            'movement_label' => $e->movementLabel(),
            'quantity' => (float) $e->quantity,
            'balance_after' => (float) $e->balance_after,
            'patient' => (string) ($e->patient_name ?? '—'),
            'doctor' => (string) ($e->prescriber_name ?? '—'),
            'license' => (string) ($e->prescriber_license ?? ''),
            'folio' => (string) ($e->folio ?? ''),
            'lot_number' => (string) ($e->lot_number ?? ''),
            'branch_id' => $e->branch_id ? (int) $e->branch_id : null,
        ];
    }

    private function branchesVisibles(?User $user)
    {
        if (! $user) {
            return collect();
        }

        return $user->seesAllBranches()
            ? Branch::where('active', true)->orderBy('name')->get(['id', 'name'])
            : Branch::whereKey($user->branch_id)->get(['id', 'name']);
    }
}
