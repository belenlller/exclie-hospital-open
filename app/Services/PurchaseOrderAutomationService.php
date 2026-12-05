<?php

namespace App\Services;

use App\Models\Material;
use App\Models\MaterialStock;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Setting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Órdenes de compra AUTOMÁTICAS por mínimo de existencias.
 *
 * «Cuando el stock de un insumo baje de X se genera automáticamente la orden de
 * compra» (§3 del documento de la clínica). La X ya existía en el catálogo
 * (`materials.min_quantity`, editable por producto desde la pantalla); lo que no
 * existía era el sistema haciendo algo con ella. Hasta hoy el mínimo solo
 * pintaba un número en rojo que alguien tenía que ver.
 *
 * Tres decisiones que sostienen esto:
 *
 *  1. **Nace en BORRADOR, nunca enviada.** El sistema detecta y propone; la
 *     compra la sigue autorizando una persona. Una automatización que le compra
 *     sola al proveedor es un agujero de gasto, no una comodidad.
 *
 *  2. **Idempotente por producto+unidad.** Si ya hay una orden ABIERTA (no
 *     recibida ni cancelada) que incluye ese material en esa unidad, no se
 *     genera otra. Sin esta regla, cada consumo por debajo del mínimo generaría
 *     una orden nueva y el proveedor recibiría veinte pedidos del mismo guante.
 *
 *  3. **Una orden por proveedor y unidad.** Es como se compra de verdad: un
 *     pedido con varios renglones, no un pedido por renglón.
 *
 * Cuánto se pide: hasta un nivel objetivo = mínimo × factor de reposición
 * (`Setting('oc_factor_reposicion')`, 2 por omisión). Pedir solo lo que falta
 * para llegar al mínimo deja el producto pegado al límite y vuelve a disparar la
 * orden al día siguiente.
 */
class PurchaseOrderAutomationService
{
    /** ¿La generación automática está encendida en esta instalación? */
    public function habilitada(): bool
    {
        return (bool) Setting::get('inventario_avanzado_enabled', false)
            && (bool) Setting::get('oc_automatica_enabled', true);
    }

    /** Nivel objetivo de reposición como múltiplo del mínimo (configurable). */
    public function factorReposicion(): float
    {
        $factor = (float) Setting::get('oc_factor_reposicion', 2);

        // Menos de 1 pediría por debajo del propio mínimo: la orden nacería ya
        // vencida y el producto volvería a disparar otra mañana.
        return $factor >= 1 ? $factor : 2.0;
    }

    /**
     * Disparo desde una operación clínica (el consumo de un procedimiento es el
     * momento exacto en que el stock cruza el mínimo).
     *
     * Nunca propaga: si la reposición falla, el expediente ya quedó guardado y
     * no se puede tirar por una orden de compra. El fallo se anota en el log.
     *
     * @return int órdenes creadas
     */
    public function generarSiProcede(?int $branchId = null, ?int $userId = null): int
    {
        if (! $this->habilitada()) {
            return 0;
        }

        try {
            return $this->generateForLowStock($branchId, $userId)->count();
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning(
                'Reposición automática no pudo generar órdenes: ' . $e->getMessage(),
            );

            return 0;
        }
    }

    /**
     * Genera las órdenes que hagan falta. Devuelve las órdenes creadas.
     *
     * @param  int|null  $branchId  limita a una unidad (null = todas)
     * @return \Illuminate\Support\Collection<int, PurchaseOrder>
     */
    public function generateForLowStock(?int $branchId = null, ?int $userId = null)
    {
        $faltantes = $this->detectarFaltantes($branchId);
        if ($faltantes->isEmpty()) {
            return collect();
        }

        // Agrupadas por (proveedor, unidad): un pedido por proveedor, no por renglón.
        return $faltantes
            ->groupBy(fn ($f) => ($f['supplier_id'] ?? 0) . ':' . $f['branch_id'])
            ->map(fn ($renglones) => $this->crearOrden($renglones, $userId))
            ->values();
    }

