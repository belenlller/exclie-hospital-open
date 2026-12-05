<?php

namespace App\Support;

/**
 * Geometría de la gráfica trans-anestésica (formato p.19): rejilla de 5 minutos, TA, pulso,
 * frecuencia respiratoria y temperatura sobre la escala del papel, y debajo los renglones de
 * SpO₂ / FiO₂ / EtCO₂ / BIS / ventilación por columna.
 *
 * Aquí solo se calcula; el SVG lo pinta `print/partials/anesthesia-chart.blade.php`. Cada
 * segmento cubre 2 h (24 columnas): en carta, una columna de 5 min mide ≈ 0.7 cm, lo justo
 * para escribir «100» legible. Una cirugía más larga produce varios segmentos apilados.
 */
class AnesthesiaChart
{
    public const STEP = 5;          // minutos por columna
    public const COLUMNS = 24;      // columnas por segmento (2 h)

    /** Escala principal del papel (TA, pulso, FR): 0–200. */
    public const Y_MAX = 200;

    /** Escala de temperatura (eje derecho), en °C. */
    public const TEMP_MIN = 30;
    public const TEMP_MAX = 42;

    /**
     * @param  array<int,array<string,mixed>>  $vitals  renglones con 't' (HH:MM)
     * @param  array<int,array<string,mixed>>  $agents  renglones con 't' (HH:MM)
     * @return array<int,array{start:int, labels:array<int,string>, points:array, cells:array, agents:array}>
     */
    public static function segments(array $vitals, array $agents = []): array
    {
        $rows = array_values(array_filter($vitals, fn ($r) => ! empty($r['t'])));
        if (! $rows) {
            // Hoja en blanco: un segmento pautado sin horas, para llenarlo a mano.
            return [['start' => null, 'labels' => [], 'points' => [], 'cells' => [], 'agents' => []]];
        }

        $first = self::minutes($rows[0]['t']);
        $start = intdiv($first, self::STEP) * self::STEP;
        // Minutos desde el inicio; cruzar la medianoche suma un día.
        $offset = fn (string $t) => (($m = self::minutes($t)) < $start ? $m + 1440 : $m) - $start;

        $span = max(array_map(fn ($r) => $offset($r['t']), $rows));
        foreach ($agents as $a) {
            // Un fármaco anterior a la primera toma (premedicación) daría la vuelta al día:
            // se queda solo en la tabla, sin marca en la gráfica.
            if (! empty($a['t']) && ($o = $offset($a['t'])) <= 12 * 60) {
                $span = max($span, $o);
            }
        }
        $segmentMinutes = self::COLUMNS * self::STEP;
        $count = intdiv($span, $segmentMinutes) + 1;

        $segments = [];
        for ($s = 0; $s < $count; $s++) {
            $segStart = $s * $segmentMinutes;
            $labels = [];
            for ($c = 0; $c < self::COLUMNS; $c += 3) {   // etiqueta cada 15 min
                $labels[$c] = self::clock($start + $segStart + $c * self::STEP);
            }
            $segments[$s] = ['start' => $start + $segStart, 'labels' => $labels, 'points' => [], 'cells' => [], 'agents' => []];
        }

        foreach ($rows as $r) {
            $o = $offset($r['t']);
            $s = intdiv($o, $segmentMinutes);
            $x = ($o - $s * $segmentMinutes) / self::STEP;            // en columnas (fraccional)
            $segments[$s]['points'][] = ['x' => $x] + $r;
            $segments[$s]['cells'][(int) floor($x)] = $r;             // último valor de la columna
        }

        foreach (array_values($agents) as $i => $a) {
            if (empty($a['t'])) {
                continue;
            }
            $o = $offset($a['t']);
            $s = intdiv($o, $segmentMinutes);
            if ($o <= 12 * 60 && isset($segments[$s])) {
                $segments[$s]['agents'][] = ['x' => ($o - $s * $segmentMinutes) / self::STEP, 'n' => $i + 1];
            }
        }

        return $segments;
    }

    /** Y en píxeles (0 = arriba) para un valor de la escala 0–200 en un área de $h px. */
    public static function y(float $value, float $h): float
    {
        return round($h - max(0, min(self::Y_MAX, $value)) / self::Y_MAX * $h, 1);
    }

    public static function yTemp(float $value, float $h): float
    {
        $v = max(self::TEMP_MIN, min(self::TEMP_MAX, $value));

        return round($h - ($v - self::TEMP_MIN) / (self::TEMP_MAX - self::TEMP_MIN) * $h, 1);
    }

    private static function minutes(string $t): int
    {
        [$h, $m] = array_map('intval', explode(':', $t) + [0, 0]);

        return $h * 60 + $m;
    }

    private static function clock(int $minutes): string
    {
        $minutes %= 1440;

        return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }
}
