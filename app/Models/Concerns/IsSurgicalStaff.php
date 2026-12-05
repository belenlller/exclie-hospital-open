<?php

namespace App\Models\Concerns;

use App\Models\Branch;
use App\Models\Doctor;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Comportamiento común de los catálogos de personal quirúrgico (cirujanos, anestesiólogos,
 * enfermeras). Tablas separadas, esquema y lógica compartidos.
 */
trait IsSurgicalStaff
{
    public function initializeIsSurgicalStaff(): void
    {
        $this->mergeFillable([
            'user_id', 'branch_id', 'doctor_id', 'name', 'professional_id', 'specialty', 'active', 'signature_path',
        ]);
        $this->mergeCasts(['active' => 'boolean']);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * Expediente credencializado de esta persona, cuando lo tiene (Menú → Médicos).
     *
     * Opcional a propósito: el equipo quirúrgico se puede armar antes de credencializar a
     * nadie, y una enfermera instrumentista no tiene por qué llevar expediente de médico.
     * Cuando existe, es de donde salen la cédula de especialidad y la vigencia de la
     * certificación — datos que el catálogo quirúrgico no guarda.
     */
    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class);
    }

    public function scopeActive($query)
    {
        return $query->where('active', true);
    }
}
