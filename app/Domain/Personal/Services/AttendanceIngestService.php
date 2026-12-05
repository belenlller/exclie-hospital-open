<?php

namespace App\Domain\Personal\Services;

use App\Domain\Personal\RawPunch;
use App\Models\AttendanceDevice;
use App\Models\AttendanceEvent;
use App\Models\Employee;
use App\Models\EmployeeDeviceCredential;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * La ÚNICA puerta por la que entra una checada.
 *
 * Kiosco, ADMS, CSV y correcciones manuales construyen un `RawPunch` y lo entregan
 * aquí. Concentrarlo evita el problema que ya se pagó en otros módulos de la casa:
 * cuando la mecánica vive dentro de un controlador, cualquier otro camino la esquiva
 * y deja los datos mintiendo en silencio.
 *
 * Tres responsabilidades y ninguna más:
 *   1. DEDUPLICAR por `event_uid` — reenviar no duplica.
 *   2. RESOLVER de quién es la checada (por credencial del aparato).
 *   3. Guardar el evento crudo y pedir el recálculo del día DEL EVENTO.
 */
class AttendanceIngestService
{
    public function __construct(private readonly AttendanceCalcService $calc) {}

    /**
     * @return AttendanceEvent|null el evento guardado, o null si era duplicado
     */
    public function ingest(RawPunch $punch): ?AttendanceEvent
    {
        $uid = $punch->uid();

        // Idempotencia: si ya está, no se toca. Devolver null (y no el evento viejo)
        // deja que quien llama distinga "guardado" de "ya lo tenía".
        if (AttendanceEvent::where('event_uid', $uid)->exists()) {
            return null;
        }

        $employeeId = $punch->employeeId ?? $this->resolverEmpleado($punch);

        $evento = DB::transaction(function () use ($punch, $uid, $employeeId) {
            $evento = AttendanceEvent::create([
                'employee_id' => $employeeId,
                'device_id' => $punch->deviceId,
                'branch_id' => $punch->branchId,
                'occurred_at' => $punch->occurredAt,
                'direction' => $punch->direction,
                'source' => $punch->source,
                'event_uid' => $uid,
                'external_id' => $punch->externalId,
                'motivo' => $punch->motivo,
                'raw' => $punch->raw,
                'created_by' => $punch->createdBy,
            ]);

            if ($punch->deviceId) {
                AttendanceDevice::whereKey($punch->deviceId)->update(['last_seen_at' => now()]);
            }

            return $evento;
        });

        // El día se rehace desde los eventos; si el evento es RETROACTIVO, el día que
        // se recalcula es el SUYO, no el de hoy.
        if ($employeeId) {
            $this->calc->recalcularDia(
                Employee::find($employeeId),
                $punch->occurredAt->copy()->startOfDay(),
            );
        }

        return $evento;
    }

    /**
     * Checada del kiosco: el PIN identifica a la persona, igual que el PIN de cobro
     * identifica a quien cobra. Devuelve null si el PIN no corresponde a nadie
     * vigente EN ESA UNIDAD — y quien llama no debe revelar la diferencia.
     */
    public function empleadoPorPin(string $pin, int $branchId): ?Employee
    {
        return Employee::vigentes()
            ->where('pin', $pin)
            ->where('branch_id', $branchId)
            ->first();
    }

    /**
     * Alterna entrada/salida a partir de la última checada del día: la primera es
     * entrada, la siguiente salida, y así. Se le pregunta al DATO en vez de pedirle
     * al empleado que elija, que es donde se equivoca.
     */
    public function siguienteDireccion(Employee $employee, \DateTimeInterface $momento): string
    {
        $ultima = AttendanceEvent::where('employee_id', $employee->id)
            ->whereDate('occurred_at', $momento->format('Y-m-d'))
            ->orderByDesc('occurred_at')->orderByDesc('id')
            ->first();

        return $ultima && $ultima->direction === 'in' ? 'out' : 'in';
    }

    /**
     * ¿Es un doble toque en el lector? Dos checadas del mismo empleado separadas por
     * segundos no son dos jornadas. Se responde SIN crear evento.
     */
    public function esRebote(Employee $employee, \DateTimeInterface $momento): bool
    {
        $minutos = (int) config('jornada.minutos_antirrebote', 2);
        $ahora = Carbon::instance($momento);

        return AttendanceEvent::where('employee_id', $employee->id)
            ->where('occurred_at', '>', $ahora->copy()->subMinutes($minutos))
            ->where('occurred_at', '<=', $ahora)
            ->exists();
    }

    /**
     * Adopta los eventos que llegaron antes de que existiera el mapeo del aparato.
     *
     * Un evento sin dueño NO se tira: perder una checada es perder prueba de jornada.
     * Cuando se da de alta la credencial, los eventos viejos con ese `external_id`
     * encuentran a su empleado y los días afectados se recalculan.
     *
     * @return int eventos adoptados
     */
    public function adoptarHuerfanos(EmployeeDeviceCredential $credencial): int
    {
        $huerfanos = AttendanceEvent::huerfanos()
            ->where('device_id', $credencial->device_id)
            ->where('external_id', $credencial->external_id)
            ->get();

        if ($huerfanos->isEmpty()) {
            return 0;
        }

        AttendanceEvent::whereIn('id', $huerfanos->pluck('id'))
            ->update(['employee_id' => $credencial->employee_id]);

        $employee = Employee::find($credencial->employee_id);
        foreach ($huerfanos->pluck('occurred_at')->map(fn ($f) => $f->copy()->startOfDay())->unique() as $dia) {
            $this->calc->recalcularDia($employee, $dia);
        }

        return $huerfanos->count();
    }

    private function resolverEmpleado(RawPunch $punch): ?int
    {
        if (! $punch->deviceId || ! $punch->externalId) {
            return null;
        }

        return EmployeeDeviceCredential::where('device_id', $punch->deviceId)
            ->where('external_id', $punch->externalId)
            ->value('employee_id');
    }
}
