<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Equipment;
use App\Models\LogEntry;
use Illuminate\Support\Facades\Auth;

/**
 * La bitácora biomédica es la que dice si un equipo sirve. Al registrar una inspección con
 * resultado, el equipo cambia de estado:
 *   FUERA DE SERVICIO → `service_status = fuera_de_servicio` (bloquea su quirófano si es de
 *   primera necesidad). Apto / apto con observaciones → vuelve a `operativo`.
 * La próxima fecha de mantenimiento también se toma de aquí.
 */
final class BiomedicalStatus
{
    public static function apply(LogEntry $entry): void
    {
        $insp = $entry->inspection;
        if (! $entry->equipment_id || ! is_array($insp)) {
            return;
        }
        $eq = Equipment::find($entry->equipment_id);
        if (! $eq) {
            return;
        }

        $antes = $eq->service_status;
        $cambios = [];
        if (($insp['result'] ?? null) === 'fuera_servicio') {
            $cambios['service_status'] = 'fuera_de_servicio';
            $cambios['out_of_service_since'] = $eq->out_of_service_since ?? $entry->logged_at ?? now();
        } elseif (in_array($insp['result'] ?? null, ['apto', 'apto_obs'], true)) {
            $cambios['service_status'] = 'operativo';
            $cambios['out_of_service_since'] = null;
        }
        if (! empty($insp['next_due'])) {
            $cambios['next_maintenance_on'] = $insp['next_due'];
        }
        if (! $cambios) {
            return;
        }
        $eq->update($cambios);

        if (isset($cambios['service_status']) && $cambios['service_status'] !== $antes) {
            AuditLog::create([
                'user_id' => Auth::id(),
                'action' => 'EQUIPMENT_SERVICE_STATUS',
                'description' => "Equipo «{$eq->name}» → ".($cambios['service_status'] === 'operativo' ? 'operativo' : 'FUERA DE SERVICIO')
                    ." (bitácora biomédica #{$entry->id})".($eq->critical_for_or && $eq->operating_room_id && $cambios['service_status'] !== 'operativo' ? ' · bloquea su quirófano' : ''),
                'model_type' => Equipment::class,
                'model_id' => $eq->id,
                'ip_address' => request()->ip(),
                'user_agent' => request()->userAgent(),
            ]);
        }
    }
}
