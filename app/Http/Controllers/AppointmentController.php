<?php

namespace App\Http\Controllers;

use App\Models\Appointment;
use App\Models\AuditLog;
use App\Models\ConsultingRoom;
use App\Services\AgendaConflicts;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/**
 * Citas de consultorio (Agendas, 19-oct-2026). La cita SOLO APARTA el horario de un médico en
 * un consultorio en renta: la consulta la lleva el médico en su propio sistema, así que aquí no
 * se abre estudio ni se cobra. Lo que sí se cuida es que nada se encime (AgendaConflicts).
 */
class AppointmentController extends Controller
{
    /** Agendas que un usuario puede dejar como predefinida. */
    public static function validAgenda(?string $agenda): bool
    {
        if (in_array($agenda, ['qx', 'consultorios', 'todas'], true)) {
            return true;
        }

        return (bool) preg_match('/^consultorio:(\d+)$/', (string) $agenda, $m)
            && ConsultingRoom::whereKey((int) $m[1])->exists();
    }

    /** Citas del rango visible como eventos del calendario (recurso = «c-{consultorio}»). */
    public function events(Request $request)
    {
        $data = $request->validate([
            'start' => 'required|date',
            'end' => 'required|date',
            'consulting_room_id' => 'nullable|integer',
            'branch_id' => 'nullable|integer',
        ]);
        $branchId = $request->user()->scopedBranch($data['branch_id'] ?? null);

        $citas = Appointment::with(['patient', 'doctor:id,name', 'consultingRoom:id,name,color'])
            ->where('starts_at', '<', Carbon::parse($data['end'])->endOfDay())
            ->where('ends_at', '>', Carbon::parse($data['start'])->startOfDay())
            ->when($data['consulting_room_id'] ?? null, fn ($q, $id) => $q->where('consulting_room_id', $id))
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->orderBy('starts_at')
            ->get();

        return response()->json($citas->map(fn (Appointment $a) => [
            'id' => 'cita-'.$a->id,
            'title' => $a->displayName(),
            'start' => $a->starts_at->toIso8601String(),
            'end' => $a->ends_at->toIso8601String(),
            'resourceIds' => ['c-'.$a->consulting_room_id],
            'extendedProps' => [
                'kind' => 'cita',
                'appointmentId' => $a->id,
                'patient' => $a->displayName(),
                'patientId' => $a->patient_id,
                'contactName' => $a->contact_name,
                'phone' => $a->patient?->phone_primary ?: $a->contact_phone,
                'procedure' => $a->reason ?: 'Consulta',
                'reason' => $a->reason,
                'notes' => $a->notes,
                'doctor' => $a->doctor?->name,
                'doctorId' => $a->doctor_id,
                'room' => $a->consultingRoom?->name,
                'consultingRoomId' => $a->consulting_room_id,
                'branchId' => $a->branch_id,
                'status' => Appointment::STATUSES[$a->status] ?? $a->status,
                'statusRaw' => $a->status,
            ],
        ])->values());
    }

    public function store(Request $request)
    {
        $data = $this->validar($request);
        [$start, $end] = $this->intervalo($data);

        if ($errores = AgendaConflicts::forAppointment((int) $data['consulting_room_id'], (int) $data['doctor_id'], $start, $end)) {
            return redirect()->back()->withErrors($errores);
        }

        $room = ConsultingRoom::findOrFail($data['consulting_room_id']);
        $cita = Appointment::create([
            'branch_id' => $room->branch_id,
            'consulting_room_id' => $room->id,
            'doctor_id' => $data['doctor_id'],
            'patient_id' => $data['patient_id'] ?? null,
            'contact_name' => ! empty($data['patient_id']) ? null : ($data['contact_name'] ?? null),
            'contact_phone' => ! empty($data['patient_id']) ? null : ($data['contact_phone'] ?? null),
            'reason' => $data['reason'] ?? null,
            'notes' => $data['notes'] ?? null,
            'starts_at' => $start,
            'ends_at' => $end,
            'status' => 'programada',
            'created_by' => Auth::id(),
        ]);
        $this->bitacora($request, 'APPOINTMENT_CREATE', $cita, 'Cita #'.$cita->id.' en '.$room->name.' el '.$start->format('d-m-Y H:i'));

        return redirect()->back()->with('success', 'Cita agendada.');
    }

