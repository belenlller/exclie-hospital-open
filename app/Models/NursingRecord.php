<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Hoja de enfermería por turno: signos, MAR, balance de líquidos, escalas. */
class NursingRecord extends Model
{
    protected $fillable = [
        'study_id', 'nurse_id', 'shift', 'vitals', 'meds_administered',
        'liquids', 'scales', 'intraop', 'short_stay', 'observations',
    ];

    protected function casts(): array
    {
        return [
            'vitals' => 'array',
            'meds_administered' => 'array',
            'liquids' => 'array',
            'scales' => 'array',
            'intraop' => 'array',
            'short_stay' => 'array',
        ];
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function nurse(): BelongsTo
    {
        return $this->belongsTo(User::class, 'nurse_id');
    }
}
