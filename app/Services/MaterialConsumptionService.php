<?php

namespace App\Services;

use App\Exceptions\InsufficientStockException;
use App\Models\ControlledSubstanceEntry;
use App\Models\Material;
use App\Models\MaterialEntry;
use App\Models\MaterialStock;
use App\Models\Study;
use App\Models\StudyMaterialConsumption;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Consumo de insumos de un procedimiento: la ÚNICA puerta por la que se registra.
 *
 * Registrar el consumo son CUATRO cosas que van juntas o no van:
 *   1. la línea en `study_material_consumptions` (qué se usó y cuánto),
 *   2. la baja en `material_stock` de la UNIDAD DEL ESTUDIO,
 *   3. el movimiento en `material_entries` (cantidad negativa) para la bitácora,
 *   4. la baja FEFO en `material_lots` (si el producto se controla por lote).
 *
 * En la clínica las tres primeras estaban escritas DENTRO de
 * `ProcedureClinicalController::syncMaterials` y la cuarta no existía: los lotes
 * jamás se descontaban. Además, cualquier otro camino que creara consumos —un
 * seeder, por ejemplo— dejaba el inventario mintiendo: el expediente decía que
 * se gastaron 6 pares de guantes y Inventarios seguía con los de antes. La
 * mecánica vive aquí para que no vuelva a pasar.
 *
 * ── La política de existencia insuficiente (2026-08-29) ──────────────────────
 *
 * Antes, la baja se escribía `max(0, cantidad − delta)`: cumplía «el almacén
 * nunca queda negativo» pero NO recordaba haber recortado, y como las
 * correcciones se calculan por delta contra lo registrado, INFLABA existencias:
 *
 *   stock 5 · se captura consumo de 8 → sale 5 (3 recortadas en silencio)
 *   se quita la línea               → devuelve 8  ← el almacén queda con 8
 *
 * Se sustituye por dos reglas que se sostienen entre sí:
 *
 *   A. RECHAZO en el camino interactivo. `sync()` valida TODOS los renglones
 *      ANTES de escribir nada; si alguno excede lo disponible, lanza
 *      `InsufficientStockException` y no se toca ni una fila. El estudio no
 *      queda a medias porque el fallo ocurre antes de la primera escritura, y
 *      el mensaje dice qué falta y cuánto hay. Es lo correcto además por otra
 *      razón: consumir 8 de un producto del que solo hay 5 registradas casi
 *      siempre significa que falta capturar una entrada, no que existan piezas
 *      fantasma. Ocultarlo con un recorte destruye la señal.
 *
 *   B. MEMORIA de lo aplicado. `study_material_consumptions.applied_quantity`
 *      guarda cuánto se movió de verdad, y los deltas se calculan contra ESA
 *      columna. Así una corrección devuelve exactamente lo que salió —jamás una
 *      pieza más— aun para líneas que se aplicaron parcialmente por la vía de
 *      reparación, que es la única que sigue admitiendo recorte (ver
 *      `backfillMissingMovements()`: ahí el consumo YA ocurrió y está en el
 *      expediente; rechazarlo no desharía nada, solo dejaría el inventario sin
 *      reparar).
 *
 * La bitácora de auditoría (`audit_log`) NO se escribe aquí: necesita IP y user
 * agent de la petición y es responsabilidad de quien atiende al usuario. Por eso
 * `sync()` DEVUELVE los productos caducados que se consumieron, para que el
 * controlador los registre con su contexto.
 */
class MaterialConsumptionService
{
    /** Por debajo de esto no hay movimiento que valga: es ruido de coma flotante. */
    private const EPSILON = 0.001;

    public function __construct(
        private readonly MaterialLotService $lotes,
        private readonly ControlledSubstanceBookService $libro,
    ) {}

