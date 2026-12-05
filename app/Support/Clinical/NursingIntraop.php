<?php

namespace App\Support\Clinical;

/**
 * Registro de Procedimiento Trans-operatorio de enfermería (formato de la clínica p. 14),
 * guardado en `nursing_records.intraop`.
 *
 * Forma:
 *   material_count: {gasas: {inicio, intermedio, final, total, ok}, …}   ← total/ok los pone el servidor
 *   otras_label, instrument_count{tiempo,cuenta,bulldogs}, sterilization_validation,
 *   medications: [{at, medicamento, dosis, via, administra}],
 *   pathology: {v, especimen, patologo, medico_tratante},
 *   transfer_service, incidents: {v, detail}, adverse_events (texto, legado)
 *
 * Compatibilidad: los registros previos guardaron la cuenta como pre/primera/segunda/final
 * (gasas, compresas, cotonoides). Esas llaves se conservan y los impresos las muestran.
 */
final class NursingIntraop
{
    /** Renglones de la cuenta de materiales y textiles, en el orden del papel. */
    public const MATERIALS = [
        'gasas' => 'Gasas',
        'compresas' => 'Compresas',
        'hoja_bisturi' => 'Hoja de bisturí',
        'agujas' => 'Agujas',
        'tapon_nasal' => 'Tapón nasal',
        'push' => 'Push',
        'suturas' => 'Suturas',
        'otras' => 'Otras',
    ];

    /** Llaves de cuenta que existieron antes (se imprimen si un registro viejo las trae). */
    public const LEGACY_MATERIALS = ['cotonoides' => 'Cotonoides'];

    public static function normalize(array $in): array
    {
        $out = $in;

        $counts = is_array($in['material_count'] ?? null) ? $in['material_count'] : [];
        foreach ($counts as $key => $row) {
            if (! is_array($row)) {
                unset($counts[$key]);
                continue;
            }
            $row = array_map(fn ($v) => is_scalar($v) ? trim((string) $v) : '', $row);
            $inicio = self::num($row['inicio'] ?? null);
            $intermedio = self::num($row['intermedio'] ?? null);
            $final = self::num($row['final'] ?? null);
            unset($row['total'], $row['ok']);
            if ($inicio !== null || $intermedio !== null) {
                $row['total'] = (string) (($inicio ?? 0) + ($intermedio ?? 0));
                // Lo que entró a campo debe salir: el final cuadra contra el total.
                $row['ok'] = $final === null ? null : $final === (($inicio ?? 0) + ($intermedio ?? 0));
            }
            $counts[$key] = $row;
        }
        $out['material_count'] = $counts;

        $out['medications'] = collect(is_array($in['medications'] ?? null) ? $in['medications'] : [])
            ->filter(fn ($m) => is_array($m) && trim((string) ($m['medicamento'] ?? '')) !== '')
            ->map(fn ($m) => collect(['at', 'medicamento', 'dosis', 'via', 'administra'])
                ->mapWithKeys(fn ($k) => [$k => is_scalar($m[$k] ?? null) ? trim((string) $m[$k]) : ''])->all())
            ->values()->all();

        foreach (['pathology', 'incidents'] as $k) {
            if (isset($out[$k]) && is_array($out[$k])) {
                $out[$k]['v'] = in_array($out[$k]['v'] ?? '', ['si', 'no'], true) ? $out[$k]['v'] : '';
            }
        }

        return $out;
    }

    /** ¿El registro trae algo del trans-operatorio? (para decidir si se imprime la sección). */
    public static function hasContent(array $intraop): bool
    {
        return NoteSchema::hasContent($intraop);
    }

    private static function num(?string $v): ?int
    {
        return $v !== null && $v !== '' && is_numeric($v) ? (int) $v : null;
    }
}
