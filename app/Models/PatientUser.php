<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;

/**
 * Cuenta del PACIENTE en el portal (guard `patient`). No es personal: no tiene rol, vistas ni
 * capacidades, y la sesión `web` del personal no la reconoce. Solo ve su propio pre-registro.
 */
class PatientUser extends Authenticatable
{
    protected $fillable = ['name', 'email', 'password', 'last_login_at'];

    protected $hidden = ['password', 'remember_token'];

    protected $casts = [
        'password' => 'hashed',
        'last_login_at' => 'datetime',
    ];

    public function registration(): HasOne
    {
        return $this->hasOne(PatientRegistration::class);
    }

    /** El pre-registro de la cuenta; nace vacío con el alta. */
    public function registrationOrCreate(): PatientRegistration
    {
        return $this->registration()->firstOrCreate([], ['email' => $this->email]);
    }
}
