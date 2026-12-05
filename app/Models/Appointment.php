<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Cita de consultorio. UNA tabla para los dos módulos que la usan (ver
 * `2026_10_20_100000_unify_consulting_rooms_and_appointments`):
 *
 *  · CONSULTA EXTERNA (OutpatientController). Ciclo: programada →
 *    confirmada → espera (llegada) → consulta (inicia; se crea el episodio Study) → atendida;
 *    salidas laterales: no_acudio / cancelada. El tiempo de espera se deriva de
 *    arrived_at → started_at, nunca se captura a mano. Tiempo: `scheduled_at` + `duration_min`.
 *  · AGENDAS (AppointmentController, del HIS base). La cita solo APARTA el horario de un médico
 *    del padrón (`doctor_id`) en un consultorio, con expediente o solo nombre de contacto.
 *    Estados propios: llego / no_asistio. Tiempo: `starts_at` / `ends_at`.
 *
 * Los dos pares de tiempo se mantienen sincronizados al guardar (`saving`), así los choques
 * de agenda (AgendaConflicts) ven también las citas de Consulta Externa y el tablero del día
 * ve las de Agendas.
 */
class Appointment extends Model
{
    public const STATUSES = [
        'programada' => 'Programada',
        'confirmada' => 'Confirmada',
        'espera' => 'En espera',
        'llego' => 'Llegó',
        'consulta' => 'En consulta',
        'atendida' => 'Atendida',
        'no_acudio' => 'No acudió',
        'no_asistio' => 'No asistió',
        'cancelada' => 'Cancelada',
    ];

    /** Estados en los que la cita sigue viva en el tablero del día (Consulta Externa). */
    public const OPEN_STATUSES = ['programada', 'confirmada', 'espera', 'llego', 'consulta'];

    /** Estados que ya no ocupan el horario (Agendas). */
    public const FREE_STATUSES = ['cancelada', 'no_asistio', 'no_acudio'];

    protected $fillable = [
        'branch_id', 'patient_id', 'consulting_room_id', 'appointment_type_id', 'study_type_id',
        'attending_id', 'doctor_id', 'payer_id', 'study_id', 'status',
        'scheduled_at', 'duration_min', 'starts_at', 'ends_at',
        'arrived_at', 'started_at', 'finished_at',
        'contact_name', 'contact_phone', 'reason', 'observations', 'notes',
        'cancel_reason', 'cancellation_reason', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'scheduled_at' => 'datetime',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'arrived_at' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (Appointment $a) {
            // Agendas escribe starts_at/ends_at; Consulta Externa, scheduled_at/duration_min.
            if ($a->isDirty(['starts_at', 'ends_at']) && $a->starts_at) {
                $a->scheduled_at = $a->starts_at;
                if ($a->ends_at) {
                    $a->duration_min = max(1, (int) $a->starts_at->diffInMinutes($a->ends_at));
                }
            } elseif ($a->scheduled_at && ($a->isDirty(['scheduled_at', 'duration_min']) || ! $a->starts_at)) {
                $a->starts_at = $a->scheduled_at;
                $a->ends_at = Carbon::parse($a->scheduled_at)->addMinutes((int) ($a->duration_min ?: 30));
            }
            if ($a->duration_min === null) {
                $a->duration_min = 30;
            }
        });
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function consultingRoom(): BelongsTo
    {
        return $this->belongsTo(ConsultingRoom::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function appointmentType(): BelongsTo
    {
        return $this->belongsTo(AppointmentType::class);
    }

    /**
     * Servicio del catálogo que se cobrará (M1): SIEMPRE de consultorio
     * (`is_qx = false`). Lo quirúrgico se programa en AgendaQX, no aquí.
     */
    public function studyType(): BelongsTo
    {
        return $this->belongsTo(StudyType::class);
    }

    /** Médico tratante como USUARIO del sistema (Consulta Externa). */
    public function attending(): BelongsTo
    {
        return $this->belongsTo(User::class, 'attending_id');
    }

    /** Médico del padrón credencializado que renta el consultorio (Agendas). */
    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class);
    }

    public function payer(): BelongsTo
    {
        return $this->belongsTo(Payer::class);
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function scopeOpen(Builder $q): Builder
    {
        return $q->whereIn('status', self::OPEN_STATUSES);
    }

    public function scopeOccupying(Builder $q): Builder
    {
        return $q->whereNotIn('status', self::FREE_STATUSES);
    }

    /** Nombre a mostrar: el del expediente o el de contacto. */
    public function displayName(): string
    {
        return $this->patient?->fullName ?: ($this->contact_name ?: 'Sin nombre');
    }

    public function getFolioAttribute(): string
    {
        return 'CIT-'.str_pad((string) $this->id, 5, '0', STR_PAD_LEFT);
    }

    public function getStatusLabelAttribute(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    /** Minutos de espera: llegada → inicio de consulta (o corte actual si sigue esperando). */
    public function getWaitMinutesAttribute(): ?int
    {
        if (! $this->arrived_at) {
            return null;
        }
        $until = $this->started_at ?? ($this->status === 'espera' ? now() : null);

        return $until ? (int) $this->arrived_at->diffInMinutes($until) : null;
    }
}
