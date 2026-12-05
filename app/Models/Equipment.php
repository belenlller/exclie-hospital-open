<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Equipo/sala físico (TAC, RM, RX, USG). Unidad de capacidad de la agenda:
 * cada equipo es una columna en la vista por recurso.
 */
class Equipment extends Model
{
    use HasFactory;

    // "equipment" es incontable: fijamos la tabla para no depender del pluralizador.
    protected $table = 'equipment';

    protected $fillable = [
        'branch_id',
        'modality_id',
        'name',
        'code',
        'manufacturer',
        'model',
        'ae_title',
        'ip_address',
        'dicom_port',
        'dicom_enabled',
        'mwl_enabled',
        'capacity',
        'sort_order',
        'active',
        // Biomédica (19-oct)
        'operating_room_id',
        'critical_for_or',
        'service_status',
        'out_of_service_since',
        'next_maintenance_on',
        'serial_number',
    ];

    protected function casts(): array
    {
        return [
            'capacity' => 'integer',
            'critical_for_or' => 'boolean',
            'out_of_service_since' => 'datetime',
            'next_maintenance_on' => 'date',
            'sort_order' => 'integer',
            'active' => 'boolean',
            'dicom_port' => 'integer',
            'dicom_enabled' => 'boolean',
            'mwl_enabled' => 'boolean',
        ];
    }

    public function operatingRoom(): BelongsTo
    {
        return $this->belongsTo(OperatingRoom::class);
    }

    public function isOutOfService(): bool
    {
        return $this->service_status === 'fuera_de_servicio';
    }

    /**
     * Equipos de PRIMERA NECESIDAD fuera de servicio en ese quirófano: mientras haya alguno,
     * el quirófano no admite cirugías (decisión del 19-oct). Un equipo que no es de primera
     * necesidad (p. ej. torre de endoscopia) no bloquea: solo se avisa.
     */
    public static function blockingRoom(?int $roomId)
    {
        return $roomId
            ? static::where('operating_room_id', $roomId)->where('critical_for_or', true)
                ->where('service_status', 'fuera_de_servicio')->where('active', true)->get()
            : collect();
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function modality(): BelongsTo
    {
        return $this->belongsTo(Modality::class);
    }

    public function studies(): HasMany
    {
        return $this->hasMany(Study::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('active', true);
    }
}
