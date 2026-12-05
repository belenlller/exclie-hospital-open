<?php

namespace App\Models;

use App\Models\Concerns\Sealable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Registro de recuperación post-anestésica (UCPA). Uno por estudio.
 * Formatos de la clínica p.15 (registro de enfermería en recuperación) y p.16 (Aldrete por
 * intervalos + dolor EVA/Wong-Baker + notas + autorización de egreso).
 * Finalizado (= egreso autorizado) es inmutable y queda sellado (NOM-004).
 */
class RecoveryRecord extends Model implements Sealable
{
    /** Ajuste del sistema con el mínimo de Aldrete para egreso de recuperación. */
    public const MIN_SETTING = 'aldrete_alta_minimo';

    /** «Se requiere una calificación mínima de 8 para ser dado de alta» (formato p.16). */
    public const DEFAULT_MIN = 8;

    /** Intervalos del formato. `control` = renglón extra de signos fuera de los cortes. */
    public const MOMENTS = [
        'entrada' => 'Entrada', '30' => '30 min', '60' => '60 min', '90' => '90 min',
        '120' => '120 min', 'salida' => 'Salida', 'control' => 'Control',
    ];

    /**
     * Escala de Aldrete. La clínica usa la CLÁSICA (1970, quinto rubro = coloración); la
     * MODIFICADA (1995) cambia ese rubro por SpO₂. Se registra cuál se usó en cada hoja.
     */
    public const ALDRETE = [
        'actividad' => ['Actividad', [
            2 => 'Capaz de mover las 4 extremidades voluntariamente o a una orden',
            1 => 'Capaz de mover 2 extremidades voluntariamente o a una orden',
            0 => 'Capaz de mover 0 extremidades voluntariamente o a una orden',
        ]],
        'respiracion' => ['Respiración', [
            2 => 'Capaz de respirar profundamente y toser libremente',
            1 => 'Disnea o respiración limitada',
            0 => 'Apnea',
        ]],
        'circulacion' => ['Circulación', [
            2 => 'Presión arterial ± 20 mmHg del nivel preanestésico',
            1 => 'Presión arterial ± 20-50 mmHg del nivel preanestésico',
            0 => 'Presión arterial ± 50 mmHg del nivel preanestésico',
        ]],
        'conciencia' => ['Conciencia', [
            2 => 'Totalmente despierto',
            1 => 'Se despierta al llamarle',
            0 => 'No responde',
        ]],
        'coloracion' => ['Coloración', [
            2 => 'Rosado / buena coloración',
            1 => 'Pálido, parduzco, moteado, ictérico / otros',
            0 => 'Cianótico',
        ]],
        'saturacion' => ['Saturación O₂', [
            2 => 'Mantiene SpO₂ > 92% al aire ambiente',
            1 => 'Necesita O₂ para mantener SpO₂ > 90%',
            0 => 'SpO₂ < 90% aun con O₂ suplementario',
        ]],
    ];

    public const VERSIONS = [
        'clasico' => 'Aldrete clásico (coloración)',
        'modificado' => 'Aldrete modificado (SpO₂)',
    ];

    /** Signos por horario (formato p.15). [etiqueta, unidad, min, max]. */
    public const VITALS = [
        'spo2' => ['Saturación', '%', 0, 100], 'fc' => ['Frec. cardiaca', 'x min', 0, 300],
        'ta_sys' => ['TA sistólica', 'mmHg', 0, 300], 'ta_dia' => ['TA diastólica', 'mmHg', 0, 200],
        'fr' => ['Frec. respiratoria', 'x min', 0, 80], 'temp' => ['Temperatura', '°C', 25, 45],
        'drain_ml' => ['Gasto de drenaje', 'ml', 0, 10000],
    ];

    protected $fillable = [
        'study_id', 'aldrete_version', 'room', 'arrival_time', 'venous_access', 'foley', 'drain_type',
        'intervals', 'nursing_note', 'nursing_signed_by', 'nursing_signed_at',
        'anesthesia_note', 'anesthesia_signed_by', 'anesthesia_signed_at',
        'discharge_authorized_name', 'discharge_authorized_by', 'discharge_authorized_at',
        'discharge_score', 'discharge_min_score', 'discharge_override_reason', 'finalized_at',
    ];

    /** Lo que entra al sello al autorizar el egreso. */
    public const SEALED_FIELDS = [
        'study_id', 'aldrete_version', 'room', 'arrival_time', 'venous_access', 'foley', 'drain_type',
        'intervals', 'nursing_note', 'nursing_signed_by', 'anesthesia_note', 'anesthesia_signed_by',
        'discharge_authorized_name', 'discharge_authorized_by', 'discharge_score',
        'discharge_min_score', 'discharge_override_reason',
    ];

    /** Payload del sello (contrato Sealable): lo usan el sellado y `seals:verify`. */
    public function sealPayload(): array
    {
        return $this->only(self::SEALED_FIELDS);
    }

    protected function casts(): array
    {
        return [
            'venous_access' => 'array',
            'intervals' => 'array',
            'nursing_signed_at' => 'datetime',
            'anesthesia_signed_at' => 'datetime',
            'discharge_authorized_at' => 'datetime',
            'finalized_at' => 'datetime',
        ];
    }

    /** Mínimo vigente de Aldrete para egreso (ajuste del sistema; 8 si no se configuró). */
    public static function minScore(): int
    {
        return (int) Setting::get(self::MIN_SETTING, self::DEFAULT_MIN);
    }

    /** Rubros que suman en la versión de la escala: el quinto es coloración o SpO₂. */
    public static function dimensionsFor(?string $version): array
    {
        return ['actividad', 'respiracion', 'circulacion', 'conciencia',
            $version === 'modificado' ? 'saturacion' : 'coloracion'];
    }

    /** Total de un intervalo (null si no se calificó ningún rubro). Siempre server-side. */
    public static function intervalTotal(array $row, ?string $version): ?int
    {
        $scored = collect(self::dimensionsFor($version))
            ->filter(fn ($k) => isset($row[$k]) && $row[$k] !== '' && $row[$k] !== null);

        return $scored->isEmpty() ? null
            : (int) $scored->sum(fn ($k) => max(0, min(2, (int) $row[$k])));
    }

    /** Calificación con la que sale: el renglón «salida», o el último calificado. */
    public function exitScore(): ?int
    {
        $rows = collect($this->intervals ?? [])->filter(fn ($r) => ($r['total'] ?? null) !== null);
        $salida = $rows->firstWhere('moment', 'salida');

        return ($salida ?? $rows->last())['total'] ?? null;
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function nursingSigner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'nursing_signed_by');
    }

    public function anesthesiaSigner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'anesthesia_signed_by');
    }

    public function dischargeAuthorizer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'discharge_authorized_by');
    }
}
