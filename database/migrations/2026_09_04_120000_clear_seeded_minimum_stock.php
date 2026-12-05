<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * REPARACIÓN ÚNICA: quitar el mínimo de arranque que dejó a todo el catálogo en alarma.
 *
 * ── DE DÓNDE SALE ────────────────────────────────────────────────────────────────────
 * Beta test del 03-sep-2026. El catálogo real de la clínica se sembró con
 * `min_quantity = 1` y la existencia de los 402 insumos empieza en cero, así que el tablero
 * abría diciendo «Materiales bajo stock: 402» desde el primer día. Una alarma que suena para
 * TODO el catálogo no es una alarma: enseña a ignorarla, y tapa los insumos que de verdad se
 * están acabando.
 *
 * El mínimo es una decisión de la clínica —cuántas gasas no quiere bajar nunca— y se captura
 * en Inventarios. El seeder ya nace en 0; esto repara lo que quedó sembrado.
 *
 * ── POR QUÉ ESTOS Y NO TODOS ─────────────────────────────────────────────────────────
 * Sólo se limpian los insumos donde el 1 es CLARAMENTE el valor de arranque y no una decisión:
 * mínimo exactamente 1, sin una sola entrada de existencia y sin un solo consumo. Si alguien
 * ya movió ese insumo, su mínimo se respeta aunque valga 1 — puede ser lo que decidió.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('materials') || ! Schema::hasColumn('materials', 'min_quantity')) {
            return;
        }

        DB::table('materials')
            ->where('min_quantity', 1)
            ->when(
                Schema::hasTable('material_stock'),
                fn ($q) => $q->whereNotExists(fn ($sub) => $sub->selectRaw(1)
                    ->from('material_stock')
                    ->whereColumn('material_stock.material_id', 'materials.id')),
            )
            ->when(
                Schema::hasTable('study_material_consumptions'),
                fn ($q) => $q->whereNotExists(fn ($sub) => $sub->selectRaw(1)
                    ->from('study_material_consumptions')
                    ->whereColumn('study_material_consumptions.material_id', 'materials.id')),
            )
            ->update(['min_quantity' => 0]);
    }

    /**
     * No se revierte: volver a poner 1 reactivaría una alarma falsa sobre todo el catálogo, y
     * no hay forma de distinguir los que tocó esta migración de los que la clínica capture
     * después.
     */
    public function down(): void {}
};