    /**
     * Productos ACTIVOS con existencia por debajo de su mínimo, que no estén ya
     * pedidos en una orden abierta.
     *
     * @return \Illuminate\Support\Collection<int, array<string, mixed>>
     */
    public function detectarFaltantes(?int $branchId = null)
    {
        $materiales = Material::active()
            ->where('min_quantity', '>', 0)
            ->get()
            ->keyBy('id');

        if ($materiales->isEmpty()) {
            return collect();
        }

        $yaPedidos = $this->materialesEnOrdenesAbiertas();

        return MaterialStock::whereIn('material_id', $materiales->keys())
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->get()
            ->map(function (MaterialStock $stock) use ($materiales, $yaPedidos) {
                $material = $materiales[$stock->material_id];
                $minimo = (float) $material->min_quantity;
                $disponible = (float) $stock->quantity;

                if ($disponible >= $minimo) {
                    return null;
                }
                if (in_array($stock->material_id . ':' . $stock->branch_id, $yaPedidos, true)) {
                    return null; // ya hay una orden abierta que lo cubre
                }

                $objetivo = $minimo * $this->factorReposicion();
                $cantidad = round($objetivo - $disponible, 2);

                return $cantidad <= 0 ? null : [
                    'material_id' => (int) $stock->material_id,
                    'branch_id' => (int) $stock->branch_id,
                    'supplier_id' => $material->supplier_id ? (int) $material->supplier_id : null,
                    'quantity' => $cantidad,
                    'unit_cost' => (float) $material->cost,
                    'name' => $material->name,
                    'available' => $disponible,
                    'min_quantity' => $minimo,
                ];
            })
            ->filter()
            ->values();
    }

    /**
     * Claves `material:unidad` que ya viven en una orden ABIERTA.
     *
     * @return array<int, string>
     */
    private function materialesEnOrdenesAbiertas(): array
    {
        $abiertas = PurchaseOrder::whereNotIn('status', ['recibida', 'cancelada'])->pluck('branch_id', 'id');
        if ($abiertas->isEmpty()) {
            return [];
        }

        return PurchaseOrderItem::whereIn('purchase_order_id', $abiertas->keys())
            ->get(['purchase_order_id', 'material_id'])
            ->map(fn ($item) => $item->material_id . ':' . $abiertas[$item->purchase_order_id])
            ->all();
    }

    /**
     * @param  \Illuminate\Support\Collection<int, array<string, mixed>>  $renglones
     */
    private function crearOrden($renglones, ?int $userId): PurchaseOrder
    {
        $primero = $renglones->first();

        return DB::transaction(function () use ($renglones, $primero, $userId) {
            $total = $renglones->sum(fn ($r) => $r['quantity'] * $r['unit_cost']);

            $orden = PurchaseOrder::create([
                'folio' => $this->siguienteFolio(),
                'supplier_id' => $primero['supplier_id'],
                'branch_id' => $primero['branch_id'],
                'status' => 'borrador',
                'auto_generated' => true,
                'order_date' => Carbon::now()->toDateString(),
                'total' => round($total, 2),
                'notes' => 'Generada automáticamente por mínimo de existencias: '
                    . $renglones->map(fn ($r) => sprintf(
                        '%s (hay %s, mínimo %s)',
                        $r['name'],
                        rtrim(rtrim(number_format($r['available'], 2, '.', ''), '0'), '.'),
                        rtrim(rtrim(number_format($r['min_quantity'], 2, '.', ''), '0'), '.'),
                    ))->implode('; '),
                'created_by' => $userId,
            ]);

            foreach ($renglones as $r) {
                $orden->items()->create([
                    'material_id' => $r['material_id'],
                    'quantity' => $r['quantity'],
                    'unit_cost' => $r['unit_cost'],
                ]);
            }

            return $orden;
        });
    }

    /**
     * Folio de orden. `max(id)+1` se repite en cuanto se cancela y se borra algo;
     * el folio se construye contra el máximo existente y se avanza hasta uno
     * libre, porque la columna es única y una colisión aborta la generación
     * entera.
     */
    private function siguienteFolio(): string
    {
        $n = (int) PurchaseOrder::max('id') + 1;

        do {
            $folio = 'OC-' . str_pad((string) $n, 5, '0', STR_PAD_LEFT);
            $n++;
        } while (PurchaseOrder::where('folio', $folio)->exists());

        return $folio;
    }
}
