<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Médico credencializado (§3 de la spec de la clínica).
 *
 * Nació como catálogo de "médico que envía" para los impresos y creció al expediente del
 * médico: clasificación, datos generales, profesionales, bancarios y fiscales, más sus
 * documentos escaneados.
 *
 * 🔴 Los campos bancarios y fiscales son datos personales de terceros. Están en `$hidden` a
 * propósito: varias pantallas que existían antes de este módulo serializan el modelo COMPLETO
 * (`WorklistController` manda `Doctor::active()->get()` a la lista de trabajo), y sin esa
 * barrera la CLABE de los médicos habría empezado a viajar a la recepción el día que se
 * agregaron las columnas. Quien tiene permiso los ve porque el controlador los pide
 * explícitamente con `makeVisible`, no porque el modelo los suelte por default.
 */
class Doctor extends Model
{
    use HasFactory;

    /** Las 3 opciones de clasificación que pide el documento de la clínica. */
    public const TYPES = [
        'especialista' => 'Médico especialista',
        'general' => 'Médico general',
        'anestesiologo' => 'Anestesiólogo',
    ];

    /**
     * Campos que NO puede ver quien no tiene la vista `medicos.bancarios`.
     * Fuente única: la usan `$hidden`, el controlador (para mostrarlos o no) y la prueba
     * que verifica que no viajan. Si mañana se agrega otro dato de pago, se agrega AQUÍ.
     */
    public const CAMPOS_SENSIBLES = [
        'bank_name', 'bank_clabe', 'bank_account', 'bank_holder',
        'rfc', 'razon_social', 'regimen_fiscal', 'cp_fiscal',
        // La CURP llega desde el registro público (10-sep-2026) y es un identificador personal
        // del mismo peso que el RFC: se ve y se edita con la misma vista.
        'curp',
    ];

    protected $fillable = [
        'name',
        // Cuenta del sistema de este médico (firma H4, 2026-11-25): de aquí salen la cédula y la
        // especialidad de lo que firma con e.firma. La liga administración en Menú → Médicos.
        'user_id',
        'doctor_type',
        'professional_id',
        'curp',
        'credential_request_id',
        'signature_path',
        'specialty',
        'active',
        // ¿Renta consultorio en la clínica? Si sí, tiene agenda de consultorio (19-oct).
        'has_office',
        // Generales
        'email',
        'phone',
        'birth_date',
        'address',
        'notes',
        // Profesionales
        'specialty_license',
        'university',
        'council',
        'council_expires_on',
        // Bancarios (sensibles)
        'bank_name',
        'bank_clabe',
        'bank_account',
        'bank_holder',
        // Fiscales (sensibles)
        'rfc',
        'razon_social',
        'regimen_fiscal',
        'cp_fiscal',
    ];

    /** Ver el comentario de clase: la barrera por default, no la excepción. */
    protected $hidden = self::CAMPOS_SENSIBLES;

    protected $casts = [
        'active' => 'boolean',
        'has_office' => 'boolean',
        'birth_date' => 'date',
        'council_expires_on' => 'date',
    ];

    /** Cuenta del sistema con la que firma este médico (o null). */
    public function user(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function referredStudies(): HasMany
    {
        return $this->hasMany(Study::class, 'doctor_id');
    }

    /** Consultorios que renta (pueden ser compartidos con otros médicos). */
    public function consultingRooms(): BelongsToMany
    {
        return $this->belongsToMany(ConsultingRoom::class)->withTimestamps();
    }

    public function documents(): HasMany
    {
        return $this->hasMany(DoctorDocument::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('active', true);
    }

    /** Filtro de la lista por las 3 clasificaciones. Una clave desconocida no filtra nada. */
    public function scopeOfType(Builder $query, ?string $type): Builder
    {
        return $type && isset(self::TYPES[$type])
            ? $query->where('doctor_type', $type)
            : $query;
    }

    public function typeLabel(): string
    {
        return self::TYPES[$this->doctor_type] ?? self::TYPES['especialista'];
    }

    /**
     * ¿La certificación del consejo está vencida a la fecha dada?
     * `null` cuando no hay fecha capturada: "no sé" no es lo mismo que "está vigente".
     */
    public function certificacionVencida(?\DateTimeInterface $al = null): ?bool
    {
        if (! $this->council_expires_on) {
            return null;
        }

        return $this->council_expires_on->lt($al ?? now());
    }
}
