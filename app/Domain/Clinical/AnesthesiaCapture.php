<?php

namespace App\Domain\Clinical;

use App\Models\AnesthesiaRecord;
use App\Models\RecoveryRecord;
use Illuminate\Validation\ValidationException;

/**
 * Normalización de la captura estructurada de anestesia y recuperación (NOM-006).
 *
 * Las columnas son JSON, así que la forma la garantiza este esquema y no la BD: solo entran
 * las llaves conocidas (lo demás se descarta), los textos se recortan, y un número fuera de
 * rango NO se corrige en silencio — se rechaza con el error en el campo, para que quien
 * captura lo vea. Lo que se guarda es exactamente lo que se sella e imprime.
 *
 * Tipos del esquema: 'str:N' · 'text' · 'num:min:max' · 'yn' (si/no) · 'enum:a,b' · 'time'
 * (HH:MM) · 'date' (AAAA-MM-DD) · ['list', esquemaRenglón, máxRenglones] · arreglo = objeto.
 */
class AnesthesiaCapture
{
    /** @var array<string,string> */
    private array $errors = [];

    public static function preEvalSchema(): array
    {
        $c = AnesthesiaRecord::CATALOG;

        return [
            'date' => 'date', 'time' => 'time',
            'diagnosis' => 'str:300', 'surgery' => 'str:300',
            // Hora del último alimento o ingesta de líquidos (el formato pide la HORA, no horas de ayuno).
            'last_meal' => 'str:20',
            'history' => array_map(fn () => ['on' => 'yn', 'detail' => 'str:200'], $c['history']),
            'exam' => array_map(fn () => 'str:20', $c['exam_vitals']),
            'findings' => array_map(fn () => 'str:300', $c['exam_findings']),
            'labs' => array_map(fn () => 'str:40', $c['labs']),
            'gabinete' => array_map(fn () => 'str:300', $c['gabinete']),
            'difficult_airway' => 'yn',
            'patil_cm' => 'num:0:20',
            'asa_emergency' => 'yn',
            'goldman' => 'enum:' . implode(',', $c['goldman']),
            'raq' => 'str:120',
            'plan' => 'text',
        ];
    }

    public static function transSetupSchema(): array
    {
        $c = AnesthesiaRecord::CATALOG;
        $yn = fn (array $keys) => array_map(fn () => 'yn', $keys);

        return [
            'pre_induction' => [
                'ta' => 'str:20', 'pulso' => 'str:10', 'fr' => 'str:10', 'spo2' => 'str:10',
                'venous_site' => 'str:80', 'venous_gauge' => 'str:20', 'venous_patent' => 'yn',
                'checks' => array_map(fn () => ['on' => 'yn', 'detail' => 'str:200'], $c['pre_induction_checks']),
            ],
            'monitoring' => ['ekg_leads' => 'enum:3,5'] + $yn($c['monitoring']),
            'position' => 'str:120', 'arms' => 'enum:abducidos,aducidos',
            'tourniquet' => ['site' => 'str:80', 'pressure' => 'num:0:600', 'duration' => 'str:20'],
            'general' => [
                'induction' => 'enum:iv,inhalada', 'tot_caliber' => 'str:10', 'tot_route' => 'enum:oral,nasal',
                'cormack' => 'enum:I,II,III,IV', 'supraglottic' => 'str:80', 'attempts' => 'num:0:20',
            ] + $yn($c['general_flags']),
            'regional' => [
                'neuraxial' => 'enum:epidural,subaracnoideo,mixto', 'space' => 'str:20', 'needle' => 'str:20',
                'catheter' => 'str:40', 'access' => 'enum:media,paramedia', 'level' => 'str:20',
                'plexus' => 'str:120', 'plexus_catheter' => 'str:40',
                'plexus_flags' => $yn($c['plexus_flags']),
                'local_anesthetics' => 'str:300',
            ] + $yn($c['regional_flags']),
        ];
    }

    public static function vitalsRowSchema(): array
    {
        $row = ['t' => 'time'];
        foreach (AnesthesiaRecord::CATALOG['vitals'] as $k => [, , $min, $max]) {
            $row[$k] = "num:{$min}:{$max}";
        }

        return $row + [
            'vt' => 'num:0:3000', 'vfr' => 'num:0:80', 'paw' => 'num:0:100', 'peep' => 'num:0:40',
            'ie' => 'str:10', 'mode' => 'enum:' . implode(',', array_keys(AnesthesiaRecord::CATALOG['vent_modes'])),
        ];
    }

