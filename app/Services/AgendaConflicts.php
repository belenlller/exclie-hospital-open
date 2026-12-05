<?php

namespace App\Services;

use App\Models\Appointment;
use App\Models\Surgeon;
use App\Models\Surgery;
use Carbon\Carbon;

/**
 * Choques entre AGENDAS (consultorio ↔ consultorio ↔ quirófano). Decisión del 19-oct-2026:
 * una sola regla para todas las agendas.
 *
 *  · Un consultorio no recibe dos citas a la misma hora (aunque sean de médicos distintos:
 *    el consultorio es compartido).
 *  · Un médico no tiene dos citas a la vez, aunque sean en consultorios distintos.
 *  · Un médico no tiene consulta mientras está programado en una cirugía (como cirujano o
 *    ayudante) — y viceversa: AgendaQX consulta esto al programar.
 *
 * Traslape = `inicio < fin_ajeno AND fin > inicio_ajeno`: dos citas pegadas no chocan. Las
 * canceladas / no asistió no ocupan. El fin efectivo de una cirugía se calcula en PHP (ver
 * AgendaQxController::choquesDeAgenda: misma razón SQLite/MySQL).
 */
final class AgendaConflicts
{
    /** @return array<string, string> errores por campo */
    public static function forAppointment(int $roomId, int $doctorId, Carbon $start, Carbon $end, ?int $exceptId = null): array
    {
        $errores = [];
        $base = fn () => Appointment::query()->occupying()
            ->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))
            ->where('starts_at', '<', $end)->where('ends_at', '>', $start)
            ->with('patient', 'doctor:id,name', 'consultingRoom:id,name');

        if ($c = $base()->where('consulting_room_id', $roomId)->first()) {
            $errores['consulting_room_id'] = "El consultorio ya está ocupado a esa hora: cita de {$c->doctor?->name} ({$c->starts_at->format('H:i')}–{$c->ends_at->format('H:i')}).";
        }
        if ($c = $base()->where('doctor_id', $doctorId)->first()) {
            $errores['doctor_id'] = "El médico ya tiene otra cita a esa hora en {$c->consultingRoom?->name} ({$c->starts_at->format('H:i')}–{$c->ends_at->format('H:i')}).";
        }
        if (! isset($errores['doctor_id']) && ($s = self::surgeryOfDoctor($doctorId, $start, $end))) {
            $errores['doctor_id'] = 'El médico está programado en quirófano a esa hora (cirugía de las '
                .$s->scheduled_start->format('H:i').'). No puede dar consulta al mismo tiempo.';
        }

        return $errores;
    }

    /** Cita de consultorio que estorba a una cirugía de este cirujano (por su expediente de médico). */
    public static function appointmentOfSurgeon(?int $surgeonId, Carbon $start, Carbon $end): ?Appointment
    {
        $doctorId = $surgeonId ? Surgeon::whereKey($surgeonId)->value('doctor_id') : null;
        if (! $doctorId) {
            return null;
        }

        return Appointment::query()->occupying()->where('doctor_id', $doctorId)
            ->where('starts_at', '<', $end)->where('ends_at', '>', $start)
            ->with('consultingRoom:id,name')->orderBy('starts_at')->first();
    }

    /** Cirugía (como cirujano o ayudante) del médico que traslapa con el intervalo. */
    public static function surgeryOfDoctor(int $doctorId, Carbon $start, Carbon $end): ?Surgery
    {
        $surgeonIds = Surgeon::where('doctor_id', $doctorId)->pluck('id');
        if ($surgeonIds->isEmpty()) {
            return null;
        }

        return Surgery::query()
            ->whereNotIn('status', ['cancelada', 'reprogramada'])
            ->where(fn ($q) => $q->whereIn('surgeon_id', $surgeonIds)
                ->orWhereIn('assistant_surgeon_id', $surgeonIds)
                ->orWhereIn('second_assistant_surgeon_id', $surgeonIds))
            ->where('scheduled_start', '<', $end)
            ->where('scheduled_start', '>', (clone $start)->subDay())
            ->orderBy('scheduled_start')
            ->get()
            ->first(function (Surgery $s) use ($start) {
                $fin = $s->scheduled_end ?: (clone $s->scheduled_start)->addMinutes($s->estimated_minutes ?: 60);

                return $fin->greaterThan($start);
            });
    }
}
