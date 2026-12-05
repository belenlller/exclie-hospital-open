<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SurgicalTrayItem extends Model
{
    public const KINDS = ['instrumental' => 'Instrumental', 'consumible' => 'Consumible'];

    protected $fillable = ['surgical_tray_id', 'kind', 'material_id', 'quantity'];

    protected function casts(): array
    {
        return ['quantity' => 'float'];
    }

    public function tray(): BelongsTo
    {
        return $this->belongsTo(SurgicalTray::class, 'surgical_tray_id');
    }

    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class);
    }
}
