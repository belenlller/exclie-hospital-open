<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Alerta del sistema o manual entre usuarios. Destinatario: un usuario
 * (target_user_id), un rol completo (target_role) o todos (ambos null).
 */
class Alert extends Model
{
    public const SEVERITIES = ['info' => 'Información', 'warning' => 'Advertencia', 'critical' => 'Crítica'];

    protected $fillable = [
        'created_by', 'target_user_id', 'target_role', 'patient_id', 'study_id',
        'severity', 'kind', 'title', 'message', 'expires_at',
    ];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime'];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function reads(): HasMany
    {
        return $this->hasMany(AlertRead::class);
    }

    /** Alertas visibles para un usuario: dirigidas a él, a su rol o a todos; no expiradas. */
    public function scopeForUser(Builder $q, User $user): Builder
    {
        $role = $user->role?->value ?? (int) $user->role;

        return $q->where(function ($w) use ($user, $role) {
            $w->where('target_user_id', $user->id)
                ->orWhere('target_role', $role)
                ->orWhere(fn ($all) => $all->whereNull('target_user_id')->whereNull('target_role'));
        })->where(fn ($w) => $w->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }
}
