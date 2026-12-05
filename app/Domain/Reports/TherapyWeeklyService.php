<?php

namespace App\Domain\Reports;

use App\Models\TherapySession;
use Carbon\Carbon;

/**
 * REPORTE SEMANAL DE TERAPIAS DE REHABILITACIÓN (especificación de la clínica, §3).
 *
 * Lo que la clínica pidió, literal: «agenda con reporte semanal de cuántas asistieron y qué
 * terapia se dio». Son dos preguntas y este servicio contesta las dos sin mezclarlas:
 *
 *  · CUÁNTAS ASISTIERON — se cuenta `attended_at IS NOT NULL`, no el número de citas.
 *    Citada y asistida son cosas distintas; contarlas juntas infla el reporte con las
 *    faltantes y vuelve inútil el único número que el consultorio mira.
 *  · QUÉ TERAPIA SE DIO — desglose por tipo del catálogo (`therapy_types`).
 *
 * POR QUÉ NO ES UN REPORTE DE DINERO. No pasa por `SabanaService`: una sesión de terapia no
 * tiene precio, honorario ni IVA en este modelo. Por eso tampoco honra los filtros de
 * dependencia, médico responsable, forma de pago o estatus del procedimiento — no significan
 * nada aquí. Los que SÍ aplica son unidad (scoping duro), rango y paciente, y la pantalla lo
 * dice en voz alta en vez de dejar que un filtro heredado del reporte anterior devuelva cero
 * filas sin explicar por qué (la lección de «Sin médico que envía»).
 *
 * LA SEMANA SE ARMA EN PHP, NO EN SQL. `strftime('%W')` (SQLite) y `WEEK()` (MySQL) ni son la
 * misma función ni empiezan la semana el mismo día: un agrupamiento hecho en SQL pasaría las
 * pruebas locales y sería un 500 —o peor, un número distinto— en la nube. Aquí la semana ISO
 * (lunes a domingo) la calcula Carbon, igual que el resumen por mes de `sinmedico`.
 */
class TherapyWeeklyService
{
    /** @return array<string,mixed> */
    public function build(ReportFilters $filters, ?int $therapyTypeId = null, ?\App\Models\User $viewer = null): array
    {
        $sessions = TherapySession::query()
            ->with([
                'patient:id,first_name,paternal_last_name,maternal_last_name,phone_primary',
                'therapyType:id,name',
                'therapist:id,name',
                'study:id,branch_id,patient_id',
                'study.branch:id,name',
            ])
            // Rango con `whereDate` en LOS DOS extremos (scope del modelo): `scheduled_at` es
            // DATETIME y un `<= 'Y-m-d'` a secas perdería el último día del rango completo.
            ->inRange($filters->startDate, $filters->endDate)
            // Scoping por UNIDAD: viaja por el procedimiento, que es de quien es la sesión.
            ->when($filters->branchId, fn ($q, $b) => $q->whereHas('study', fn ($s) => $s->where('branch_id', $b)))
            ->when($therapyTypeId, fn ($q, $t) => $q->where('therapy_type_id', $t))
            // Alcance por OBJETO de quien mira (revisión 2026-11-25): los procedimientos que su
            // puesto alcanza, más las sesiones que dio como terapeuta.
            ->when($viewer, fn ($q) => $q->where(fn ($w) => $w
                ->whereHas('study', fn ($s) => \App\Policies\StudyPolicy::constrain($s, $viewer))
                ->when(\App\Policies\StudyPolicy::onlyAssigned($viewer), fn ($w2) => $w2->orWhere('therapist_user_id', $viewer->id))))
            ->when($filters->patientQuery !== '', fn ($q) => $q->whereHas(
                'patient',
                fn ($p) => $p->where(fn ($w) => $w
                    ->where('first_name', 'like', $this->like($filters->patientQuery))
                    ->orWhere('paternal_last_name', 'like', $this->like($filters->patientQuery))
                    ->orWhere('maternal_last_name', 'like', $this->like($filters->patientQuery)))
            ))
            ->orderBy('scheduled_at')
            ->get();

        $rows = $sessions->map(fn (TherapySession $s) => [
            'id' => (int) $s->id,
            'study_id' => (int) $s->study_id,
            'patient_id' => (int) $s->patient_id,
            'patient' => $this->patientName($s),
            'phone' => (string) ($s->patient?->phone_primary ?? ''),
            'therapy' => $s->therapyType?->name ?? '—',
            'therapy_type_id' => (int) $s->therapy_type_id,
            'session_number' => (int) $s->session_number,
            'date' => $s->scheduled_at?->toDateString(),
            // Hora formateada en el SERVIDOR: el cliente no reinterpreta zonas horarias.
            'time' => $s->scheduled_at?->format('H:i'),
            'attended' => $s->attended_at !== null,
            'attended_time' => $s->attended_at?->format('H:i'),
            'therapist' => $s->therapist?->name ?? '—',
            'branch' => $s->study?->branch?->name ?? '—',
            'notes' => trim((string) $s->notes),
        ])->values()->all();

        return [
            'period' => "{$filters->startDate} a {$filters->endDate}",
            'rows' => $rows,
            'byWeek' => $this->byWeek($rows),
            'byType' => $this->byType($rows),
            'agenda' => $this->agenda($rows),
            // La gráfica va cronológica de izquierda a derecha (así se lee una tendencia),
            // al revés que la tabla, y acotada a 12 semanas como el resto del módulo.
            'chart' => array_map(
                fn (array $w) => ['label' => $w['short_label'], 'value' => $w['attended'], 'amount' => 0],
                array_reverse(array_slice($this->byWeek($rows), 0, 12))
            ),
            'totals' => $this->totals($rows),
        ];
    }

