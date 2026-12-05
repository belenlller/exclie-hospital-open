<?php

namespace App\Domain\Personal\Services;

use App\Models\AttendanceDay;
use App\Models\AttendanceEvent;
use App\Models\Employee;
use App\Models\Incidence;
use App\Models\Setting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Motor de horas: convierte checadas crudas en días y semanas.
 *
 * Determinista e idempotente, como los seeders de la casa: correrlo mil veces sobre
 * los mismos eventos da el mismo resultado. Eso es lo que permite recalcular un mes
 * cerrado sin miedo cuando aparece una checada retroactiva.
 *
 * La jornada máxima NO está quemada aquí: se pregunta por año a `config/jornada.php`,
 * porque el tope baja cada año hasta 2030 y un periodo ya cerrado debe seguir
 * evaluándose con el tope que le tocaba.
 */
class AttendanceCalcService
{
    /**
     * Rehace el día de un empleado desde sus eventos. Devuelve el día calculado, o
     * null si el empleado no existe.
     */
    public function recalcularDia(?Employee $employee, \DateTimeInterface $fecha): ?AttendanceDay
    {
        if (! $employee) {
            return null;
        }

        $dia = Carbon::instance($fecha)->startOfDay();
        $eventos = $this->eventosDelDia($employee, $dia);

        $horario = $employee->scheduleOn($dia)?->template?->days
            ->firstWhere('weekday', $dia->dayOfWeek);

        $incidencia = Incidence::where('employee_id', $employee->id)
            ->cubre($dia->toDateString())->first();

        [$entrada, $salida] = $this->emparejar($eventos);

        $minutos = $entrada && $salida ? (int) $entrada->diffInMinutes($salida) : 0;
        // Un descanso pactado no es tiempo trabajado aunque no se cheque la salida a comer.
        if ($minutos > 0 && $horario) {
            $minutos = max(0, $minutos - (int) $horario->descanso_min);
        }

        $retardo = $this->retardo($entrada, $horario, $dia);
        $status = $this->clasificar($entrada, $salida, $horario, $incidencia, $retardo, $dia);

        // Lo esperado del día es el techo de la jornada ordinaria: lo que pase de ahí
        // es extra, y se contabiliza aparte porque tiene tope legal propio.
        $esperados = $horario?->minutosEsperados() ?? 0;
        $extra = $esperados > 0 ? max(0, $minutos - $esperados) : 0;

        // Búsqueda con `whereDate` y NO con `updateOrCreate`: el cast `date` escribe
        // "2026-08-24 00:00:00" en la columna pero el WHERE de updateOrCreate compara
        // contra "2026-08-24" en crudo, así que nunca encontraba la fila del día y
        // chocaba contra el índice único. `whereDate` compara la FECHA, sin importar
        // cómo la haya serializado el motor.
        $registro = AttendanceDay::where('employee_id', $employee->id)
            ->whereDate('fecha', $dia->toDateString())
            ->first() ?? new AttendanceDay(['employee_id' => $employee->id]);

        $registro->fill([
            'employee_id' => $employee->id,
            'fecha' => $dia->toDateString(),
            'branch_id' => $employee->branch_id,
            'entrada' => $entrada,
            'salida' => $salida,
            'minutos_trabajados' => $minutos,
            'minutos_extra' => $extra,
            'retardo_min' => $retardo,
            'status' => $status,
            'incidence_id' => $incidencia?->id,
            'calculated_at' => now(),
        ])->save();

        return $registro;
    }

    /** Rehace un rango completo. Se usa tras una corrección retroactiva y antes de imprimir. */
    public function recalcularRango(Employee $employee, \DateTimeInterface $desde, \DateTimeInterface $hasta): int
    {
        $cursor = Carbon::instance($desde)->startOfDay();
        $fin = Carbon::instance($hasta)->startOfDay();
        $n = 0;

        while ($cursor->lte($fin)) {
            $this->recalcularDia($employee, $cursor);
            $cursor->addDay();
            $n++;
        }

        return $n;
    }

