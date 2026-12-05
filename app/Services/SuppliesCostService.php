<?php

namespace App\Services;

use App\Models\Material;
use App\Models\StudyType;
use Illuminate\Support\Collection;

/**
 * Costo de insumos de un procedimiento: la ÚNICA fórmula del sistema.
 *
 * 🔴 Suma el costo POR USO, no el costo de compra (ver App\Enums\ReuseType):
 *   · desechable              → su costo completo;
 *   · reutilizable con límite → costo ÷ usos máximos (sin máximo: completo);
 *   · reutilizable            → cero: es activo fijo, no insumo.
 *
 * Antes el costeo de Inventarios multiplicaba cantidad × `materials.cost` para
 * todo, así que un kit de laringoscopio o unas pinzas se cobraban completos en
 * cada procedimiento, como si se tiraran.
 *
 * Un producto sin costo capturado suma cero: no se inventa un precio.
 *
 * Las cotizaciones (`QuoteController`, por conceptos desde 2026-09-24) calculan aquí su
 * renglón de insumos: el servidor lo recalcula siempre y el formulario no lo manda.
 */
class SuppliesCostService
{
    /** Columnas que el cálculo necesita: sin reuse_type/max_uses cobraría completo en silencio. */
    public const MATERIAL_COLUMNS = ['id', 'name', 'cost', 'reuse_type', 'max_uses'];

    /** Costo por uso de la RECETA (BOM `study_type_materials`) de un servicio. */
    public function forStudyType(StudyType $studyType): float
    {
        return $this->forRecipe($this->recipe($studyType));
    }

    /**
     * Igual, sobre una receta YA cargada (materiales con `pivot->quantity`): para
     * listados que traen muchos servicios y no deben hacer una consulta por cada uno.
     */
    public function forRecipe(Collection $materials): float
    {
        return round($materials->sum(fn ($m) => (float) ($m->pivot->quantity ?? 1) * $m->costoPorUso()), 2);
    }

    /** Lo mismo con el criterio viejo (costo de compra). Solo para comparar. */
    public function purchaseCostForStudyType(StudyType $studyType): float
    {
        return round($this->recipe($studyType)->sum(fn ($m) => (float) $m->pivot->quantity * (float) ($m->cost ?? 0)), 2);
    }

    /**
     * Costo por uso de un conjunto de consumos reales (`study_material_consumptions`
     * con su `material` cargado).
     */
    public function forConsumptions(Collection $rows): float
    {
        return round($rows->sum(fn ($r) => (float) $r->quantity * ($r->material?->costoPorUso() ?? 0.0)), 2);
    }

    /** Criterio viejo sobre los mismos consumos, para que se vea cuánto bajó. */
    public function purchaseCostForConsumptions(Collection $rows): float
    {
        return round($rows->sum(fn ($r) => (float) $r->quantity * (float) ($r->material?->cost ?? 0)), 2);
    }

    /** @return Collection<int, Material> */
    private function recipe(StudyType $studyType): Collection
    {
        return $studyType->materials()->get(array_map(fn ($c) => "materials.$c", self::MATERIAL_COLUMNS));
    }
}
