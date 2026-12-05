<?php

namespace App\Models;

use App\Models\Concerns\AppendOnlyClinicalRow;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Renglón del control de líquidos (ingreso o egreso) de un turno. */
class NursingFluidEntry extends Model
{
    use AppendOnlyClinicalRow;

    public const MUTABLE_AFTER_CREATE = ['voided_at', 'voided_by', 'void_reason'];

    public const SHIFTS = ['TM' => 'Matutino', 'TV' => 'Vespertino', 'TN' => 'Nocturno'];

    /** Renglones del papel (p. 12), en su orden. */
    public const CATEGORIES = [
        'ingreso' => [
            'via_oral' => 'Vía oral',
            'sonda' => 'Sonda',
            'hemoderivados' => 'Hemoderivados',
            'npt' => 'N.P.T.',
            'soluciones_iv' => 'Soluciones IV',
            'dilucion_medicamentos' => 'Dilución de medicamentos',
            'otros' => 'Otros',
        ],
        'egreso' => [
            'uresis' => 'Uresis',
            'evacuaciones' => 'Evacuaciones',
            'sangrado' => 'Sangrado',
            'vomito' => 'Vómito',
            'succion' => 'Succión',
            'drenes' => 'Drenes',
            'perdidas_insensibles' => 'Pérdidas insensibles',
            'otros' => 'Otros',
        ],
    ];

    protected $fillable = [
        'study_id', 'recorded_at', 'shift', 'direction', 'category', 'volume_ml', 'notes',
        'recorded_by', 'voided_at', 'voided_by', 'void_reason',
    ];

    protected function casts(): array
    {
        return [
            'recorded_at' => 'datetime',
            'voided_at' => 'datetime',
            'volume_ml' => 'integer',
        ];
    }

    /** Turno hospitalario de una hora: TM 07-13:59, TV 14-20:59, TN 21-06:59. */
    public static function shiftFor(CarbonInterface $at): string
    {
        $h = (int) $at->format('G');

        return $h >= 7 && $h < 14 ? 'TM' : ($h >= 14 && $h < 21 ? 'TV' : 'TN');
    }

    public function scopeValid(Builder $q): Builder
    {
        return $q->whereNull('voided_at');
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
