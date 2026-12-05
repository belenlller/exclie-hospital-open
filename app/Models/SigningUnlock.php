<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Ventana de firma abierta: la llave re-sellada con una llave que solo vive en la cookie del médico. */
class SigningUnlock extends Model
{
    use HasUuids;

    protected $fillable = ['user_id', 'certificate_id', 'session_hash', 'sealed_key', 'nonce', 'expires_at', 'revoked_at', 'ip', 'user_agent'];

    protected $hidden = ['sealed_key', 'nonce'];

    protected $casts = ['expires_at' => 'datetime', 'revoked_at' => 'datetime'];
}