    /**
     * Resumen de la SEMANA contra el tope legal vigente.
     *
     * Devuelve, además de las horas, el veredicto de cumplimiento: cuánto se pagó al
     * doble, cuánto al triple, y si la semana viola la ley. El excedente del tope de
     * 12 h no es solo más caro — es una INFRACCIÓN, y por eso se reporta como tal en
     * vez de sumarse en silencio en un costo de nómina.
     *
     * @return array{
     *   desde:string, hasta:string, minutos_ordinarios:int, minutos_extra:int,
     *   tope_semanal_horas:int, extra_dobles_min:int, extra_triples_min:int,
     *   dias_con_extra:int, excede_tope_semanal:bool, excede_dias:bool,
     *   excede_diario:bool, menor_con_extra:bool, cumple:bool, alertas:array<int,string>
     * }
     */
    public function resumenSemana(Employee $employee, \DateTimeInterface $cualquierDiaDeLaSemana): array
    {
        $inicio = Carbon::instance($cualquierDiaDeLaSemana)->startOfWeek(Carbon::MONDAY);
        $fin = $inicio->copy()->endOfWeek(Carbon::SUNDAY);

        // whereDate en AMBOS extremos: la columna tiene cast `date` y comparar en crudo
        // deja fuera el primer o el último día de la semana.
        $dias = AttendanceDay::where('employee_id', $employee->id)
            ->whereDate('fecha', '>=', $inicio->toDateString())
            ->whereDate('fecha', '<=', $fin->toDateString())
            ->get();

        $extraTotal = (int) $dias->sum('minutos_extra');
        $trabajado = (int) $dias->sum('minutos_trabajados');
        $ordinario = max(0, $trabajado - $extraTotal);

        $tope = $this->topeSemanalDe((int) $inicio->year);
        $cfg = config('jornada.extra');

        $topeExtraMin = ((int) $cfg['tope_semanal_horas']) * 60;
        $topeDiarioMin = ((int) $cfg['tope_diario_horas']) * 60;

        $dobles = min($extraTotal, $topeExtraMin);
        $triples = max(0, $extraTotal - $topeExtraMin);

        $diasConExtra = $dias->where('minutos_extra', '>', 0)->count();
        $excedeDiario = $dias->contains(fn ($d) => (int) $d->minutos_extra > $topeDiarioMin);
        $menorConExtra = $extraTotal > 0 && $employee->esMenorEn($inicio);

        $alertas = [];
        if ($triples > 0) {
            $alertas[] = 'La semana excede el tope de '.$cfg['tope_semanal_horas']
                .' h extra: el excedente se paga al triple y la jornada infringe la LFT.';
        }
        if ($diasConExtra > (int) $cfg['max_dias_con_extra']) {
            $alertas[] = 'Hay horas extra en '.$diasConExtra.' días; la ley permite '
                .$cfg['max_dias_con_extra'].'.';
        }
        if ($excedeDiario) {
            $alertas[] = 'Algún día supera las '.$cfg['tope_diario_horas'].' h extra permitidas.';
        }
        if ($menorConExtra) {
            $alertas[] = 'MENOR DE EDAD con horas extra: la LFT lo prohíbe (art. 175).';
        }
        if ($ordinario > $tope * 60) {
            $alertas[] = 'La jornada ordinaria supera el tope de '.$tope.' h semanales de '.$inicio->year.'.';
        }

        return [
            'desde' => $inicio->toDateString(),
            'hasta' => $fin->toDateString(),
            'minutos_ordinarios' => $ordinario,
            'minutos_extra' => $extraTotal,
            'tope_semanal_horas' => $tope,
            'extra_dobles_min' => $dobles,
            'extra_triples_min' => $triples,
            'dias_con_extra' => $diasConExtra,
            'excede_tope_semanal' => $triples > 0,
            'excede_dias' => $diasConExtra > (int) $cfg['max_dias_con_extra'],
            'excede_diario' => $excedeDiario,
            'menor_con_extra' => $menorConExtra,
            'cumple' => $alertas === [],
            'alertas' => $alertas,
        ];
    }

    /**
     * Tope semanal del año. Para un año POSTERIOR al calendario se toma el más cercano
     * HACIA ATRÁS —2031 hereda el de 2030— en vez de inventar un default: la jornada
     * no vuelve a subir, y un número inventado sería peor que uno conservador.
     *
     * Para un año ANTERIOR a la tabla se toma el del PRIMER año tabulado (2026 → 48 h),
     * que es el tope que regía antes de la reforma. Tomar el mínimo de la columna
     * —40 h— haría que un periodo de 2025 saliera como infracción sin serlo, y el
     * registro de jornada tiene que dar la misma respuesta que daba entonces.
     */
    public function topeSemanalDe(int $anio): int
    {
        $tabla = config('jornada.semanal_por_anio', []);
        if (isset($tabla[$anio])) {
            return (int) $tabla[$anio];
        }
        if ($tabla === []) {
            return 48;
        }

        $anteriores = array_filter(array_keys($tabla), fn ($a) => $a <= $anio);

        return $anteriores
            ? (int) $tabla[max($anteriores)]
            : (int) $tabla[min(array_keys($tabla))];
    }

    /** Tolerancia de retardo: política de la casa, no ley. Se ajusta sin desplegar. */
    public function toleranciaMin(): int
    {
        return (int) Setting::get('personal_tolerancia_retardo_min', config('jornada.tolerancia_retardo_min', 10));
    }

