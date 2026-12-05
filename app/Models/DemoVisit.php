<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Una visita a la demostración: un navegador (cookie `demo_vid`) navegando sin más de
 * `demo_visits.idle_minutes` de silencio. La escribe `DemoVisitTracker`; la lee el panel
 * «Visitas a la demostración» (solo administrador).
 */
class DemoVisit extends Model
{
    protected $fillable = [
        'visitor_id', 'user_id', 'user_email', 'role', 'roles', 'ip', 'browser', 'os', 'device',
        'started_at', 'last_seen_at', 'logged_in_at', 'page_count', 'modules', 'documents',
    ];

    protected function casts(): array
    {
        return [
            'roles' => 'array',
            'modules' => 'array',
            'documents' => 'array',
            'started_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'logged_in_at' => 'datetime',
        ];
    }

    /** Visitas cuyo último movimiento ya pasó la retención configurada. */
    public function scopeExpired(Builder $query): Builder
    {
        return $query->where('last_seen_at', '<', now()->subDays(max(1, (int) config('demo_visits.retention_days', 90))));
    }

    /** Borra las visitas vencidas. Devuelve cuántas retiró. */
    public static function prune(): int
    {
        return static::query()->expired()->delete();
    }
}
