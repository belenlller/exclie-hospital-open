<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Charola quirúrgica: un código para todo el set. Instrumental (vuelve a esterilizar) +
 * consumibles sugeridos (se cargan como renglones editables del consumo de la cirugía).
 */
class SurgicalTray extends Model
{
    public const STATUSES = [
        'disponible' => 'Disponible (estéril)',
        'en_uso' => 'En uso',
        'por_esterilizar' => 'Por esterilizar',
        'en_esterilizacion' => 'En esterilización',
        'fuera_de_servicio' => 'Fuera de servicio',
    ];

    protected $fillable = ['branch_id', 'code', 'name', 'description', 'status', 'last_sterilization_load_id', 'provisional', 'active', 'retired_at'];

    protected function casts(): array
    {
        return ['provisional' => 'boolean', 'active' => 'boolean', 'retired_at' => 'datetime'];
    }

    public function items(): HasMany
    {
        return $this->hasMany(SurgicalTrayItem::class);
    }

    public function lastLoad(): BelongsTo
    {
        return $this->belongsTo(SterilizationLoad::class, 'last_sterilization_load_id');
    }

    public function studies(): BelongsToMany
    {
        return $this->belongsToMany(Study::class, 'study_tray')->withPivot('sterilization_load_id', 'added_by')->withTimestamps();
    }

    public function loads(): BelongsToMany
    {
        return $this->belongsToMany(SterilizationLoad::class, 'sterilization_load_tray')->withTimestamps();
    }
}
