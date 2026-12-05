<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ArcoRequest extends Model
{
    protected $fillable = [
        'patient_id', 'requester_name', 'requester_contact', 'type',
        'details', 'status', 'resolution_notes', 'received_by', 'resolved_at',
    ];

    protected function casts(): array
    {
        return ['resolved_at' => 'datetime'];
    }

    public const TYPES = [
        'acceso' => 'Acceso',
        'rectificacion' => 'Rectificación',
        'cancelacion' => 'Cancelación',
        'oposicion' => 'Oposición',
    ];

    public const STATUSES = [
        'recibida' => 'Recibida',
        'en_proceso' => 'En proceso',
        'resuelta' => 'Resuelta',
        'rechazada' => 'Rechazada',
    ];

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }
}