    /**
     * Resumen por SEMANA ISO (lunes a domingo), la más reciente primero — que es como lo lee
     * el consultorio: «¿cómo nos fue la semana pasada?».
     *
     * @param  list<array<string,mixed>>  $rows
     */
    private function byWeek(array $rows): array
    {
        $buckets = [];
        foreach ($rows as $r) {
            if (! $r['date']) {
                continue;
            }
            $monday = Carbon::parse($r['date'])->startOfWeek(Carbon::MONDAY);
            $key = $monday->toDateString();
            $buckets[$key] ??= [
                'period' => $key,
                'week_start' => $key,
                'week_end' => $monday->copy()->endOfWeek(Carbon::SUNDAY)->toDateString(),
                'label' => $this->weekLabel($monday),
                'short_label' => $monday->format('d/m'),
                'sessions' => 0, 'attended' => 0, 'missed' => 0,
                '_patients' => [], '_types' => [],
            ];
            $buckets[$key]['sessions']++;
            $r['attended'] ? $buckets[$key]['attended']++ : $buckets[$key]['missed']++;
            // Pacientes DISTINTAS: la que viene tres veces en la semana es UNA paciente.
            if ($r['attended']) {
                $buckets[$key]['_patients'][$r['patient_id']] = true;
                $buckets[$key]['_types'][$r['therapy']] = ($buckets[$key]['_types'][$r['therapy']] ?? 0) + 1;
            }
        }

        krsort($buckets);

        return array_values(array_map(function (array $b) {
            arsort($b['_types']);
            $b['patients'] = count($b['_patients']);
            $b['types'] = array_map(
                fn ($name, $count) => ['name' => $name, 'attended' => $count],
                array_keys($b['_types']),
                array_values($b['_types'])
            );
            unset($b['_patients'], $b['_types']);

            return $b;
        }, $buckets));
    }

    /**
     * QUÉ TERAPIA SE DIO: desglose por tipo del catálogo.
     *
     * @param  list<array<string,mixed>>  $rows
     */
    private function byType(array $rows): array
    {
        $buckets = [];
        foreach ($rows as $r) {
            $name = $r['therapy'];
            $buckets[$name] ??= ['name' => $name, 'sessions' => 0, 'attended' => 0, 'missed' => 0, '_patients' => []];
            $buckets[$name]['sessions']++;
            if ($r['attended']) {
                $buckets[$name]['attended']++;
                $buckets[$name]['_patients'][$r['patient_id']] = true;
            } else {
                $buckets[$name]['missed']++;
            }
        }

        $out = array_values(array_map(function (array $b) {
            $b['patients'] = count($b['_patients']);
            unset($b['_patients']);

            return $b;
        }, $buckets));

        usort($out, fn ($a, $b) => [$b['attended'], $b['sessions']] <=> [$a['attended'], $a['sessions']]);

        return $out;
    }

