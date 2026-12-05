<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Empleado ↔ identificador dentro del aparato.
 *
 * ⚠️ Aquí NO hay biometría: la plantilla de huella o rostro vive en el equipo y el
 * sistema solo guarda el número con el que el aparato la nombra. Guardar biometría
 * propia la vuelve dato personal SENSIBLE bajo la LFPDPPP y arrastra aviso de
 * privacidad específico.
 */
class EmployeeDeviceCredential extends Model
{
    protected $fillable = ['employee_id', 'device_id', 'external_id'];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(AttendanceDevice::class, 'device_id');
    }
}
