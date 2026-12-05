<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * FIRMA DIGITAL de una bitácora. Dos roles: MÉDICO y JEFATURA DE ENFERMERÍA.
 *
 * decisión de producto (2026-08-29): «la firma final es de médico y jefa de enfermería, y es
 * DIGITAL — no requiere firma física». Por eso aquí no hay imagen de rúbrica ni renglón para
 * imprimir y firmar a mano: hay QUIÉN, CUÁNDO y SOBRE QUÉ.
 *
 * ── SOBRE QUÉ ────────────────────────────────────────────────────────────────────────
 * `signed_content` guarda LITERALMENTE la cadena canónica de la bitácora al momento de
 * firmar, y `content_hash` es su sha256. No es redundancia:
 *   · el hash contesta «¿esto sigue diciendo lo que se firmó?» con una comparación barata
 *     que la pantalla hace en cada render;
 *   · el contenido contesta «¿y qué decía?», que es lo que hay que poder mostrar ante una
 *     verificación sanitaria. Un hash que no cuadra prueba el cambio, no reconstruye el texto.
 *
 * Si alguien modifica la bitácora después de firmada, `isCurrent()` deja de ser verdadero y
 * tanto la pantalla como el impreso marcan la firma NO VIGENTE. La firma no se borra ni se
 * pisa: se queda como constancia de que ese día se firmó otra cosa.
 *
 * `signer_name` se copia al firmar: la firma debe seguir diciendo quién firmó aunque después
 * esa persona se dé de baja del sistema o cambie de nombre.
 */
class LogEntrySignature extends Model
{
    public const ROLE_MEDICO = 'medico';

    public const ROLE_JEFATURA = 'jefatura';

    /** Rótulo de cada firma en pantalla y en el impreso. */
    public const ROLE_LABELS = [
        self::ROLE_MEDICO => 'Médico',
        self::ROLE_JEFATURA => 'Jefatura de enfermería',
    ];

    protected $fillable = [
        'log_entry_id',
        'role',
        'user_id',
        'signer_name',
        'signed_at',
        'content_hash',
        'signed_content',
    ];

    protected function casts(): array
    {
        return ['signed_at' => 'datetime'];
    }

    public function entry(): BelongsTo
    {
        return $this->belongsTo(LogEntry::class, 'log_entry_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function roleLabel(): string
    {
        return self::ROLE_LABELS[$this->role] ?? $this->role;
    }

    /**
     * ¿La firma sigue correspondiendo a lo que la bitácora dice HOY?
     *
     * Se recalcula la cadena canónica y se compara el hash. `hash_equals` y no `===`: es
     * comparación de digests, y el hábito correcto en un digest es el comparador de tiempo
     * constante aunque aquí no haya secreto de por medio.
     */
    public function isCurrent(?LogEntry $entry = null): bool
    {
        $entry ??= $this->entry;

        return $entry !== null && hash_equals((string) $this->content_hash, $entry->contentDigest());
    }

    /** Los 12 primeros del sha256: lo que se imprime como referencia legible de la firma. */
    public function shortHash(): string
    {
        return strtoupper(substr((string) $this->content_hash, 0, 12));
    }
}
