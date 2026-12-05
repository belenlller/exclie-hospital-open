<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Un día de la plantilla. `weekday`: 0 = domingo … 6 = sábado (criterio de Carbon). */
class ScheduleTemplateDay extends Model
{
    protected $fillable = ['template_id', 'weekday', 'entrada', 'salida', 'descanso_min'];

    public function template(): BelongsTo
    {
        return $this->belongsTo(ScheduleTemplate::class, 'template_id');
    }

    /**
     * Minutos de jornada esperada, ya descontado el descanso. Con cruce de medianoche:
     * una guardia que sale 20:00 → 06:00 no son horas negativas.
     */
    public function minutosEsperados(): int
    {
        [$he, $me] = array_map('intval', explode(':', substr((string) $this->entrada, 0, 5)));
        [$hs, $ms] = array_map('intval', explode(':', substr((string) $this->salida, 0, 5)));

        $ini = $he * 60 + $me;
        $fin = $hs * 60 + $ms;
        if ($fin <= $ini) {
            $fin += 24 * 60; // guardia que cruza medianoche
        }

        return max(0, $fin - $ini - (int) $this->descanso_min);
    }
}
