<?php

namespace App\Support\Biomedical;

/**
 * Formato de inspección de equipo médico para la bitácora de biomédica.
 *
 * De dónde salen los parámetros:
 *  · NOM-016-SSA3-2012 (infraestructura y equipamiento de hospitales): el establecimiento
 *    debe tener un PROGRAMA de mantenimiento preventivo y correctivo del equipo médico, con
 *    registro de cada intervención. Esta bitácora es ese registro.
 *  · IEC 62353 (pruebas recurrentes y tras reparación de equipo electromédico, derivada de
 *    IEC 60601-1): inspección visual, resistencia del conductor de protección, resistencia de
 *    aislamiento, corrientes de fuga del equipo y de partes aplicadas, prueba funcional.
 *  · NOM-240-SSA1-2012 (tecnovigilancia): un incidente adverso con un dispositivo médico se
 *    notifica; aquí se deja constancia de si se notificó.
 *
 * Los límites son los de referencia de IEC 62353 para equipo clase I; el técnico captura el
 * valor medido y dictamina Pasa / No pasa / No aplica. Es GUÍA, no cálculo automático: el
 * dictamen es del técnico.
 */
final class InspectionProtocol
{
    public const TYPES = [
        'preventivo' => 'Mantenimiento preventivo',
        'correctivo' => 'Mantenimiento correctivo (falla)',
        'seguridad' => 'Inspección de seguridad eléctrica',
        'calibracion' => 'Calibración / verificación',
        'incidente' => 'Incidente adverso (tecnovigilancia)',
    ];

    public const RESULTS = [
        'apto' => 'Apto para uso',
        'apto_obs' => 'Apto con observaciones',
        'fuera_servicio' => 'FUERA DE SERVICIO',
    ];

    public const CHECK_RESULTS = ['pasa' => 'Pasa', 'no_pasa' => 'No pasa', 'na' => 'No aplica'];

    /** key => [etiqueta, referencia / límite, unidad] */
    public const CHECKS = [
        'visual' => ['Inspección visual (carcasa, cables, conectores, accesorios)', 'Sin daño, sin piezas sueltas', ''],
        'etiquetado' => ['Etiquetado e identificación (n.º de serie, inventario, advertencias)', 'Legible y completo', ''],
        'tierra' => ['Resistencia del conductor de protección (tierra)', 'IEC 62353: ≤ 0.3 Ω', 'Ω'],
        'aislamiento' => ['Resistencia de aislamiento', 'IEC 62353: ≥ 2 MΩ', 'MΩ'],
        'fuga_equipo' => ['Corriente de fuga del equipo', 'IEC 62353 clase I: ≤ 500 µA', 'µA'],
        'fuga_paciente' => ['Corriente de fuga de partes aplicadas', 'Tipo BF ≤ 5 000 µA · CF ≤ 50 µA', 'µA'],
        'funcional' => ['Prueba funcional según el fabricante', 'Opera en todos sus modos', ''],
        'alarmas' => ['Alarmas audibles y visuales', 'Se activan y se escuchan', ''],
        'bateria' => ['Batería / respaldo de energía', 'Autonomía según fabricante', 'min'],
        'calibracion' => ['Calibración / exactitud contra patrón', 'Dentro de la tolerancia del fabricante', ''],
        'limpieza' => ['Limpieza y desinfección', 'Conforme al protocolo de la unidad', ''],
    ];

    /** Normaliza lo que llega de la pantalla: solo llaves conocidas, textos acotados. */
    public static function sanitize(?array $in): ?array
    {
        if (! $in) {
            return null;
        }
        $checks = [];
        foreach (self::CHECKS as $key => $_) {
            $c = $in['checks'][$key] ?? null;
            if (! is_array($c)) {
                continue;
            }
            $r = $c['r'] ?? null;
            $v = trim((string) ($c['v'] ?? ''));
            if (! isset(self::CHECK_RESULTS[$r]) && $v === '') {
                continue;
            }
            $checks[$key] = ['r' => isset(self::CHECK_RESULTS[$r]) ? $r : null, 'v' => mb_substr($v, 0, 40)];
        }
        $type = isset(self::TYPES[$in['type'] ?? '']) ? $in['type'] : null;
        $result = isset(self::RESULTS[$in['result'] ?? '']) ? $in['result'] : null;
        if (! $type && ! $result && ! $checks) {
            return null;
        }

        return [
            'type' => $type,
            'checks' => $checks,
            'result' => $result,
            'next_due' => ! empty($in['next_due']) ? substr((string) $in['next_due'], 0, 10) : null,
            'provider' => mb_substr(trim((string) ($in['provider'] ?? '')), 0, 160) ?: null,
            'tecnovigilancia' => (bool) ($in['tecnovigilancia'] ?? false),
        ];
    }

    /** Para la pantalla: el catálogo completo en un solo prop. */
    public static function forScreen(): array
    {
        return [
            'types' => self::TYPES,
            'results' => self::RESULTS,
            'checkResults' => self::CHECK_RESULTS,
            'checks' => collect(self::CHECKS)->map(fn ($c, $k) => ['key' => $k, 'label' => $c[0], 'ref' => $c[1], 'unit' => $c[2]])->values(),
        ];
    }
}
