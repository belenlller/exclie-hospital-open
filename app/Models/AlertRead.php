<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Registro de lectura de una alerta por usuario. */
class AlertRead extends Model
{
    protected $fillable = ['alert_id', 'user_id', 'read_at'];

    protected function casts(): array
    {
        return ['read_at' => 'datetime'];
    }
}
