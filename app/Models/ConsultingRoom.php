<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Consultorio (catálogo white-label). Lo usan dos módulos sobre la MISMA tabla
 * (ver `2026_10_20_100000_unify_consulting_rooms_and_appointments`):
 *  · CONSULTA EXTERNA (OutpatientController): agenda del día con el ciclo de la cita.
 *  · AGENDAS (AppointmentController, del HIS base): cada consultorio es una agenda que comparten
 *    uno o más médicos del padrón (pivote `consulting_room_doctor`).
 */
class ConsultingRoom extends Model
{
    /**
     * Tope del catálogo desde Catálogos. En el HIS base son 10 consultorios en renta (decisión del
     * 19-oct de esa clínica); aquí es un hospital: el tope solo frena una captura desbocada.
     */
    public const MAX = 200;

    protected $fillable = ['branch_id', 'name', 'code', 'color', 'specialty', 'sort_order', 'active', 'notes'];

    protected function casts(): array
    {
        return ['active' => 'boolean', 'sort_order' => 'integer'];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function doctors(): BelongsToMany
    {
        return $this->belongsToMany(Doctor::class)->withTimestamps();
    }

    public function appointments(): HasMany
    {
        return $this->hasMany(Appointment::class);
    }

    public function scopeActive(Builder $q): Builder
    {
        return $q->where('active', true);
    }
}