    /**
     * LA AGENDA: día por día, con la hora ya formateada en el servidor.
     *
     * Es la misma lista que el consultorio usa para saber a quién espera mañana, así que sale
     * en orden cronológico ascendente (al revés del resumen semanal, que se lee hacia atrás).
     *
     * @param  list<array<string,mixed>>  $rows
     */
    private function agenda(array $rows): array
    {
        $days = [];
        foreach ($rows as $r) {
            if (! $r['date']) {
                continue;
            }
            $days[$r['date']] ??= [
                'date' => $r['date'],
                'label' => $this->dayLabel(Carbon::parse($r['date'])),
                'sessions' => 0, 'attended' => 0, 'rows' => [],
            ];
            $days[$r['date']]['sessions']++;
            $r['attended'] && $days[$r['date']]['attended']++;
            $days[$r['date']]['rows'][] = $r;
        }

        ksort($days);

        return array_values($days);
    }

    /** @param  list<array<string,mixed>>  $rows */
    private function totals(array $rows): array
    {
        $attended = array_values(array_filter($rows, fn ($r) => $r['attended']));

        return [
            'sessions' => count($rows),
            'attended' => count($attended),
            'missed' => count($rows) - count($attended),
            // «Cuántas PACIENTES asistieron»: distintas, no sesiones.
            'patients' => count(array_unique(array_column($attended, 'patient_id'))),
            'patients_scheduled' => count(array_unique(array_column($rows, 'patient_id'))),
            'types' => count(array_unique(array_column($attended, 'therapy'))),
            'weeks' => count($this->byWeek($rows)),
            'attendance_rate' => $rows ? round(count($attended) / count($rows) * 100, 1) : 0.0,
        ];
    }

    /** «Semana del 24 al 30 de agosto 2026» — armada en el SERVIDOR, no en la vista. */
    private function weekLabel(Carbon $monday): string
    {
        $sunday = $monday->copy()->endOfWeek(Carbon::SUNDAY);
        $mesIni = self::MESES[$monday->format('m')];
        $mesFin = self::MESES[$sunday->format('m')];

        return $monday->format('m') === $sunday->format('m')
            ? "Semana del {$monday->day} al {$sunday->day} de {$mesFin} {$sunday->year}"
            : "Semana del {$monday->day} de {$mesIni} al {$sunday->day} de {$mesFin} {$sunday->year}";
    }

    /** «Martes 25 de agosto de 2026». */
    private function dayLabel(Carbon $day): string
    {
        $dias = ['Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado', 'Domingo'];

        return $dias[$day->dayOfWeekIso - 1].' '.$day->day.' de '.self::MESES[$day->format('m')].' de '.$day->year;
    }

    private const MESES = [
        '01' => 'enero', '02' => 'febrero', '03' => 'marzo', '04' => 'abril',
        '05' => 'mayo', '06' => 'junio', '07' => 'julio', '08' => 'agosto',
        '09' => 'septiembre', '10' => 'octubre', '11' => 'noviembre', '12' => 'diciembre',
    ];

    /** Apellidos, Nombre — el mismo orden con el que la sábana pinta al paciente. */
    private function patientName(TherapySession $s): string
    {
        $p = $s->patient;
        if (! $p) {
            return '—';
        }
        $apellidos = trim(implode(' ', array_filter([$p->paternal_last_name, $p->maternal_last_name])));

        return trim(implode(', ', array_filter([$apellidos, trim((string) $p->first_name)]))) ?: '—';
    }

    /** Patrón LIKE con los comodines del usuario escapados (no son operadores). */
    private function like(string $q): string
    {
        return '%'.str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $q).'%';
    }
}
