<?php

namespace App\Console\Commands;

use App\Services\PurchaseOrderAutomationService;
use Illuminate\Console\Command;

/**
 * Reposición automática por mínimo de existencias, desatendida.
 *
 * El disparo tras cada consumo cubre lo que se gasta en quirófano; este comando
 * cubre lo que se pierde por caducidad, merma o traspaso — bajas que no pasan
 * por un procedimiento y que, sin él, nadie detectaría hasta que faltara el
 * insumo. Pensado para correr una vez al día.
 *
 * Solo GENERA BORRADORES. No autoriza y no envía nada a ningún proveedor: una
 * tarea programada que compra sola, de noche y sin testigos, es exactamente lo
 * que no debe existir.
 */
class GeneratePurchaseOrders extends Command
{
    protected $signature = 'inventory:auto-purchase-orders
                            {--branch= : Limitar a una unidad (id)}
                            {--dry-run : Solo mostrar lo que se generaría}';

    protected $description = 'Genera órdenes de compra en borrador para los insumos por debajo de su mínimo.';

    public function handle(PurchaseOrderAutomationService $motor): int
    {
        if (! $motor->habilitada()) {
            $this->warn('La reposición automática está apagada (inventario avanzado u oc_automatica_enabled).');

            return self::SUCCESS;
        }

        $branchId = $this->option('branch') ? (int) $this->option('branch') : null;
        $faltantes = $motor->detectarFaltantes($branchId);

        if ($faltantes->isEmpty()) {
            $this->info('Sin productos por debajo de su mínimo (o ya cubiertos por una orden abierta).');

            return self::SUCCESS;
        }

        $this->table(
            ['Producto', 'Unidad', 'Existencia', 'Mínimo', 'Se pediría'],
            $faltantes->map(fn ($f) => [
                $f['name'], $f['branch_id'], $f['available'], $f['min_quantity'], $f['quantity'],
            ])->all(),
        );

        if ($this->option('dry-run')) {
            $this->comment('--dry-run: no se creó ninguna orden.');

            return self::SUCCESS;
        }

        $ordenes = $motor->generateForLowStock($branchId);
        $this->info($ordenes->count() . ' orden(es) creadas en BORRADOR: ' . $ordenes->pluck('folio')->implode(', '));

        return self::SUCCESS;
    }
}
