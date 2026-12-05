<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Laravel\Scout\Searchable;

class Patient extends Model
{
    use HasFactory;
    use Searchable; // Búsqueda vía Scout (Meilisearch en prod, database como fallback)

    // Exponer accesores derivados en la serialización a Inertia/JSON.
    protected $appends = ['full_name', 'age'];

    /** Grupo sanguíneo y factor RH (Ficha de Identificación de la clínica). */
    public const BLOOD_TYPES = ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'];

    protected $fillable = [
        'first_name',
        'paternal_last_name',
        'maternal_last_name',
        'gender',
        'curp',
        'birth_date',
        'state',
        'municipality',
        'address',
        'phone_primary',
        'phone_secondary',
        'occupation',
        'civil_status',
        'blood_type',
        'email',
        'referred_by',
        'medical_history',
    ];

    protected $casts = [
        'birth_date' => 'date',
        'medical_history' => 'array', // Auto JSON cast
    ];

    public function studies(): HasMany
    {
        return $this->hasMany(Study::class);
    }

    public function allergies(): HasMany
    {
        return $this->hasMany(PatientAllergy::class);
    }

    public function antecedents(): HasMany
    {
        return $this->hasMany(PatientAntecedent::class);
    }

    public function clinicalNotes(): HasMany
    {
        return $this->hasMany(ClinicalNote::class);
    }

    public function clinicalFiles(): HasMany
    {
        return $this->hasMany(ClinicalFile::class);
    }

    public function auditLogs(): HasMany
    {
        return $this->hasMany(AuditLog::class);
    }

    /**
     * M6 · Tarjeta Cliente Frecuente: UNA por paciente, ligada por expediente.
     * El saldo NO vive aquí: sale de la suma de sus movimientos.
     */
    public function loyaltyCard(): HasOne
    {
        return $this->hasOne(LoyaltyCard::class);
    }

    protected function fullName(): Attribute
    {
        return Attribute::make(
            get: fn () => trim("{$this->first_name} {$this->paternal_last_name} {$this->maternal_last_name}")
        );
    }

    /** Edad en años cumplidos, derivada de birth_date (null si no hay fecha). */
    protected function age(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->birth_date ? $this->birth_date->age : null
        );
    }

    /**
     * Sexo normalizado para los rangos de referencia del LIS ('M'/'F'/'any').
     * `gender` es texto libre en el expediente; aquí se reduce a la población
     * del rango sin inventar: desconocido → 'any' (rango neutro).
     */
    public function sexCode(): string
    {
        $initial = strtoupper(substr(trim((string) $this->gender), 0, 1));

        return match ($initial) {
            'M' => 'M',
            'F' => 'F',
            default => 'any',
        };
    }

    /**
     * Edad en DÍAS a una fecha dada (por defecto, ahora) — insumo de la bandera
     * fuera-de-rango del LIS: la edad al MEDIR, no la de hoy, para que la bandera
     * histórica sea reproducible. Null si no hay fecha de nacimiento.
     */
    public function ageInDaysAt(?\DateTimeInterface $at = null): ?int
    {
        if ($this->birth_date === null) {
            return null;
        }

        $at = $at !== null ? \Illuminate\Support\Carbon::parse($at) : \Illuminate\Support\Carbon::now();

        // diffInDays con $at anterior al nacimiento (dato corrupto) daría un
        // positivo espurio; se acota a >= 0 explícito.
        return (int) max(0, $this->birth_date->diffInDays($at, false));
    }

    /**
     * Documento que se indexa en el motor de búsqueda. Sólo campos buscables
     * (texto): el resto (edad, conteo de estudios) se calcula al hidratar el modelo.
     */
    public function toSearchableArray(): array
    {
        // Sólo columnas REALES y de texto: el engine `database` (fallback de prod)
        // hace LIKE sobre cada clave, así que no puede incluir accesores como
        // full_name. Meilisearch matchea igual a través de los campos de nombre.
        return [
            'first_name' => $this->first_name,
            'paternal_last_name' => $this->paternal_last_name,
            'maternal_last_name' => $this->maternal_last_name,
            'email' => $this->email,
            'phone_primary' => $this->phone_primary,
            'phone_secondary' => $this->phone_secondary,
        ];
    }
}
