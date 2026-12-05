<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\Material;
use App\Models\MaterialStock;
use App\Models\Warehouse;
use Illuminate\Database\Seeder;

/** Almacenes por sucursal (General + CEYE). Idempotente, sin PHI. */
class WarehouseSeeder extends Seeder
{
    public function run(): void
    {
        foreach (Branch::all() as $branch) {
            Warehouse::firstOrCreate(
                ['branch_id' => $branch->id, 'name' => 'Almacén General'],
                ['type' => 'general', 'active' => true],
            );
            Warehouse::firstOrCreate(
                ['branch_id' => $branch->id, 'name' => 'CEYE'],
                ['type' => 'ceye', 'active' => true],
            );

            // Existencias iniciales del DEMO: sin esto, todo el catálogo nace en 0 = "Crítico".
            // 🔴 Nunca en producción: este seeder corre en cada arranque (ProductionBaseSeeder) y
            // le inventaba 50 piezas a cada producto nuevo — una existencia que nadie contó. En
            // producción la existencia sale de entradas reales (inventario inicial con lotes del
            // 16-oct-2026, el inventario inicial de la clínica) o de lo que capture almacén.
            if (app()->environment('production')) {
                continue;
            }
            foreach (Material::all() as $material) {
                MaterialStock::firstOrCreate(
                    ['material_id' => $material->id, 'branch_id' => $branch->id],
                    ['quantity' => 50],
                );
            }
        }
    }
}
