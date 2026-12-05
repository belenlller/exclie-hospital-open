<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Una bitácora: área, fecha, responsable, contenido y adjuntos (especificación de la clínica, §3).
 *
 * El RESPONSABLE puede venir como usuario (`responsible_user_id`) o como texto
 * (`responsible_name`). No es indecisión: biomédica manda técnicos externos que no tienen
 * cuenta, y la spec pide el responsable del turno, no una cuenta del sistema. `responsible()`
 * resuelve el que aplique para que la pantalla y los impresos no tengan que decidirlo.
 */
class LogEntry extends Model
{
    protected $fillable = [
        'log_area_id',
        'logged_at',
        'shift',
        'title',
        'content',
        'responsible_user_id',
        'responsible_name',
        'created_by',
        'reviewed_at',
        'reviewed_by',
        // Biomédica (19-oct): equipo inspeccionado + formato de inspección por norma.
        'equipment_id',
        'inspection',
    ];

    protected function casts(): array
    {
        return ['logged_at' => 'datetime', 'reviewed_at' => 'datetime', 'inspection' => 'array'];
    }

    public function equipment(): BelongsTo
    {
        return $this->belongsTo(Equipment::class);
    }

    public function area(): BelongsTo
    {
        return $this->belongsTo(LogArea::class, 'log_area_id');
    }

    public function responsibleUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsible_user_id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(LogEntryAttachment::class);
    }

    /** Responsable efectivo: el usuario si lo hay, si no el nombre capturado a mano. */
    public function responsibleLabel(): string
    {
        return $this->responsibleUser?->name
            ?: (trim((string) $this->responsible_name) ?: '—');
    }

    // ── Revisión de la jefatura ──────────────────────────────────────────────

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /**
     * Complementos: lo que la jefatura agrega SIN borrar lo del capturista.
     *
     * Append-only por diseño (ver `LogEntryNote`): el texto original se conserva y en la
     * pantalla se lee quién agregó qué y cuándo.
     */
    public function notes(): HasMany
    {
        return $this->hasMany(LogEntryNote::class)->orderBy('id');
    }

    public function isReviewed(): bool
    {
        return $this->reviewed_at !== null;
    }

    // ── Firma digital ────────────────────────────────────────────────────────

    /** Libro de firmas, en orden. Nunca se borra un renglón. */
    public function signatures(): HasMany
    {
        return $this->hasMany(LogEntrySignature::class)->orderBy('id');
    }

    /**
     * CADENA CANÓNICA: el texto exacto que se firma y se hashea.
     *
     * QUÉ INCLUYE — todo lo que la bitácora AFIRMA y que se puede editar después: cuándo
     * ocurrió, en qué turno, en qué área, quién fue el responsable y el texto capturado.
     * Cambiar cualquiera de esas cosas cambia el hash, y con eso la firma queda NO VIGENTE.
     *
     * QUÉ NO INCLUYE, y por qué:
     *
     *  · LOS NOMBRES de los catálogos (el área, el usuario responsable). Van por ID. Este
     *    módulo existe justamente porque el catálogo de áreas es EDITABLE y provisional: que
     *    enfermería confirme «Quirófano» → «Quirófano central» es el flujo previsto, y no
     *    puede invalidar todas las firmas de la casa. Lo que se firmó es el ÁREA, no cómo se
     *    escribe hoy su nombre. Igual con un apellido corregido en el padrón de personal.
     *
     *  · LOS COMPLEMENTOS (`log_entry_notes`). No hace falta protegerlos con el hash porque
     *    son inmutables por construcción: no hay ruta para editarlos ni para borrarlos. Y no
     *    DEBEN estar dentro, porque entonces agregar una nota posterior invalidaría la firma
     *    anterior — y agregar una nota posterior es exactamente el mecanismo con el que la
     *    casa corrige un registro firmado sin tocarlo. Una nota nueva es un acto nuevo,
     *    fechado y atribuible; no falsifica lo que alguien firmó antes.
     *
     *  · LOS ADJUNTOS. Un adjunto de una bitácora firmada no se puede borrar (lo impide el
     *    controlador), así que tampoco hay nada que el hash tenga que vigilar ahí.
     */
    public function canonicalContent(): string
    {
        $responsable = $this->responsible_user_id
            ? 'usuario#'.(int) $this->responsible_user_id
            : 'externo:'.trim((string) $this->responsible_name);

        return implode("\n", [
            'BITACORA #'.(int) $this->id,
            'AREA #'.(int) $this->log_area_id,
            'FECHA '.($this->logged_at?->format('Y-m-d H:i') ?? ''),
            'TURNO '.trim((string) $this->shift),
            'TITULO '.trim((string) $this->title),
            'RESPONSABLE '.$responsable,
            '--',
            trim((string) $this->content),
            // El formato biomédico entra a la huella SOLO si existe: las bitácoras firmadas
            // antes de que hubiera formato conservan exactamente la misma huella.
            ...($this->equipment_id || $this->inspection
                ? ['--', 'EQUIPO #'.(int) $this->equipment_id, 'INSPECCION '.json_encode($this->inspection, JSON_UNESCAPED_UNICODE)]
                : []),
        ]);
    }

    /** Huella del contenido firmable. Es lo que se compara para saber si la firma sigue viva. */
    public function contentDigest(): string
    {
        return hash('sha256', $this->canonicalContent());
    }

    /** ¿Hay una firma de ese rol que todavía corresponda a lo que la bitácora dice hoy? */
    public function hasCurrentSignature(string $role): bool
    {
        return $this->signatures
            ->where('role', $role)
            ->contains(fn (LogEntrySignature $s) => $s->isCurrent($this));
    }

    /**
     * ¿Está firmada por alguien? Una bitácora firmada NO se borra y sus adjuntos tampoco:
     * es registro con valor probatorio ante verificación sanitaria. Si hay que corregir, se
     * agrega una nota posterior.
     *
     * Ojo: cuenta CUALQUIER firma, vigente o no. Una firma que quedó no vigente porque
     * alguien editó el texto es precisamente la que hay que conservar.
     */
    public function isSigned(): bool
    {
        return $this->signatures()->exists();
    }
}