    /** Reprogramar / corregir la cita (mismo control de choques, sin contarse a sí misma). */
    public function update(Request $request, Appointment $appointment)
    {
        $this->autorizarUnidad($request, $appointment);
        $data = $this->validar($request);
        [$start, $end] = $this->intervalo($data);

        if ($errores = AgendaConflicts::forAppointment((int) $data['consulting_room_id'], (int) $data['doctor_id'], $start, $end, $appointment->id)) {
            return redirect()->back()->withErrors($errores);
        }

        $room = ConsultingRoom::findOrFail($data['consulting_room_id']);
        $appointment->update([
            'branch_id' => $room->branch_id,
            'consulting_room_id' => $room->id,
            'doctor_id' => $data['doctor_id'],
            'patient_id' => $data['patient_id'] ?? null,
            'contact_name' => ! empty($data['patient_id']) ? null : ($data['contact_name'] ?? null),
            'contact_phone' => ! empty($data['patient_id']) ? null : ($data['contact_phone'] ?? null),
            'reason' => $data['reason'] ?? null,
            'notes' => $data['notes'] ?? null,
            'starts_at' => $start,
            'ends_at' => $end,
        ]);
        $this->bitacora($request, 'APPOINTMENT_UPDATE', $appointment, 'Cita #'.$appointment->id.' → '.$room->name.' '.$start->format('d-m-Y H:i'));

        return redirect()->back()->with('success', 'Cita actualizada.');
    }

    public function status(Request $request, Appointment $appointment)
    {
        $this->autorizarUnidad($request, $appointment);
        $data = $request->validate([
            'status' => ['required', Rule::in(array_keys(Appointment::STATUSES))],
            'cancellation_reason' => 'nullable|string|max:255|required_if:status,cancelada',
        ], ['cancellation_reason.required_if' => 'Escribe el motivo de la cancelación.']);

        // Reactivar una cita cancelada vuelve a ocupar el horario: se revisa que siga libre.
        if (in_array($appointment->status, Appointment::FREE_STATUSES, true) && ! in_array($data['status'], Appointment::FREE_STATUSES, true)) {
            if ($errores = AgendaConflicts::forAppointment($appointment->consulting_room_id, $appointment->doctor_id, $appointment->starts_at, $appointment->ends_at, $appointment->id)) {
                return redirect()->back()->withErrors($errores);
            }
        }

        $appointment->update([
            'status' => $data['status'],
            'cancellation_reason' => $data['status'] === 'cancelada' ? $data['cancellation_reason'] : $appointment->cancellation_reason,
        ]);
        $this->bitacora($request, 'APPOINTMENT_STATUS', $appointment, 'Cita #'.$appointment->id.' → '.Appointment::STATUSES[$data['status']]);

        return redirect()->back()->with('success', 'Cita: '.Appointment::STATUSES[$data['status']].'.');
    }

    /**
     * Revisión 2026-11-25: la cita se toca solo dentro del alcance de unidad de quien opera
     * (`User::scopedBranch()`), el mismo con el que se listan. Antes bastaba el número de la cita.
     */
    private function autorizarUnidad(Request $request, Appointment $appointment): void
    {
        $alcance = $request->user()->scopedBranch(null);
        abort_unless($alcance === null || (int) $appointment->branch_id === $alcance, 403, 'Esa cita es de otra unidad.');
    }

    /** Agenda con la que abre «Agendas» para este usuario. */
    public function setDefault(Request $request)
    {
        $data = $request->validate(['agenda' => 'required|string|max:40']);
        abort_unless(self::validAgenda($data['agenda']), 422, 'Agenda no válida.');
        $request->user()->forceFill(['default_agenda' => $data['agenda']])->save();

        return redirect()->back()->with('success', 'Listo: esta es tu agenda predefinida.');
    }

    private function validar(Request $request): array
    {
        return $request->validate([
            'consulting_room_id' => ['required', Rule::exists('consulting_rooms', 'id')->where('active', true)],
            // El médico tiene que rentar ESE consultorio (puede compartirlo con otros).
            'doctor_id' => ['required', 'integer', function ($attr, $value, $fail) use ($request) {
                $ok = \Illuminate\Support\Facades\DB::table('consulting_room_doctor')
                    ->where('consulting_room_id', $request->input('consulting_room_id'))
                    ->where('doctor_id', $value)->exists();
                if (! $ok) {
                    $fail('Ese médico no tiene asignado este consultorio (se asigna en Menú → Médicos).');
                }
            }],
            'patient_id' => 'nullable|exists:patients,id',
            'contact_name' => 'nullable|required_without:patient_id|string|max:160',
            'contact_phone' => 'nullable|string|max:30',
            'reason' => 'nullable|string|max:255',
            'notes' => 'nullable|string|max:2000',
            'starts_at' => 'required|date',
            'duration' => 'required|integer|min:5|max:480',
        ], [
            'contact_name.required_without' => 'Elige al paciente o escribe el nombre de contacto.',
            'consulting_room_id.exists' => 'Ese consultorio no está activo.',
        ]);
    }

    /** @return array{0: Carbon, 1: Carbon} */
    private function intervalo(array $data): array
    {
        $start = Carbon::parse($data['starts_at']);

        return [$start, (clone $start)->addMinutes((int) $data['duration'])];
    }

    private function bitacora(Request $request, string $action, Appointment $a, string $desc): void
    {
        AuditLog::create([
            'user_id' => Auth::id(), 'action' => $action, 'patient_id' => $a->patient_id,
            'description' => $desc, 'model_type' => Appointment::class, 'model_id' => $a->id,
            'ip_address' => $request->ip(), 'user_agent' => substr((string) $request->userAgent(), 0, 500),
        ]);
    }
}