    /**
     * Deja el consumo del estudio EXACTAMENTE como dice `$items`, moviendo el
     * stock por el DELTA contra lo que se aplicó de verdad. Corregir de 20 a 15
     * devuelve 5 piezas al almacén; quitar la línea devuelve las 20.
     *
     * @param  array<int, array{material_id: int|string, quantity: float|string}>  $items
     * @return array{movidos: int, caducados: array<int, array{name: string, expiry: string}>}
     *
     * @throws InsufficientStockException si algún renglón excede la existencia
     */
    public function sync(Study $study, array $items, ?int $userId = null): array
    {
        $existing = StudyMaterialConsumption::where('study_id', $study->id)->get()->keyBy('material_id');
        $incoming = collect($items)->keyBy('material_id');

        $materialIds = $existing->keys()->merge($incoming->keys())->unique();

        // ── 1. El plan completo, ANTES de escribir nada ──────────────────
        // El delta se mide contra lo APLICADO, no contra lo registrado: si una
        // línea vieja movió menos de lo que dice (reparación parcial), la
        // corrección tiene que devolver lo que se movió, no lo que se anotó.
        $plan = [];
        foreach ($materialIds as $materialId) {
            $linea = $existing[$materialId] ?? null;
            $aplicadoPrevio = $linea?->appliedQuantity() ?? 0.0;
            $despues = (float) ($incoming[$materialId]['quantity'] ?? 0);

            $plan[(int) $materialId] = [
                'aplicado_previo' => $aplicadoPrevio,
                'despues' => $despues,
                'delta' => $despues - $aplicadoPrevio, // positivo = sale del almacén
            ];
        }

        // ── 2. Rechazo TODO-O-NADA si no alcanza la existencia ───────────
        $this->assertHayExistencia($study, $plan);

        // ── 3. Aplicar ───────────────────────────────────────────────────
        $movidos = 0;
        $caducados = [];

        foreach ($plan as $materialId => $p) {
            $aplicadoAhora = $this->moverStock($study, $materialId, $p['delta']);
            if (abs($aplicadoAhora) > self::EPSILON) {
                $movidos++;
            }

            if ($p['despues'] <= 0) {
                $existing[$materialId]?->delete();
            } else {
                StudyMaterialConsumption::updateOrCreate(
                    ['study_id' => $study->id, 'material_id' => $materialId],
                    [
                        'quantity' => $p['despues'],
                        // Lo aplicado acumulado. Tras el rechazo del paso 2
                        // coincide con lo registrado; se guarda igual porque es
                        // el dato que hace exacta la corrección siguiente.
                        'applied_quantity' => round($p['aplicado_previo'] + $aplicadoAhora, 2),
                        'recorded_by' => $userId,
                    ],
                );
            }

            // Consumo de producto CADUCADO: se AVISA y queda en bitácora, pero NO
            // se bloquea. Frenar un procedimiento ya ocurrido por un dato mal
            // capturado es peor que el riesgo que evita; lo que no puede pasar es
            // que nadie se entere.
            if ($p['delta'] > 0 && abs($aplicadoAhora) > self::EPSILON) {
                $material = Material::find($materialId);
                if ($material?->isExpired()) {
                    $caducados[] = [
                        'name' => $material->name,
                        'expiry' => $material->expiry_date->format('d/m/Y'),
                    ];
                }
            }
        }

        return ['movidos' => $movidos, 'caducados' => $caducados];
    }

    /**
     * Repara consumos que se registraron SIN mover el inventario.
     *
     * Los seeders de demostración creaban las líneas de consumo a mano,
     * saltándose la baja de stock y la bitácora. Como `sync()` trabaja por delta,
     * volver a guardar desde la pantalla no arreglaba nada: lo registrado y lo
     * enviado eran iguales, el delta daba cero y no pasaba nada — que es justo lo
     * que se ve al pulsar «Guardar» sin que el inventario se mueva.
     *
     * Idempotente y auditable, que en un sistema con datos reales no es un lujo:
     * solo actúa sobre los materiales del estudio que NO tienen ya su movimiento
     * en `material_entries`, así que correrlo dos veces no descuenta dos veces, y
     * cada reparación deja su renglón negativo en la bitácora de movimientos con
     * el número de procedimiento que la explica.
     *
     * Aquí SÍ se aplica lo que alcance en vez de rechazar: el consumo ya ocurrió
     * y consta en el expediente; negarse no lo deshace, solo deja el inventario
     * sin reparar. Lo que no puede pasar —y era el defecto— es aplicar de menos
     * y no anotarlo: lo aplicado queda en `applied_quantity`, así que la
     * corrección posterior devuelve justo eso.
     *
     * @return int número de materiales a los que se les aplicó la baja pendiente
     */
    public function backfillMissingMovements(Study $study): int
    {
        $consumos = StudyMaterialConsumption::where('study_id', $study->id)->get();
        if ($consumos->isEmpty()) {
            return 0;
        }

        $yaMovidos = MaterialEntry::where('notes', $this->notaDe($study))->pluck('material_id')->all();
        $reparados = 0;

        foreach ($consumos as $consumo) {
            if (in_array($consumo->material_id, $yaMovidos, false)) {
                continue;
            }

            // Sin movimiento en la bitácora, lo aplicado por esta línea es CERO,
            // diga lo que diga la columna: `material_entries` es la evidencia.
            $aplicado = $this->moverStock(
                $study,
                (int) $consumo->material_id,
                (float) $consumo->quantity,
                permitirParcial: true,
            );

            $consumo->update(['applied_quantity' => round($aplicado, 2)]);

            if (abs($aplicado) > self::EPSILON) {
                $reparados++;
            }
        }

        return $reparados;
    }

