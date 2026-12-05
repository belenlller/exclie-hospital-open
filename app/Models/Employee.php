<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Expediente laboral. Entidad propia, NO una extensión de `users`: hay empleados sin
 * login (intendencia, camillería, circulante) y usuarios sin relación laboral
 * (médicos externos, dependencias).
 *
 * ⚠️ `nss`, `curp` y `rfc` son datos personales: mismo trato que la PHI del
 * expediente clínico — no imprimirlos en logs ni exponerlos donde no hagan falta.
 */
class Employee extends Model
{
    protected $fillable = [
        'branch_id', 'user_id', 'nombre', 'puesto', 'pin',
        'nss', 'curp', 'rfc',
        'fecha_ingreso', 'fecha_baja', 'motivo_baja', 'fecha_nacimiento',
        'activo', 'notas',
    ];

    /**
     * El PIN del kiosco no viaja al navegador. La pantalla solo necesita saber SI hay
     * PIN, no cuál es: es la credencial con la que se registra la jornada de esa
     * persona y una lista de personal abierta en el mostrador lo dejaría a la vista.
     */
    protected $hidden = ['pin'];

    /** Lo que la pantalla sí puede saber del PIN: si existe. */
    protected $appends = ['tiene_pin'];

    protected function casts(): array
    {
        return [
            'fecha_ingreso' => 'date',
            'fecha_baja' => 'date',
            'fecha_nacimiento' => 'date',
            'activo' => 'boolean',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function schedules(): HasMany
    {
        return $this->hasMany(EmployeeSchedule::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(AttendanceEvent::class);
    }

    public function days(): HasMany
    {
        return $this->hasMany(AttendanceDay::class);
    }

    public function incidences(): HasMany
    {
        return $this->hasMany(Incidence::class);
    }

    public function credentials(): HasMany
    {
        return $this->hasMany(EmployeeDeviceCredential::class);
    }

    /** ¿Tiene PIN de kiosco? Lo que sí puede ver la pantalla, en vez del PIN. */
    public function getTienePinAttribute(): bool
    {
        return filled($this->attributes['pin'] ?? null);
    }

    /** Horario vigente en una fecha (el historial existe justo para esto). */
    public function scheduleOn(\DateTimeInterface $fecha): ?EmployeeSchedule
    {
        $f = $fecha->format('Y-m-d');

        // `whereDate` en AMBOS extremos: el cast `date` guarda la fecha con hora, así
        // que comparar en crudo fallaría el DÍA en que arranca la vigencia — el
        // horario nuevo no aplicaría en su primer día.
        return $this->schedules()
            ->whereDate('vigente_desde', '<=', $f)
            ->where(fn ($q) => $q->whereNull('vigente_hasta')->orWhereDate('vigente_hasta', '>=', $f))
            ->orderByDesc('vigente_desde')
            ->first();
    }

    /**
     * Menor de 18 en la fecha dada. La LFT (art. 175) PROHÍBE horas extra a menores,
     * así que el motor de cálculo tiene que poder preguntarlo.
     */
    public function esMenorEn(\DateTimeInterface $fecha): bool
    {
        if (! $this->fecha_nacimiento) {
            return false;
        }

        return $this->fecha_nacimiento->diffInYears($fecha) < 18;
    }

    /** Alta y sin baja: quien debe checar. */
    public function scopeVigentes($query)
    {
        return $query->where('activo', true)->whereNull('fecha_baja');
    }
}
