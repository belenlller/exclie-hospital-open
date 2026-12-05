<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Unidad de hemocomponente del Banco de Sangre (B9). */
class BloodUnit extends Model
{
    public const COMPONENTS = [
        'eritrocitos' => 'Concentrado eritrocitario',
        'plasma' => 'Plasma fresco congelado',
        'plaquetas' => 'Concentrado plaquetario',
        'crioprecipitado' => 'Crioprecipitado',
    ];

    public const STATUSES = [
        'disponible' => 'Disponible',
        'reservada' => 'Reservada',
        'transfundida' => 'Transfundida',
        'caducada' => 'Caducada',
    ];

    protected $fillable = [
        'component', 'blood_type', 'donor_code', 'collected_at', 'expires_at',
        'status', 'transfusion_request_id', 'notes',
    ];

    protected $casts = [
        'collected_at' => 'date',
        'expires_at' => 'date',
    ];

    protected $appends = ['component_label', 'status_label', 'days_to_expiry'];

    public function request(): BelongsTo
    {
        return $this->belongsTo(TransfusionRequest::class, 'transfusion_request_id');
    }

    public function getComponentLabelAttribute(): string
    {
        return self::COMPONENTS[$this->component] ?? $this->component;
    }

    public function getStatusLabelAttribute(): string
    {
        // La caducidad se DERIVA en lectura (no se cachea un estado vencido).
        if ($this->status === 'disponible' && $this->expires_at?->isPast()) {
            return self::STATUSES['caducada'];
        }

        return self::STATUSES[$this->status] ?? (string) $this->status;
    }

    public function getDaysToExpiryAttribute(): ?int
    {
        return $this->expires_at ? (int) now()->startOfDay()->diffInDays($this->expires_at, false) : null;
    }
}
