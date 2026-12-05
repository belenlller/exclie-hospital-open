<?php

namespace App\Support;

use App\Models\HospitalCharge;
use App\Models\Material;
use App\Models\Setting;
use App\Models\StudyType;

/**
 * IVA POR CONCEPTO — la ÚNICA fuente de tasas del sistema (F2, 16-oct-2026).
 *
 * Antes había un 16 % suelto en caja, cotización, estado de cuenta y CFDI. La clínica cobra
 * los MEDICAMENTOS sin IVA (tasa 0 %) y el contador todavía no define insumos, cargos ni
 * honorarios, así que cada tasa es CONFIGURABLE (Configuración → Empresa → IVA por concepto):
 *
 *   concepto            ajuste              default   excepción
 *   ─────────────────── ─────────────────── ───────── ─────────────────────────────
 *   insumo              iva_insumos         16 %      materials.iva_rate
 *   medicamento         iva_medicamentos     0 %      materials.iva_rate
 *   cargo hospitalario  —                   —         hospital_charges.iva_rate (siempre)
 *   servicio            iva_servicios       16 %      study_types.iva_rate
 *   cafetería           iva_cafeteria       16 %      —
 *   honorarios          iva_honorarios      16 %      —
 *
 * Tasa 0 % NO es «exento»: en CFDI es «Tasa 0.000000» (ver InvoiceService).
 *
 * Los totales por tasa también viven aquí (`totales()`), para que caja, cotización, estado de
 * cuenta y CFDI redondeen IGUAL.
 */
class Iva
{
    /** Tasas que se pueden elegir: las del IVA mexicano (general, frontera, cero). */
    public const TASAS = [0.0, 0.08, 0.16];

    public const DEFAULTS = [
        'iva_insumos' => 0.16,
        'iva_medicamentos' => 0.0,
        'iva_servicios' => 0.16,
        'iva_honorarios' => 0.16,
        'iva_cafeteria' => 0.16,
    ];

    public const LABELS = [
        'iva_insumos' => 'Insumos y material',
        'iva_medicamentos' => 'Medicamentos',
        'iva_servicios' => 'Servicios (precio de lista)',
        'iva_honorarios' => 'Honorarios médicos y de anestesiología',
        'iva_cafeteria' => 'Consumo de cafetería',
    ];

    /** Tasa configurada de un concepto (0–1). Un valor raro vuelve al default. */
    public static function setting(string $key): float
    {
        $default = self::DEFAULTS[$key] ?? 0.16;
        $v = Setting::get($key, $default);

        return is_numeric($v) && (float) $v >= 0 && (float) $v < 1 ? round((float) $v, 4) : $default;
    }

    /** Todas las tasas configuradas (para la pantalla de Configuración). */
    public static function all(): array
    {
        return collect(self::DEFAULTS)->keys()->mapWithKeys(fn ($k) => [$k => self::setting($k)])->all();
    }

    /** ¿Medicamento o insumo? Lo decide la CATEGORÍA del producto (`is_medication`). */
    public static function kindForMaterial(Material $material): string
    {
        return $material->isMedication() ? 'medicamento' : 'insumo';
    }

    public static function forMaterial(Material $material): float
    {
        if ($material->iva_rate !== null) {
            return round((float) $material->iva_rate, 4);
        }

        return self::setting($material->isMedication() ? 'iva_medicamentos' : 'iva_insumos');
    }

    public static function forHospitalCharge(HospitalCharge $charge): float
    {
        return round((float) $charge->iva_rate, 4);
    }

    /** Servicio de `study_costs`. La cafetería es un servicio con su propia tasa. */
    public static function forStudyType(?StudyType $studyType): float
    {
        if ($studyType && $studyType->name === Cafeteria::NOMBRE) {
            return self::setting('iva_cafeteria');
        }
        if ($studyType && $studyType->iva_rate !== null) {
            return round((float) $studyType->iva_rate, 4);
        }

        return self::setting('iva_servicios');
    }

    public static function honorarios(): float
    {
        return self::setting('iva_honorarios');
    }

    public static function cafeteria(): float
    {
        return self::setting('iva_cafeteria');
    }

    /** Llave estable de una tasa (no se usan floats como llaves de arreglo). */
    public static function key(float $rate): string
    {
        return number_format($rate, 4, '.', '');
    }

    /** «16 %», «0 %», «8 %». */
    public static function label(float $rate): string
    {
        return rtrim(rtrim(number_format($rate * 100, 2, '.', ''), '0'), '.').' %';
    }

    /**
     * Subtotal, IVA y total de un conjunto de bases agrupadas por tasa, con un descuento en
     * pesos SOBRE LA BASE SIN IVA prorrateado entre todas las tasas en proporción a su base.
     *
     * Redondeo (decisión documentada):
     *  · UNA sola tasa → la fórmula de siempre: IVA = round(neto × t), total = round(neto ×
     *    (1+t)). Así un cobro de servicios al 16 % da EXACTAMENTE los mismos centavos que antes.
     *  · Varias tasas → IVA = Σ round(base_t × t) (un redondeo por tasa, como el CFDI) y total
     *    = round(neto + IVA).
     *
     * @param  array<string, float>  $basesByRate  llave = Iva::key(tasa), valor = base sin IVA
     * @return array{subtotal: float, discount: float, net: float, tax: float, total: float, breakdown: array<int, array{rate: float, base: float, tax: float}>}
     */
    public static function totales(array $basesByRate, float $discount = 0.0): array
    {
        $bases = array_filter($basesByRate, fn ($b) => abs((float) $b) > 0.000001);
        ksort($bases);
        $gross = array_sum($bases);
        $discount = max(0.0, min($discount, $gross));
        $net = $gross - $discount;
        $factor = $gross > 0 ? $net / $gross : 1.0;

        $breakdown = [];
        if (count($bases) <= 1) {
            $rate = (float) (array_key_first($bases) ?? self::key(self::setting('iva_servicios')));
            $tax = round($net * $rate, 2);
            $total = round($net * (1 + $rate), 2);
            if ($bases) {
                $breakdown[] = ['rate' => $rate, 'base' => round($net, 2), 'tax' => $tax];
            }
        } else {
            $tax = 0.0;
            foreach ($bases as $k => $base) {
                $baseNeta = $base * $factor;
                $t = round($baseNeta * (float) $k, 2);
                $tax += $t;
                $breakdown[] = ['rate' => (float) $k, 'base' => round($baseNeta, 2), 'tax' => $t];
            }
            $tax = round($tax, 2);
            $total = round($net + $tax, 2);
        }

        return [
            'subtotal' => $gross,
            'discount' => $discount,
            'net' => $net,
            'tax' => $tax,
            'total' => $total,
            'breakdown' => $breakdown,
        ];
    }
}
