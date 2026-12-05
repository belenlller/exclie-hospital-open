<?php

namespace App\Services;

use App\Models\MaterialLot;
use Illuminate\Support\Carbon;

/**
 * Existencias por LOTE — FEFO (First Expired, First Out).
 *
 * El hueco que motivó este servicio: `material_lots` se llenaba en la ENTRADA de
 * stock (`InventoryController::applyLot`) pero ninguna salida lo tocaba. Ni el
 * consumo por procedimiento ni los traspasos entre unidades descontaban lote
 * alguno: en cuanto había un consumo, la pestaña «Almacenes / Lotes» mentía y la
 * caducidad que se vigilaba era la de piezas ya gastadas.
 *
 * Ahora toda salida pasa por aquí y consume primero el lote que caduca antes,
 * que es lo que evita la merma por caducidad (y lo que pide una revisión de
 * trazabilidad: qué lote se le puso a qué paciente).
 *
 * Los métodos son inofensivos cuando el producto no maneja lotes (no hay filas
 * en `material_lots`): no crean nada y no fallan. El total por unidad sigue
 * viviendo en `material_stock`; los lotes son la granularidad fina.
 */
class MaterialLotService
{
    /** Consume FEFO: primero el lote que caduca antes; los sin caducidad, al final. */
    public function consumeFefo(int $materialId, int $branchId, float $qty): void
    {
        if ($qty <= 0) {
            return;
        }

        foreach ($this->fefo($materialId, $branchId) as $lote) {
            if ($qty <= 0) {
                break;
            }
            $toma = min((float) $lote->quantity, $qty);
            $lote->quantity = (float) $lote->quantity - $toma;
            $lote->save();
            $qty -= $toma;
        }
        // Si aquí queda $qty > 0, el consumo excedió lo loteado: la diferencia
        // vive solo en material_stock (existencia sin lote). NO se inventa un lote.
    }

    /** Devuelve existencia a lotes (corrección a la baja del consumo): al que caduca antes. */
    public function returnToLots(int $materialId, int $branchId, float $qty): void
    {
        if ($qty <= 0) {
            return;
        }

        // Sin lotes registrados no hay a dónde devolver: queda en material_stock.
        MaterialLot::where('material_id', $materialId)
            ->where('branch_id', $branchId)
            ->orderByRaw('expiry_date IS NULL')
            ->orderBy('expiry_date')
            ->orderBy('id')
            ->first()
            ?->increment('quantity', $qty);
    }

    /**
     * Traspaso entre unidades CONSERVANDO lote y caducidad: descuenta FEFO en el
     * origen y abona en el destino al MISMO lote (se crea si no existe). Sin
     * esto, un traspaso perdía la trazabilidad del lote en el camino: las piezas
     * cambiaban de unidad en `material_stock` mientras el lote seguía contado en
     * la unidad de origen.
     */
    public function transferFefo(int $materialId, int $fromBranchId, int $toBranchId, float $qty): void
    {
        if ($qty <= 0) {
            return;
        }

        foreach ($this->fefo($materialId, $fromBranchId) as $lote) {
            if ($qty <= 0) {
                break;
            }
            $toma = min((float) $lote->quantity, $qty);
            $lote->quantity = (float) $lote->quantity - $toma;
            $lote->save();

            $destino = MaterialLot::firstOrCreate(
                [
                    'material_id' => $materialId,
                    'branch_id' => $toBranchId,
                    'warehouse_id' => null,
                    'lot_number' => $lote->lot_number,
                ],
                ['expiry_date' => $lote->expiry_date, 'quantity' => 0],
            );
            $destino->increment('quantity', $toma);

            $qty -= $toma;
        }
    }

    /**
     * Alta o incremento de un lote (entrada de mercancía). Idempotente por
     * (material, unidad, almacén, número de lote): recibir dos veces el mismo
     * lote suma, no duplica el renglón.
     */
    public function registerLot(
        int $materialId,
        int $branchId,
        ?int $warehouseId,
        ?string $lotNumber,
        ?string $expiryDate,
        float $qty,
    ): ?MaterialLot {
        // Sin lote NI caducidad no hay nada que rastrear: el movimiento vive solo
        // en material_stock. Crear un lote vacío solo ensucia la pestaña.
        if (! $lotNumber && ! $expiryDate) {
            return null;
        }

        $lote = MaterialLot::firstOrCreate(
            [
                'material_id' => $materialId,
                'branch_id' => $branchId,
                'warehouse_id' => $warehouseId,
                'lot_number' => $lotNumber,
            ],
            ['expiry_date' => $expiryDate, 'quantity' => 0],
        );

        // Una caducidad que llega después completa el dato; nunca lo pisa.
        if ($expiryDate && ! $lote->expiry_date) {
            $lote->expiry_date = $expiryDate;
        }

        $lote->quantity = max(0, (float) $lote->quantity + $qty);
        $lote->save();

        return $lote;
    }

    /**
     * Lotes CON EXISTENCIA que caducan dentro de $dias (o ya caducaron).
     * Es la alerta: piezas que se van a perder si no se usan o se devuelven. Lo
     * agotado no entra — un lote en cero no se puede perder, y contarlo convierte
     * el aviso en ruido que se aprende a ignorar.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, MaterialLot>
     */
    public function expiringSoon(int $dias, ?int $branchId = null)
    {
        return MaterialLot::with(['material:id,name,measure_unit,cost', 'branch:id,name', 'warehouse:id,name'])
            ->where('quantity', '>', 0)
            ->whereNotNull('expiry_date')
            // whereDate en el extremo alto: comparar una fecha contra un datetime
            // deja fuera el propio día del umbral.
            ->whereDate('expiry_date', '<=', Carbon::today()->addDays($dias)->toDateString())
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->orderBy('expiry_date')
            ->get();
    }

    /**
     * Lotes de un material/unidad en orden FEFO: con caducidad primero (la más
     * próxima al frente), los sin fecha al final, y el id como desempate.
     *
     * `expiry_date IS NULL` es SQL estándar y ordena 0 antes que 1 tanto en
     * SQLite (pruebas) como en MySQL (producción).
     */
    private function fefo(int $materialId, int $branchId)
    {
        return MaterialLot::where('material_id', $materialId)
            ->where('branch_id', $branchId)
            ->where('quantity', '>', 0)
            ->orderByRaw('expiry_date IS NULL')   // con caducidad primero
            ->orderBy('expiry_date')
            ->orderBy('id')
            ->get();
    }
}