    /**
     * Eventos del día. Se incluye la madrugada del día siguiente para no cortar en
     * seco los turnos que cruzan la medianoche — una cirugía que se alarga y el
     * personal de CEYE que cierra después son la razón por la que la ventana no
     * termina a las 24:00 en punto.
     */
    private function eventosDelDia(Employee $employee, Carbon $dia): Collection
    {
        return AttendanceEvent::where('employee_id', $employee->id)
            ->whereBetween('occurred_at', [$dia->copy(), $dia->copy()->addDay()->addHours(6)])
            ->orderBy('occurred_at')->orderBy('id')
            ->get();
    }

    /**
     * Primera entrada y última salida. Si solo hay una checada, NO se inventa la otra:
     * el día queda `incompleto` y alguien tiene que corregirlo — que es exactamente lo
     * que la autoridad espera ver documentado.
     *
     * @return array{0: ?Carbon, 1: ?Carbon}
     */
    private function emparejar(Collection $eventos): array
    {
        if ($eventos->isEmpty()) {
            return [null, null];
        }

        $entradas = $eventos->where('direction', 'in');
        $salidas = $eventos->where('direction', 'out');

        // Con dirección desconocida (aparatos que no distinguen) se usa el orden:
        // la primera del día abre y la última cierra.
        $entrada = $entradas->first()?->occurred_at ?? $eventos->first()?->occurred_at;
        $salida = $salidas->last()?->occurred_at;

        if (! $salida && $eventos->count() > 1) {
            $salida = $eventos->last()->occurred_at;
        }

        if ($salida && $entrada && $salida->lte($entrada)) {
            $salida = null;
        }

        return [$entrada, $salida];
    }

    private function retardo(?Carbon $entrada, $horario, Carbon $dia): int
    {
        if (! $entrada || ! $horario) {
            return 0;
        }

        $esperada = $dia->copy()->setTimeFromTimeString(substr((string) $horario->entrada, 0, 8));
        $tarde = $esperada->diffInMinutes($entrada, false);

        return $tarde > $this->toleranciaMin() ? (int) $tarde : 0;
    }

    /**
     * Precedencia de la clasificación:
     *   incidencia > descanso > pendiente > falta > incompleto > retardo > ok.
     */
    private function clasificar(?Carbon $entrada, ?Carbon $salida, $horario, ?Incidence $incidencia, int $retardo, Carbon $dia): string
    {
        // La incidencia MANDA: unas vacaciones no son una falta.
        if ($incidencia) {
            return 'incidencia';
        }

        if (! $horario) {
            // Sin horario para ese día de la semana: es descanso, no ausencia.
            return $entrada ? 'ok' : 'descanso';
        }

        if (! $entrada) {
            // UNA FALTA SE DECLARA CUANDO EL TURNO YA PASÓ, no antes.
            //
            // Sin esta comprobación, la pantalla marcaba «Falta» a los nueve empleados a las
            // 11:49 de la mañana y también en FECHAS FUTURAS: `/personal/asistencia` del día
            // 8 mostraba ocho faltas el día 4. Y no era sólo cosmético: el impreso
            // «Registro de jornada laboral (art. 132 LFT)» —que se entrega a la autoridad
            // laboral— imprimía «Falta · 1 falta(s)» del día en curso. Un documento con valor
            // probatorio afirmando una falta que todavía no ocurría.
            //
            // Para un turno vespertino 14–22 la pantalla habría dicho «Falta» toda la mañana.
            return $this->turnoTermino($horario, $dia) ? 'falta' : 'pendiente';
        }

        if (! $salida) {
            // Checó entrada y el turno no ha terminado: está trabajando, no le falta la
            // salida. «Incompleto» es un pendiente de corrección, y sólo lo es al cerrar.
            return $this->turnoTermino($horario, $dia) ? 'incompleto' : 'presente';
        }

        return $retardo > 0 ? 'retardo' : 'ok';
    }

    /**
     * ¿Ya terminó el turno de ese día?
     *
     * Un día futuro nunca terminó, y el de hoy termina a la hora de salida del horario (los
     * turnos que cruzan la medianoche salen «+1 día», y el `salida < entrada` lo detecta).
     */
    private function turnoTermino($horario, Carbon $dia): bool
    {
        $ahora = Carbon::now();

        if ($dia->isFuture()) {
            return false;
        }
        if ($dia->copy()->endOfDay()->lessThan($ahora)) {
            return true; // día ya cerrado: lo que no se checó, no se checó
        }

        $entrada = $dia->copy()->setTimeFromTimeString(substr((string) $horario->entrada, 0, 8));
        $salida = $dia->copy()->setTimeFromTimeString(substr((string) $horario->salida, 0, 8));
        if ($salida->lessThanOrEqualTo($entrada)) {
            $salida->addDay(); // turno nocturno: sale al día siguiente
        }

        return $ahora->greaterThan($salida);
    }
}