    public static function agentRowSchema(): array
    {
        return [
            't' => 'time', 'kind' => 'enum:' . implode(',', array_keys(AnesthesiaRecord::CATALOG['agent_kinds'])),
            'name' => 'str:120', 'dose' => 'str:60', 'route' => 'str:40',
        ];
    }

    public static function balanceSchema(): array
    {
        return array_map(fn () => 'num:0:100000', AnesthesiaRecord::CATALOG['balance']);
    }

    public static function intervalRowSchema(): array
    {
        $row = ['moment' => 'enum:' . implode(',', array_keys(RecoveryRecord::MOMENTS)), 't' => 'time'];
        foreach (array_keys(RecoveryRecord::ALDRETE) as $k) {
            $row[$k] = 'num:0:2';
        }
        $row['eva'] = 'num:0:10';
        foreach (RecoveryRecord::VITALS as $k => [, , $min, $max]) {
            $row[$k] = "num:{$min}:{$max}";
        }

        return $row;
    }

    /**
     * Normaliza un valor contra su esquema. `$path` es la llave del error de validación
     * (notación punto, la misma que usa Inertia para pintarlo junto al campo).
     */
    public function clean(mixed $value, mixed $schema, string $path): mixed
    {
        if (is_array($schema) && ($schema[0] ?? null) === 'list') {
            [, $rowSchema, $max] = $schema;
            $rows = [];
            foreach (array_values(is_array($value) ? $value : []) as $i => $row) {
                if ($i >= $max) {
                    $this->errors[$path] = "Máximo {$max} renglones.";
                    break;
                }
                $clean = $this->clean($row, $rowSchema, "{$path}.{$i}");
                // Un renglón sin ningún dato no se guarda (botón «agregar» sin llenar).
                if (array_filter($clean, fn ($v) => $v !== null && $v !== '')) {
                    $rows[] = $clean;
                }
            }

            return $rows;
        }

        if (is_array($schema)) {
            $value = is_array($value) ? $value : [];
            $out = [];
            foreach ($schema as $key => $sub) {
                $out[$key] = $this->clean($value[$key] ?? null, $sub, "{$path}.{$key}");
            }

            return $out;
        }

        if ($value === null || $value === '' || is_array($value)) {
            return null;
        }

        [$type, $arg1, $arg2] = array_pad(explode(':', $schema, 3), 3, null);
        $str = trim((string) (is_bool($value) ? ($value ? 'si' : 'no') : $value));

        switch ($type) {
            case 'str':
                return mb_substr($str, 0, (int) $arg1);
            case 'text':
                return mb_substr($str, 0, 5000);
            case 'num':
                $num = str_replace(',', '.', $str);
                if (! is_numeric($num) || $num < (float) $arg1 || $num > (float) $arg2) {
                    $this->errors[$path] = "Valor fuera de rango ({$arg1}–{$arg2}).";

                    return null;
                }

                return $num + 0;
            case 'yn':
                $v = mb_strtolower($str);
                if (in_array($v, ['si', 'sí', '1', 'true'], true)) {
                    return 'si';
                }
                if (in_array($v, ['no', '0', 'false'], true)) {
                    return 'no';
                }
                $this->errors[$path] = 'Valor inválido (Sí/No).';

                return null;
            case 'enum':
                if (! in_array($str, explode(',', $arg1), true)) {
                    $this->errors[$path] = 'Opción no válida.';

                    return null;
                }

                return $str;
            case 'time':
                if (! preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $str)) {
                    $this->errors[$path] = 'Hora inválida (HH:MM).';

                    return null;
                }

                return $str;
            case 'date':
                if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $str)) {
                    $this->errors[$path] = 'Fecha inválida.';

                    return null;
                }

                return $str;
        }

        return null;
    }

    /** Lanza la ValidationException con todos los campos fuera de esquema. */
    public function throwIfInvalid(): void
    {
        if ($this->errors) {
            throw ValidationException::withMessages($this->errors);
        }
    }
}
