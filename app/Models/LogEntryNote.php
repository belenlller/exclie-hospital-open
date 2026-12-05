<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * COMPLEMENTO de una bitácora: lo que la jefatura de enfermería AGREGA a lo capturado.
 *
 * el responsable del producto lo dejó dicho el 2026-08-29: «la jefa de enfermería REVISA y COMPLEMENTA lo que se
 * capturó». Complementar no es corregir el renglón del capturista — si esto fuera un `update`
 * sobre `log_entries.content`, el texto del turno desaparecería y nadie sabría qué dijo
 * enfermería y qué agregó la jefatura. Cada agregado es una fila con su autor y su hora.
 *
 * APPEND-ONLY, y eso es una decisión, no un pendiente: no existe ruta para editar ni para
 * borrar una nota. Es el mismo criterio de inmutabilidad que ya rige las checadas de personal
 * y las notas del expediente (NOM-004): lo escrito se corrige AGREGANDO, nunca reescribiendo.
 * De ahí sale, además, la propiedad que hace que la firma sea confiable — el contenido firmado
 * es inmutable por construcción en esta tabla, y por hash en la bitácora.
 *
 * `kind` lo decide el SERVIDOR con el hecho, no el formulario:
 *   · `complemento` — se agregó cuando la bitácora todavía no tenía firma vigente.
 *   · `aclaracion`  — se agregó DESPUÉS de firmada. Es el mecanismo con el que se corrige
 *     una bitácora firmada sin tocarla: «la firma no se borra; si hay que corregir se agrega
 *     una nota posterior».
 */
class LogEntryNote extends Model
{
    public const KIND_COMPLEMENTO = 'complemento';

    public const KIND_ACLARACION = 'aclaracion';

    protected $fillable = [
        'log_entry_id',
        'kind',
        'body',
        'author_id',
        'author_name',
    ];

    public function entry(): BelongsTo
    {
        return $this->belongsTo(LogEntry::class, 'log_entry_id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    /** Nombre a mostrar: el congelado al escribir (sobrevive a la baja del usuario). */
    public function authorLabel(): string
    {
        return trim((string) $this->author_name) ?: ($this->author?->name ?? '—');
    }

    public function isAclaracion(): bool
    {
        return $this->kind === self::KIND_ACLARACION;
    }
}
