<?php

namespace App\Services\Nursing;

use App\Models\NursingFluidEntry;
use App\Models\NursingVitalSign;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Cálculos del Registro Clínico de Enfermería (p. 12), SIEMPRE en el servidor:
 *
 *  · Día clínico: de 07:00 a 06:59 del día siguiente (el papel arranca la gráfica a las 8 y
 *    termina a las 6). Una toma de las 03:00 del día 15 pertenece a la hoja del día 14.
 *  · Columnas de la gráfica: 8, 10, …, 22, 24, 2, 4, 6. Cada toma cae en la columna par
 *    siguiente o igual a su hora (07:40 → 8; 23:10 → 24). Si hay dos en la misma columna,
 *    manda la más reciente.
 *  · Balance de líquidos por turno (TM/TV/TN) y del día: ingresos − egresos. Los renglones
 *    anulados no suman.
 */
final class NursingChartService
{
    /** Columnas horarias de la hoja, en orden (0 se imprime como 24). */
    public const SLOTS = [8, 10, 12, 14, 16, 18, 20, 22, 0, 2, 4, 6];

    public const DAY_STARTS_AT = 7;

    public static function clinicalDay(CarbonInterface $at): string
    {
        return Carbon::instance($at)->subHours(self::DAY_STARTS_AT)->toDateString();
    }

    public static function slotFor(CarbonInterface $at): int
    {
        $h = (int) $at->format('G');

        return $h % 2 === 0 ? $h : ($h + 1) % 24;
    }

    /**
     * Balance de un conjunto de renglones.
     *
     * @return array{shifts: array<string, array>, ingresos: int, egresos: int, balance: int}
     */
    public static function balance(Collection $entries): array
    {
        $valid = $entries->filter(fn (NursingFluidEntry $e) => $e->voided_at === null);
        $shifts = [];
        foreach (array_keys(NursingFluidEntry::SHIFTS) as $shift) {
            $rows = $valid->where('shift', $shift);
            $by = [];
            foreach (NursingFluidEntry::CATEGORIES as $dir => $cats) {
                foreach (array_keys($cats) as $cat) {
                    $by[$dir][$cat] = (int) $rows->where('direction', $dir)->where('category', $cat)->sum('volume_ml');
                }
            }
            $in = array_sum($by['ingreso']);
            $out = array_sum($by['egreso']);
            $shifts[$shift] = ['ingreso' => $by['ingreso'], 'egreso' => $by['egreso'],
                'ingresos' => $in, 'egresos' => $out, 'balance' => $in - $out];
        }
        $in = array_sum(array_column($shifts, 'ingresos'));
        $out = array_sum(array_column($shifts, 'egresos'));

        return ['shifts' => $shifts, 'ingresos' => $in, 'egresos' => $out, 'balance' => $in - $out];
    }

    /**
     * Hojas por día clínico: [fecha => ['slots' => [slot => NursingVitalSign], 'fluids' => balance, 'vitals' => Collection]].
     * Siempre en orden cronológico; las tomas anuladas no se grafican.
     */
    public static function sheets(int $studyId): array
    {
        $vitals = NursingVitalSign::where('study_id', $studyId)->valid()->orderBy('taken_at')->orderBy('id')->get();
        $fluids = NursingFluidEntry::where('study_id', $studyId)->orderBy('recorded_at')->get();

        $days = $vitals->toBase()->map(fn ($v) => self::clinicalDay($v->taken_at))
            ->merge($fluids->toBase()->map(fn ($f) => self::clinicalDay($f->recorded_at)))
            ->unique()->sort()->values();

        $sheets = [];
        foreach ($days as $day) {
            $dayVitals = $vitals->filter(fn ($v) => self::clinicalDay($v->taken_at) === $day)->values();
            $slots = [];
            foreach ($dayVitals as $v) {
                $slots[self::slotFor($v->taken_at)] = $v; // la más reciente gana
            }
            $sheets[$day] = [
                'vitals' => $dayVitals,
                'slots' => $slots,
                'fluids' => self::balance($fluids->filter(fn ($f) => self::clinicalDay($f->recorded_at) === $day)),
            ];
        }

        return $sheets;
    }

    /**
     * Polilíneas de la gráfica (SVG) para FC y temperatura sobre la escala del papel:
     * FC 50–170 a la izquierda, temperatura 35–41 °C a la derecha (FC 50 ≙ 35 °C, cada 20 lpm ≙ 1 °C).
     *
     * @param  array<int, NursingVitalSign>  $slots
     * @return array{fc: array<int, array{x: float, y: float, v: int}>, temp: array<int, array{x: float, y: float, v: float}>}
     */
    public static function plot(array $slots, float $x0, float $colW, float $yTop, float $plotH): array
    {
        $yFor = function (float $fc) use ($yTop, $plotH): float {
            $fc = max(50, min(170, $fc));

            return round($yTop + (170 - $fc) / 120 * $plotH, 1);
        };
        $fc = $temp = [];
        foreach (self::SLOTS as $i => $slot) {
            $v = $slots[$slot] ?? null;
            if (! $v) {
                continue;
            }
            $x = round($x0 + ($i + 0.5) * $colW, 1);
            if ($v->fc !== null) {
                $fc[] = ['x' => $x, 'y' => $yFor((float) $v->fc), 'v' => (int) $v->fc];
            }
            if ($v->temp !== null) {
                $temp[] = ['x' => $x, 'y' => $yFor(50 + ((float) $v->temp - 35) * 20), 'v' => (float) $v->temp];
            }
        }

        return ['fc' => $fc, 'temp' => $temp];
    }
}