    /**
     * Ningún renglón puede pedir más de lo que hay en la unidad del estudio.
     * Se comprueba TODO antes de tocar nada: así el rechazo no deja el estudio a
     * medias (media docena de insumos descontados y el resto no).
     *
     * @param  array<int, array{delta: float}>  $plan
     */
    private function assertHayExistencia(Study $study, array $plan): void
    {
        $faltantes = [];

        foreach ($plan as $materialId => $p) {
            if ($p['delta'] <= self::EPSILON) {
                continue; // devolución o sin cambio: nunca falta existencia
            }

            $disponible = (float) (MaterialStock::where('material_id', $materialId)
                ->where('branch_id', $study->branch_id)
                ->value('quantity') ?? 0);

            if ($p['delta'] > $disponible + self::EPSILON) {
                $faltantes[] = [
                    'material_id' => $materialId,
                    'name' => Material::find($materialId)?->name ?? "Material #{$materialId}",
                    'requested' => $p['delta'],
                    'available' => $disponible,
                ];
            }
        }

        if ($faltantes !== []) {
            throw new InsufficientStockException($faltantes);
        }
    }

    /**
     * Baja (delta positivo) o devolución (negativo) sobre el stock de la unidad
     * del estudio, con su movimiento en la bitácora y su ajuste FEFO por lote.
     *
     * DEVUELVE lo que realmente se aplicó. Ese valor es el corazón de la
     * corrección: el llamador lo guarda y la devolución futura se calcula contra
     * él. El clamp silencioso de antes devolvía un booleano y por eso podía
     * inflar el almacén sin que nadie lo notara.
     *
     * @param  bool  $permitirParcial  solo la reparación lo usa; el camino
     *                                 interactivo ya validó y nunca recorta aquí.
     */
    private function moverStock(Study $study, int $materialId, float $delta, bool $permitirParcial = false): float
    {
        if (abs($delta) <= self::EPSILON) {
            return 0.0;
        }

        return DB::transaction(function () use ($study, $materialId, $delta, $permitirParcial) {
            $stock = MaterialStock::firstOrCreate(
                ['material_id' => $materialId, 'branch_id' => $study->branch_id],
                ['quantity' => 0],
            );

            $disponible = (float) $stock->quantity;
            $aplicado = $delta;

            if ($delta > $disponible) {
                // Sin permiso de parcial esto no debería ocurrir (assertHayExistencia
                // corrió antes). Si ocurre —una carrera entre dos capturas— se
                // rechaza en vez de recortar: el almacén no inventa piezas.
                if (! $permitirParcial) {
                    throw new InsufficientStockException([[
                        'material_id' => $materialId,
                        'name' => Material::find($materialId)?->name ?? "Material #{$materialId}",
                        'requested' => $delta,
                        'available' => $disponible,
                    ]]);
                }
                $aplicado = max(0.0, $disponible);
            }

            if (abs($aplicado) <= self::EPSILON) {
                return 0.0;
            }

            // Sin `max(0, …)`: por construcción $aplicado ≤ $disponible cuando sale.
            $stock->update(['quantity' => round($disponible - $aplicado, 2)]);

            // Lotes FEFO: sin esto `material_lots` miente en cuanto hay consumo.
            // Inofensivo cuando el producto no se controla por lote.
            if ($aplicado > 0) {
                $this->lotes->consumeFefo($materialId, (int) $study->branch_id, $aplicado);
            } else {
                $this->lotes->returnToLots($materialId, (int) $study->branch_id, -$aplicado);
            }

            $movimiento = MaterialEntry::create([
                'material_id' => $materialId,
                'branch_id' => $study->branch_id,
                'quantity' => -$aplicado, // negativo = salida por consumo
                'notes' => $this->notaDe($study),
                'entry_date' => Carbon::now(),
            ]);

            // LIBRO DE CONTROL (COFEPRIS): si lo que acaba de moverse es un estupefaciente o
            // un psicotrópico (fracción I–III del art. 226 LGS), el movimiento deja su
            // asiento con la EXISTENCIA RESULTANTE. Va DENTRO de esta transacción y con el
            // saldo que acaba de escribir el almacén —no con uno recalculado— para que el
            // libro no pueda contradecir al inventario: o quedan los dos, o no queda ninguno.
            $material = Material::with('category')->find($materialId);
            if ($material?->requiresControlBook()) {
                $this->libro->asentarMovimientoDeAlmacen(
                    movimiento: $aplicado > 0
                        ? ControlledSubstanceEntry::MOV_SALIDA
                        : ControlledSubstanceEntry::MOV_ENTRADA, // devolución por corrección
                    material: $material,
                    branchId: (int) $study->branch_id,
                    cantidad: abs($aplicado),
                    balanceAfter: round($disponible - $aplicado, 2),
                    study: $study,
                    materialEntryId: (int) $movimiento->id,
                    notas: $this->notaDe($study),
                );
            }

            return $aplicado;
        });
    }

    /** Texto con el que se reconocen los movimientos de ESTE estudio. */
    private function notaDe(Study $study): string
    {
        return "Consumo en procedimiento #{$study->id}";
    }
}
