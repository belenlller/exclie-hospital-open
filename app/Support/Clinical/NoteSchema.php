<?php

namespace App\Support\Clinical;

use App\Http\Controllers\ProcedureClinicalController;

/**
 * Intérprete de los esquemas de nota (`ProcedureClinicalController::NOTE_SCHEMAS`).
 *
 * Tipos de campo:
 *   text | textarea | date      → cadena
 *   vitals                      → {ta, fc, fr, temp, spo2, peso, talla}
 *   choice  (options)           → una llave de `options`
 *   checks  (items)             → {item: bool}
 *   yesno                       → {v: si|no, detail}
 *   yesno_table (items, detail?, cols?) → {item: {v: si|no, detail, <col>…}}
 *   fields  (items, long?)      → {item: cadena}
 *
 * Dos trabajos, ambos en el servidor:
 *   1. `sanitize` — lo que llega del navegador se recorta al esquema: llaves desconocidas
 *      fuera, opciones fuera de catálogo fuera, todo a cadena/booleano. Lo que se sella es
 *      exactamente lo que el formato admite.
 *   2. `compose` — el texto canónico de la nota (lo que se sella con DocumentSealService y lo
 *      que imprimen los formatos genéricos). Un dato estructurado que no llega al texto
 *      canónico no queda sellado, por eso todo tipo de campo sabe escribirse.
 *
 * Compatibilidad: notas viejas guardaron cadenas donde hoy hay un objeto (p. ej.
 * `estudios_transoperatorios` era texto). `compose` y los impresos aceptan la cadena tal cual.
 */
final class NoteSchema
{
    public const YESNO = ['si' => 'Sí', 'no' => 'No'];

    public static function fields(string $type): array
    {
        return ProcedureClinicalController::NOTE_SCHEMAS[$type] ?? [];
    }

    public static function sanitize(string $type, array $input): array
    {
        $out = [];
        foreach (self::fields($type) as $f) {
            $raw = $input[$f['key']] ?? null;
            $out[$f['key']] = match ($f['type']) {
                'vitals' => self::strMap($raw, array_keys(ProcedureClinicalController::VITALS_FIELDS)),
                'choice' => is_string($raw) && array_key_exists($raw, $f['options']) ? $raw : '',
                'checks' => collect(array_keys($f['items']))->mapWithKeys(fn ($k) => [$k => (bool) filter_var(
                    is_array($raw) ? ($raw[$k] ?? false) : false, FILTER_VALIDATE_BOOLEAN)])->all(),
                'yesno' => self::yesNo($raw, ['detail']),
                'yesno_table' => collect(array_keys($f['items']))->mapWithKeys(fn ($k) => [$k => self::yesNo(
                    is_array($raw) ? ($raw[$k] ?? null) : null,
                    array_merge(($f['detail'] ?? true) ? ['detail'] : [], array_keys($f['cols'] ?? [])),
                )])->all(),
                'fields' => self::strMap($raw, array_keys($f['items'])),
                default => is_scalar($raw) ? trim((string) $raw) : '',
            };
        }

        return $out;
    }

    /** Texto canónico: una línea por campo con contenido (los vacíos no ensucian la nota). */
    public static function compose(string $type, array $s): string
    {
        $lines = [];
        foreach (self::fields($type) as $f) {
            $text = self::render($f, $s[$f['key']] ?? null);
            if ($text !== '') {
                $lines[] = $f['label'] . ': ' . $text;
            }
        }

        return implode("\n", $lines);
    }

    /** Un campo como texto plano («» si está vacío). Lo usan `compose` y los impresos. */
    public static function render(array $f, mixed $val): string
    {
        if (is_string($val) || is_numeric($val)) {
            $val = trim((string) $val);
            if ($f['type'] === 'choice') {
                return $f['options'][$val] ?? $val;
            }

            return $val; // texto, fecha, o dato viejo guardado como cadena
        }
        if (! is_array($val)) {
            return '';
        }

        switch ($f['type']) {
            case 'vitals':
                $parts = [];
                foreach (ProcedureClinicalController::VITALS_FIELDS as $k => $label) {
                    if (($val[$k] ?? '') !== '' && $val[$k] !== null) {
                        $parts[] = "{$label} {$val[$k]}";
                    }
                }

                return implode(' · ', $parts);
            case 'checks':
                return implode(', ', array_values(array_intersect_key($f['items'], array_filter($val))));
            case 'yesno':
                return self::yesNoText($val);
            case 'yesno_table':
                $parts = [];
                foreach ($f['items'] as $k => $label) {
                    $t = self::yesNoText($val[$k] ?? [], $f['cols'] ?? []);
                    if ($t !== '') {
                        $parts[] = "{$label}: {$t}";
                    }
                }

                return implode('; ', $parts);
            case 'fields':
                $parts = [];
                foreach ($f['items'] as $k => $label) {
                    if (trim((string) ($val[$k] ?? '')) !== '') {
                        $parts[] = "{$label}: " . trim((string) $val[$k]);
                    }
                }

                return implode('; ', $parts);
        }

        return '';
    }

    /** ¿El conjunto estructurado trae algo capturado? */
    public static function hasContent(mixed $v): bool
    {
        if (is_array($v)) {
            foreach ($v as $x) {
                if (self::hasContent($x)) {
                    return true;
                }
            }

            return false;
        }

        return $v === true || (is_scalar($v) && ! is_bool($v) && trim((string) $v) !== '');
    }

    private static function yesNoText(array $v, array $cols = []): string
    {
        $answer = self::YESNO[$v['v'] ?? ''] ?? '';
        $extra = [];
        foreach ($cols as $ck => $cl) {
            if (trim((string) ($v[$ck] ?? '')) !== '') {
                $extra[] = "{$cl} " . trim((string) $v[$ck]);
            }
        }
        if (trim((string) ($v['detail'] ?? '')) !== '') {
            $extra[] = trim((string) $v['detail']);
        }

        return trim($answer . ($extra ? ($answer ? ' — ' : '') . implode(', ', $extra) : ''));
    }

    private static function yesNo(mixed $raw, array $extraKeys): array
    {
        $raw = is_array($raw) ? $raw : [];
        $out = ['v' => in_array($raw['v'] ?? '', ['si', 'no'], true) ? $raw['v'] : ''];
        foreach ($extraKeys as $k) {
            $out[$k] = is_scalar($raw[$k] ?? null) ? trim((string) $raw[$k]) : '';
        }

        return $out;
    }

    private static function strMap(mixed $raw, array $keys): array
    {
        $raw = is_array($raw) ? $raw : [];

        return collect($keys)->mapWithKeys(fn ($k) => [$k => is_scalar($raw[$k] ?? null) ? trim((string) $raw[$k]) : ''])->all();
    }
}
