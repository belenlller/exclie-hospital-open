<?php

namespace App\Support\Clinical;

/**
 * Registro de Enfermería en Corta Estancia + time-out (formato de la clínica p. 18), guardado
 * en `nursing_records.short_stay`.
 *
 * El time-out de aquí es el de PROCEDIMIENTOS INVASIVOS que enfermería valida en corta
 * estancia; no sustituye la Lista de Cirugía Segura de la OMS (checklist del quirófano).
 */
final class NursingShortStay
{
    public const FALL_RISK = ['leve' => 'Leve', 'moderado' => 'Moderado', 'alto' => 'Alto'];

    public const PHASES = ['pre' => 'Preoperatorio', 'trans' => 'Transoperatorio', 'post' => 'Post-operatorio'];

    /** Columnas de signos por fase, en el orden del papel. */
    public const PHASE_VITALS = ['sat' => 'Saturación', 'ta' => 'T.A.', 'pulso' => 'Pulso', 'temp' => 'Temperatura', 'fr' => 'Frecuencia', 'dolor' => 'Nivel de dolor'];

    public const TIMEOUT = [
        'paciente' => 'Paciente correcto',
        'procedimiento' => 'Procedimiento correcto',
        'sitio' => 'Sitio correcto',
        'alergias' => 'Alergias',
        'riesgo_sangrado' => 'Riesgo de sangrado',
        'equipo' => 'Disponibilidad de equipo',
        'via_venosa' => 'Vía venosa permeable',
        'esterilidad' => 'Esterilidad de equipo',
    ];

    public const ANTECEDENTS = [
        'hipertension' => 'Hipertensión', 'diabetes' => 'Diabetes', 'enfermedad_renal' => 'Enfermedad renal',
        'otra' => 'Otra', 'tabaquismo' => 'Tabaquismo', 'alcoholismo' => 'Alcoholismo',
    ];

    public static function normalize(array $in): array
    {
        $str = fn ($v) => is_scalar($v) ? trim((string) $v) : '';
        $yn = fn ($v) => in_array($v, ['si', 'no'], true) ? $v : '';

        $out = [];
        $ant = is_array($in['antecedentes'] ?? null) ? $in['antecedentes'] : [];
        foreach (array_keys(self::ANTECEDENTS) as $k) {
            $out['antecedentes'][$k] = (bool) filter_var($ant[$k] ?? false, FILTER_VALIDATE_BOOLEAN);
        }
        $out['antecedentes']['especifique'] = $str($ant['especifique'] ?? '');
        $out['antecedentes']['drogas'] = $str($ant['drogas'] ?? '');
        $cx = is_array($ant['cirugias_previas'] ?? null) ? $ant['cirugias_previas'] : [];
        $out['antecedentes']['cirugias_previas'] = ['v' => $yn($cx['v'] ?? ''), 'detail' => $str($cx['detail'] ?? '')];

        foreach (['peso', 'talla', 'barreras', 'ayuno_horas', 'ultima_comida', 'medicamentos_actuales', 'deglucion'] as $k) {
            $out[$k] = $str($in[$k] ?? '');
        }
        $out['riesgo_caida'] = array_key_exists($in['riesgo_caida'] ?? '', self::FALL_RISK) ? $in['riesgo_caida'] : '';
        $out['protesis_dental'] = $yn($in['protesis_dental'] ?? '');
        $prep = is_array($in['preparacion_previa'] ?? null) ? $in['preparacion_previa'] : [];
        $out['preparacion_previa'] = ['v' => $yn($prep['v'] ?? ''), 'detail' => $str($prep['detail'] ?? '')];

        foreach (array_keys(self::PHASES) as $ph) {
            $row = is_array($in['vitals_phases'][$ph] ?? null) ? $in['vitals_phases'][$ph] : [];
            foreach (array_keys(self::PHASE_VITALS) as $vk) {
                $out['vitals_phases'][$ph][$vk] = $str($row[$vk] ?? '');
            }
        }
        foreach (array_keys(self::TIMEOUT) as $k) {
            $out['timeout'][$k] = $yn($in['timeout'][$k] ?? '');
        }
        $doc = is_array($in['documento_valida'] ?? null) ? $in['documento_valida'] : [];
        $out['documento_valida'] = [
            'consentimiento' => (bool) filter_var($doc['consentimiento'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'otro' => (bool) filter_var($doc['otro'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'cual' => $str($doc['cual'] ?? ''),
        ];

        return $out;
    }
}
