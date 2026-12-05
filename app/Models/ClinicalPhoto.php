<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Fotografía clínica del procedimiento. Dos ejes, y la distinción NO es cosmética:
 *
 *  - `category` = CUÁNDO se tomó (pre_qx / post_qx_inmediato / seguimiento).
 *  - `purpose`  = PARA QUÉ es:
 *      · `expediente`  → documental. Es la ÚNICA que sale en la Hoja de
 *        Fotografías Clínicas, que se imprime y se entrega.
 *      · `comparativa` → el set protocolizado que se compara en la pestaña
 *        «Antes / Después». NO se imprime NUNCA.
 *
 * La regla de no-impresión viene del sistema origen (`StudyPhoto` de otro sistema de la familia),
 * donde el PDF traía las fotos SIN filtro y el set preoperatorio de mama y abdomen
 * acababa en el correo del paciente. Aquí la exclusión es explícita: úsese
 * `scopeImprimibles()` en TODA consulta que alimente un impreso o el portal.
 */
class ClinicalPhoto extends Model
{
    /** Documental del expediente: sí se imprime. */
    public const PURPOSE_EXPEDIENTE = 'expediente';

    /** Set protocolizado Antes/Después: jamás se imprime. */
    public const PURPOSE_COMPARATIVA = 'comparativa';

    public const PURPOSES = [
        self::PURPOSE_EXPEDIENTE => 'Documental del expediente',
        self::PURPOSE_COMPARATIVA => 'Set comparativo (Antes / Después)',
    ];

    protected $fillable = [
        'study_id', 'patient_id', 'category', 'purpose', 'view', 'body_area',
        'photo_set_uid', 'path', 'original_name', 'mime', 'size', 'captured_at',
        'notes', 'uploaded_by',
    ];

    protected function casts(): array
    {
        return ['captured_at' => 'datetime'];
    }

    /** Categorías válidas (quirúrgico + patología). */
    public const CATEGORIES = [
        'pre_qx' => 'Pre-QX',
        'post_qx_inmediato' => 'Post-QX inmediato',
        'seguimiento' => 'Seguimiento',
        'patologia_macro' => 'Patología · Macroscópica',
        'patologia_micro' => 'Patología · Microscópica',
    ];

    /**
     * Vistas del set protocolizado. Comparar un antes y un después solo tiene
     * sentido si son la MISMA vista, a la misma distancia y con el mismo fondo.
     */
    public const VIEWS = [
        'frente' => 'Frente',
        'perfil_der' => 'Perfil derecho',
        'perfil_izq' => 'Perfil izquierdo',
        'tres_cuartos_der' => 'Tres cuartos derecho',
        'tres_cuartos_izq' => 'Tres cuartos izquierdo',
        'posterior' => 'Posterior',
        'otra' => 'Otra',
    ];

    public const BODY_AREAS = [
        'rostro' => 'Rostro',
        'nariz' => 'Nariz',
        'mama' => 'Mama',
        'abdomen' => 'Abdomen',
        'gluteos' => 'Glúteos',
        'cuello' => 'Cuello y papada',
        'otra' => 'Otra',
    ];

    /**
     * Lo único que puede salir impreso o llegar al paciente.
     * Úsalo en TODA consulta que alimente un PDF o el portal.
     */
    public function scopeImprimibles(Builder $query): Builder
    {
        return $query->where('purpose', self::PURPOSE_EXPEDIENTE);
    }

    /** El set protocolizado: lo que se compara en «Antes / Después». */
    public function scopeDelSetComparativo(Builder $query): Builder
    {
        return $query->where('purpose', self::PURPOSE_COMPARATIVA);
    }

    public function viewLabel(): ?string
    {
        return $this->view ? (self::VIEWS[$this->view] ?? $this->view) : null;
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
