<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Modality extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'code',
        'active',
        'retired_at',
    ];

    protected $casts = [
        'active' => 'boolean',
        'retired_at' => 'datetime',
    ];

    public function studyTypes(): HasMany
    {
        return $this->hasMany(StudyType::class);
    }

    /** Equipos (agenda) que cuelgan de esta modalidad/departamento. */
    public function equipment(): HasMany
    {
        return $this->hasMany(Equipment::class);
    }
}
