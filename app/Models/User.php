<?php

namespace App\Models;

use App\Enums\UserRole;
use App\Notifications\ResetPasswordNotification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    use HasFactory, Notifiable;

    protected $fillable = [
        'name',
        'email',
        'password',
        // `role` sigue en la tabla como CAMINO DE COMPATIBILIDAD (ver AccessProfileSeeder):
        // quien ya tiene `access_profile_id` no lo usa para nada de permisos.
        'role',
        'access_profile_id',
        'branch_id',
        'pin',
        'show_kpis',
        'dashboard_widgets',
        'active',
        // Cuenta sembrada para DEMOSTRACIÓN: deja de autenticar cuando la clínica declara
        // que su base tiene datos reales (`ClinicMode`).
        'is_demo',
        // Cédula profesional y firma digitalizada del médico (se estampan en el PDF de resultados)
        'professional_id',
        'signature_path',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        // El PIN identifica al cobrador en POS: no debe viajar en serializaciones masivas
        // (p. ej. la lista de usuarios de Catálogos). Settings lo proyecta explícitamente
        // solo para el admin.
        'pin',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role' => UserRole::class,
            'show_kpis' => 'boolean',
            'dashboard_widgets' => 'array',
            'active' => 'boolean',
            'is_demo' => 'boolean',
        ];
    }

    /**
     * Notificación de restablecimiento de contraseña en español
     * (reemplaza la plantilla en inglés del framework).
     */
    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new ResetPasswordNotification($token));
    }

    protected static function booted(): void
    {
        // Cambiar el perfil (o el rol) de alguien cambia lo que ve: se tira el memo de
        // permisos para que la siguiente pregunta no conteste con el mapa anterior.
        static::saved(fn () => \App\Support\ViewAccess::flush());
        static::deleted(fn () => \App\Support\ViewAccess::flush());
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * PERFIL DE ACCESO — la fuente de permisos desde el 2026-08-28. Mientras sea null, el
     * usuario se resuelve por el enum de roles (legado); en cuanto tiene perfil, el rol deja
     * de decidir nada.
     */
    public function accessProfile(): BelongsTo
    {
        return $this->belongsTo(AccessProfile::class, 'access_profile_id');
    }

    /** Etiqueta del puesto para la UI: el perfil si lo hay, si no la del rol legado. */
    public function profileLabel(): string
    {
        return $this->accessProfile?->name ?? ($this->role?->label() ?? 'Personal');
    }

    /**
     * ¿El usuario puede ver TODAS las unidades? (permiso de la matriz Roles y Plantillas:
     * scope.todas_unidades). Si no, queda casado a su unidad.
     */
    public function seesAllBranches(): bool
    {
        return \App\Support\ViewAccess::allows($this, 'scope.todas_unidades');
    }

    /**
     * Hospital Escuela: ¿ve TODOS los procedimientos o solo los que tiene asignados como radiólogo?
     * (permiso scope.todos_estudios). Maestro/residente/admin lo tienen por línea base.
     */
    public function seesAllStudies(): bool
    {
        return \App\Support\ViewAccess::allows($this, 'scope.todos_estudios');
    }

    /**
     * BITÁCORAS (SPEC §3 + matriz §2). Áreas cuyo ÁMBITO cubre esta persona.
     *
     * «Las demás enfermeras, las de su ámbito» exige saber qué áreas cubre cada una, y eso
     * no existía como dato en ningún lado. Se administra desde la pantalla de Bitácoras.
     */
    public function logAreas(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(LogArea::class, 'log_area_user')->withTimestamps();
    }

    /**
     * ¿Puede subir bitácoras de TODAS las áreas? (la Jefa de enfermería, spec §2).
     *
     * Es una CAPACIDAD del registro de vistas (`scope.bitacoras_todas`), no un rol nuevo:
     * la recomendación del auditor en §2 de la spec es explícita — modelar capacidades, no
     * meter seis puestos más en el enum de roles. Así, el día que la jefatura cambie de
     * persona se mueve un permiso, no se migra un usuario a otro rol.
     */
    public function seesAllLogAreas(): bool
    {
        return \App\Support\ViewAccess::allows($this, 'scope.bitacoras_todas');
    }

    /**
     * ¿Puede ESCRIBIR en esta área? Es el candado real del módulo: se comprueba en el
     * servidor en cada alta, edición, borrado y adjunto — no ocultando pestañas, que se
     * saltan escribiendo la URL.
     */
    public function canWriteLogArea(LogArea|int $area): bool
    {
        if ($this->seesAllLogAreas()) {
            return true;
        }

        $areaId = $area instanceof LogArea ? $area->id : (int) $area;

        return $this->logAreas()->whereKey($areaId)->exists();
    }

    /**
     * ¿Esta persona ejerce la JEFATURA de enfermería para efectos de bitácoras?
     *
     * Es la MISMA capacidad `scope.bitacoras_todas` que ya decide «sube bitácoras de todas
     * las áreas», y cuya etiqueta en el registro de vistas dice literalmente «(jefatura)».
     * No se estrena un segundo permiso para la misma persona: la jefatura es una sola, y lo
     * que el responsable del producto le encargó el 2026-08-29 —revisar, complementar y firmar— son atribuciones
     * de ese mismo puesto. Un permiso extra solo habría creado la posibilidad de tener media
     * jefatura, que no existe en la clínica.
     */
    public function isLogBookChief(): bool
    {
        return $this->seesAllLogAreas();
    }

    /**
     * ¿Puede firmar una bitácora con ESE rol? (decisión 3 del responsable del producto: médico + jefatura).
     *
     * Son dos permisos distintos porque son dos personas distintas. El del médico es una
     * capacidad propia (`firma.bitacoras_medico`) y no «ser médico»: quién firma por la parte
     * médica lo decide la clínica desde el editor de perfiles, igual que decidió el resto de
     * su matriz. Cualquier otro valor de rol devuelve false — mundo cerrado.
     */
    public function canSignLogEntryAs(string $role): bool
    {
        return match ($role) {
            \App\Models\LogEntrySignature::ROLE_JEFATURA => $this->isLogBookChief(),
            \App\Models\LogEntrySignature::ROLE_MEDICO => $this->can('firmar-bitacora-medico'),
            default => false,
        };
    }

    /** ¿Es residente del Hospital Escuela? */
    public function isResident(): bool
    {
        return $this->role === \App\Enums\UserRole::RADIOLOGO_RESIDENTE;
    }

    public function residentProfile(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(ResidentProfile::class);
    }

    public function residentStat(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(ResidentStat::class);
    }

    /**
     * Unidad efectiva para filtrar datos. Fuente única del scoping por sucursal:
     *  - ve todas → respeta lo pedido en el selector (null = todas).
     *  - no ve todas → forzado a SU unidad (ignora lo pedido).
     */
    public function scopedBranch(mixed $requested = null): ?int
    {
        if (! $this->seesAllBranches()) {
            // Casado a su unidad. Si NO tiene unidad asignada y NO ve todas, queda sin alcance:
            // devuelve -1 (ninguna fila tiene branch_id -1) → no ve nada hasta asignarle unidad
            // o el permiso "Ver todas las unidades". Endurecimiento de seguridad.
            return $this->branch_id ?? -1;
        }

        return ($requested === null || $requested === '') ? null : (int) $requested;
    }

    /**
     * Su expediente de médico CREDENCIALIZADO (Menú → Médicos), si administración lo ligó.
     * Firma H4 (2026-11-25): la cédula y la especialidad de un documento firmado salen de aquí,
     * nunca de lo que el usuario escribe en su perfil.
     */
    public function credentialedDoctor(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(Doctor::class, 'user_id');
    }

    /** "Seguimientos activos": pacientes que este usuario fijó. */
    public function pinnedPatients(): HasMany
    {
        return $this->hasMany(UserPinnedPatient::class);
    }

    public function technicianStudies(): HasMany
    {
        return $this->hasMany(Study::class, 'technician_id');
    }

    public function radiologistStudies(): HasMany
    {
        return $this->hasMany(Study::class, 'radiologist_id');
    }

    public function interpretations(): HasMany
    {
        return $this->hasMany(Interpretation::class);
    }

    public function paymentsCollected(): HasMany
    {
        return $this->hasMany(Payment::class, 'collected_by');
    }

    public function incomeEntries(): HasMany
    {
        return $this->hasMany(IncomeEntry::class);
    }

    public function expenseEntries(): HasMany
    {
        return $this->hasMany(ExpenseEntry::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('active', true);
    }
}
