<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Plantilla semanal de horario, reutilizable entre empleados. */
class ScheduleTemplate extends Model
{
    protected $fillable = ['nombre', 'branch_id', 'activo'];

    protected function casts(): array
    {
        return ['activo' => 'boolean'];
    }

    public function days(): HasMany
    {
        return $this->hasMany(ScheduleTemplateDay::class, 'template_id')->orderBy('weekday');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
