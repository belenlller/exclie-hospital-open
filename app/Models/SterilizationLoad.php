<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Carga de esterilización (CEYE): autoclave, ciclo, indicadores y estado.
 * Trazabilidad carga→estudio: si un indicador biológico falla, se sabe
 * exactamente qué procedimientos usaron instrumental de esa carga.
 */
class SterilizationLoad extends Model
{
    public const STATUSES = [
        'pendiente' => 'Pendiente',
        'conforme' => 'Conforme',
        'no_conforme' => 'No conforme',
    ];

    protected $fillable = [
        'warehouse_id', 'autoclave', 'cycle_number', 'load_date',
        'chemical_indicator', 'biological_indicator', 'status', 'notes', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'load_date' => 'datetime',
            'chemical_indicator' => 'boolean',
            'biological_indicator' => 'boolean',
        ];
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function studies(): BelongsToMany
    {
        return $this->belongsToMany(Study::class, 'sterilization_load_study')->withTimestamps();
    }

    /**
     * Las piezas de instrumental que iban en esta carga. Sin esto, una carga NO
     * CONFORME dice a qué pacientes contactar pero no qué instrumental reprocesar.
     */
    public function pieces(): BelongsToMany
    {
        return $this->belongsToMany(MaterialPiece::class, 'sterilization_load_piece')->withTimestamps();
    }

    /** Charolas que iban en esta carga (19-oct). */
    public function trays(): BelongsToMany
    {
        return $this->belongsToMany(SurgicalTray::class, 'sterilization_load_tray')->withTimestamps();
    }
}
