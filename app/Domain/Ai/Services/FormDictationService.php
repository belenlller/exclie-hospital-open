<?php

namespace App\Domain\Ai\Services;

use App\Support\Institution;
use App\Domain\Ai\Enums\AiFeature;
use App\Domain\Ai\Exceptions\AiProviderException;
use App\Models\AiModel;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

/**
 * Dictado inteligente GENÉRICO para cualquier formulario del sistema. El médico dicta libremente y
 * la IA reparte el contenido entre los campos que se le declaran (nota de ingreso, exploración
 * física, enfermería, anestesia, evoluciones, etc.). A diferencia de DictationService (atado a las
 * secciones de la interpretación) y de InsuranceReportService (atado a los PDFs de aseguradoras),
 * este recibe el ESQUEMA de campos como parámetro, así el mismo backend sirve a todas las pantallas.
 *
 * ANCLAJE A EVIDENCIA (2026-08-13): el modelo debe citar, por cada campo, el fragmento literal de la
 * transcripción donde el médico dijo ese dato; `parse()` verifica la cita contra el transcript y
 * descarta el campo si no aparece. Nació de un caso real en una demostración: un dictado corto de
 * demo llenó 11 de 11 campos de la nota quirúrgica con contenido fabricado (logs 2026-08-13 10:58 y
 * 11:00). La regla "no inventes" del prompt es una súplica que el modelo puede ignorar; la
 * verificación de la cita es un candado que no puede.
 */
class FormDictationService
{
    public function __construct(
        private readonly GeminiClient $gemini,
        private readonly AiCreditService $credits,
    ) {}

    /**
     * @param  string  $audioBinary  audio grabado en el navegador
     * @param  array<int, array{key:string,label:string,type?:string,hint?:string}>  $fields  campos a llenar
     * @param  string|null  $context  contexto libre ("Nota de ingreso de Juan Pérez, 45 años") para orientar a la IA
     * @return array{transcript:string,fields:array<string,mixed>,fields_filled:int,fields_dropped:int,balance:float}
     *
     * @throws AiProviderException
     */
    public function dictateForm(
        string $audioBinary,
        string $mime,
        array $fields,
        ?string $context = null,
        ?int $userId = null,
        ?int $branchId = null,
    ): array {
        $feature = AiFeature::ESTRUCTURA_DICTADO;
        $model = AiModel::active()->where('slug', $feature->defaultModelSlug())->firstOrFail();
        // Plan B (2026-08-07: gemini-3.1-pro-preview se colgó 120 s en vivo): si el modelo
        // primario no responde, se degrada al modelo rápido de dictado y el médico no se entera.
        $fallback = AiModel::active()->where('slug', AiFeature::DICTADO_REPORTE->defaultModelSlug())
            ->where('id', '!=', $model->id)->first();

        // Normaliza y limita los campos declarados por el cliente (defensa: no confiar en el front).
        // type=list → renglones repetibles; item_fields declara las columnas de cada renglón.
        $fields = collect($fields)
            ->filter(fn ($f) => is_array($f) && ! empty($f['key']) && ! empty($f['label']))
            ->take(80)
            ->map(fn ($f) => [
                'key' => (string) $f['key'],
                'label' => (string) $f['label'],
                'type' => in_array($f['type'] ?? 'text', ['text', 'textarea', 'number', 'date', 'list'], true) ? ($f['type'] ?? 'text') : 'text',
                'hint' => isset($f['hint']) ? (string) $f['hint'] : null,
                'item_fields' => ($f['type'] ?? '') === 'list'
                    ? collect($f['item_fields'] ?? [])
                        ->filter(fn ($s) => is_array($s) && ! empty($s['key']) && ! empty($s['label']))
                        ->take(20)
                        ->map(fn ($s) => [
                            'key' => (string) $s['key'],
                            'label' => (string) $s['label'],
                            'type' => in_array($s['type'] ?? 'text', ['text', 'textarea', 'number', 'date'], true) ? ($s['type'] ?? 'text') : 'text',
                        ])
                        ->values()
                        ->all()
                    : null,
            ])
            // Una lista sin columnas declaradas no es capturable: se degrada a descartada.
            ->reject(fn ($f) => $f['type'] === 'list' && empty($f['item_fields']))
            ->values()
            ->all();

        if (empty($fields)) {
            throw new AiProviderException('No se declararon campos para el dictado.', 422);
        }

        [$audioBinary, $mime] = $this->remuxForCompat($audioBinary, $mime);

        $parts = [
            ['text' => $this->userPrompt($fields, $context)],
            ['inline_data' => ['mime_type' => $mime, 'data' => base64_encode($audioBinary)]],
        ];

        $generationConfig = [
            'temperature' => 0.1,
            'responseMimeType' => 'application/json',
            'maxOutputTokens' => 8192,
        ];
        // Timeout por intento MENOR al global (120 s): con degradación, el peor caso para el
        // médico son ~2 intentos cortos y no un solo intento eterno que muere en cURL 28.
        $timeout = (int) config('services.gemini.dictation_timeout', 55);

        try {
            $result = $this->gemini->generateContent(
                modelString: $model->model_string,
                parts: $parts,
                generationConfig: $generationConfig,
                systemInstruction: $this->systemPrompt(),
                timeoutSeconds: $timeout,
            );
        } catch (AiProviderException $e) {
            if (! $fallback) {
                $this->credits->chargeUsage(
                    aiModel: $model, inputTokens: 0, outputTokens: 0, feature: $feature->value,
                    userId: $userId, branchId: $branchId, context: 'dictado_formulario', isError: true,
                );
                throw $e;
            }

            Log::warning('Dictado de formulario: modelo primario falló, degradando al rápido', [
                'primary' => $model->model_string,
                'fallback' => $fallback->model_string,
                'error' => $e->getMessage(),
            ]);

            $model = $fallback;
            try {
                $result = $this->gemini->generateContent(
                    modelString: $model->model_string,
                    parts: $parts,
                    generationConfig: $generationConfig,
                    systemInstruction: $this->systemPrompt(),
                    timeoutSeconds: $timeout,
                );
            } catch (AiProviderException $e2) {
                $this->credits->chargeUsage(
                    aiModel: $model, inputTokens: 0, outputTokens: 0, feature: $feature->value,
                    userId: $userId, branchId: $branchId, context: 'dictado_formulario', isError: true,
                );
                throw new AiProviderException(
                    'El servicio de dictado no respondió (se intentó con dos modelos). Intenta de nuevo en unos segundos.',
                    502,
                    $e2,
                );
            }
        }

        $log = $this->credits->chargeUsage(
            aiModel: $model,
            inputTokens: $result['input_tokens'],
            outputTokens: $result['output_tokens'],
            feature: $feature->value,
            userId: $userId,
            branchId: $branchId,
            context: 'dictado_formulario',
            responseMs: $result['response_ms'],
        );

        $parsed = $this->parse($result['text'], $fields);

        Log::info('Dictado de formulario procesado', [
            'log_id' => $log->id,
            'fields_declared' => count($fields),
            'fields_filled' => $parsed['fields_filled'],
            'fields_dropped' => $parsed['fields_dropped'],
        ]);

        return $parsed + ['balance' => $this->credits->balance()];
    }

    /**
     * El navegador graba audio/webm;codecs=opus. Gemini documenta wav/mp3/ogg/flac (no webm).
     * Re-empaquetamos a Ogg/Opus con ffmpeg (copia sin recodificar, instantáneo) si está disponible;
     * si falla, se manda el webm original (Gemini suele aceptarlo igual en la práctica).
     */
    private function remuxForCompat(string $audioBinary, string $mime): array
    {
        if (! Str::contains($mime, 'webm')) {
            return [$audioBinary, $mime];
        }

        $tmpIn = tempnam(sys_get_temp_dir(), 'formdict_in_').'.webm';
        $tmpOut = tempnam(sys_get_temp_dir(), 'formdict_out_').'.ogg';

        try {
            file_put_contents($tmpIn, $audioBinary);
            $result = Process::timeout(20)->run(['ffmpeg', '-y', '-i', $tmpIn, '-c:a', 'copy', $tmpOut]);
            if ($result->successful() && file_exists($tmpOut) && filesize($tmpOut) > 0) {
                return [file_get_contents($tmpOut), 'audio/ogg'];
            }
        } catch (\Throwable $e) {
            Log::warning('Remux de audio (dictado formulario) falló, se envía original', ['error' => $e->getMessage()]);
        } finally {
            @unlink($tmpIn);
            @unlink($tmpOut);
        }

        return [$audioBinary, $mime];
    }

    private function systemPrompt(): string
    {
        $prompt = <<<'PROMPT'
        Eres un asistente de documentación clínica para
        {{INSTITUCION}}. El personal médico dicta en voz alta y tú
        repartes el contenido entre los campos del formulario que se te indican. Respondes ÚNICAMENTE
        con un objeto JSON válido, sin markdown ni texto adicional.

        Reglas críticas:
        - NUNCA inventes, deduzcas ni completes información clínica. Esto alimenta un EXPEDIENTE
          CLÍNICO (NOM-004-SSA3): un dato fabricado es un error grave; un campo vacío no lo es.
        - Solo llena un campo si el dictado contiene información EXPLÍCITA para él. Si el médico no
          lo dijo, OMÍTELO del JSON. No lo infieras de lo que es "típico" del procedimiento, no
          pongas cadenas vacías, ni "N/A", ni "sin datos", ni valores por defecto.
        - Por cada campo que llenes DEBES incluir "evidence": el fragmento LITERAL de tu propia
          transcripción donde el médico dijo ese dato. Si no puedes citar un fragmento literal, ese
          campo NO se llena. Las citas se verifican automáticamente contra la transcripción y el
          campo se DESCARTA si no coincide — inventar una cita no sirve de nada.
        - Es correcto y esperado devolver POCOS campos. Un dictado de dos frases llena dos campos,
          no once. No intentes cubrir el formulario completo.
        - Los campos de tipo "list" son RENGLONES REPETIBLES (ej. varias soluciones, varios
          medicamentos): devuelve un array de objetos, un objeto POR CADA elemento que el médico
          dictó, cada uno con su propia "evidence". Tres medicamentos dictados = tres renglones.
          No fusiones elementos distintos en un renglón ni agregues renglones no dictados.
        - Empareja cada dato dictado con el campo cuyo significado le corresponda mejor.
        - Para campos de tipo "number" devuelve solo el número (sin unidades). Para "date" usa AAAA-MM-DD.
        - Si el médico corrige algo a media frase ("perdón, digo..."), usa la versión corregida.
        - El "value" se redacta en español con terminología médica formal (NOM-004-SSA3); el
          "evidence", en cambio, va literal, tal como se dijo.
        PROMPT;

        return str_replace('{{INSTITUCION}}', Institution::aiContext(), $prompt);
    }

    private function userPrompt(array $fields, ?string $context): string
    {
        $fieldList = collect($fields)->map(function ($f) {
            $line = "- \"{$f['key']}\" — {$f['label']} (tipo: {$f['type']})";
            if ($f['hint']) {
                $line .= " · {$f['hint']}";
            }
            if ($f['type'] === 'list') {
                $cols = collect($f['item_fields'])
                    ->map(fn ($s) => "\"{$s['key']}\" ({$s['label']}, {$s['type']})")
                    ->implode(', ');
                $line .= "\n  Columnas de cada renglón: {$cols}";
            }

            return $line;
        })->implode("\n");

        $contextBlock = $context
            ? "Contexto: {$context}\n\n"
            : '';

        return <<<PROMPT
        {$contextBlock}Campos del formulario que PODRÍAS llenar (usa EXACTAMENTE la llave entre comillas):
        {$fieldList}

        Escucha el audio y devuelve este JSON:
        {
          "transcript": "transcripción literal completa del audio",
          "fields": {
            "campo_simple": {
              "value": "valor a escribir en el campo",
              "evidence": "fragmento literal de transcript donde el médico dijo esto"
            },
            "campo_tipo_list": [
              { "value": { "columna": "valor", ... }, "evidence": "fragmento literal para ESTE renglón" }
            ]
          }
        }
        Incluye en "fields" SOLO los campos que el médico dictó de forma explícita, cada uno con su
        "evidence" copiada literal desde "transcript" (en las listas, una por renglón). Los campos y
        renglones sin evidencia verificable se descartan automáticamente del lado del servidor.
        PROMPT;
    }

    /**
     * @param  array<int, array{key:string,label:string,type:string,hint:?string}>  $fields
     * @return array{transcript:string,fields:array<string,mixed>,fields_filled:int,fields_dropped:int}
     */
    private function parse(string $rawText, array $fields): array
    {
        $clean = trim(preg_replace('/```(?:json)?/i', '', $rawText) ?? $rawText);
        $decoded = json_decode($clean, true);

        if (! is_array($decoded)) {
            return ['transcript' => trim($rawText), 'fields' => [], 'fields_filled' => 0, 'fields_dropped' => 0];
        }

        $transcript = is_string($decoded['transcript'] ?? null) ? trim($decoded['transcript']) : '';
        $normTranscript = $this->normalizeForMatch($transcript);

        // Índice por llave para validar y castear según el tipo declarado.
        $byKey = collect($fields)->keyBy('key');

        $out = [];
        $dropped = [];
        foreach ((array) ($decoded['fields'] ?? []) as $key => $entry) {
            if (! $byKey->has($key)) {
                continue;
            }

            $field = $byKey->get($key);

            // Listas (renglones repetibles): cada renglón trae su propia cita y se verifica
            // por separado — un renglón inventado cae sin arrastrar a los demás.
            if ($field['type'] === 'list') {
                $rows = [];
                foreach (is_array($entry) ? array_values($entry) : [] as $i => $row) {
                    $rowValue = is_array($row) ? ($row['value'] ?? null) : null;
                    $rowEvidence = is_array($row) ? (string) ($row['evidence'] ?? '') : '';
                    if (! is_array($rowValue) || $rowValue === []) {
                        continue;
                    }
                    if (! $this->evidenceSupported($rowEvidence, $normTranscript)) {
                        $dropped[] = "{$key}[{$i}]";

                        continue;
                    }
                    $clean = [];
                    foreach ($field['item_fields'] as $sub) {
                        $v = $rowValue[$sub['key']] ?? null;
                        if ($v === null || $v === '') {
                            continue;
                        }
                        $clean[$sub['key']] = $this->castScalar($v, $sub['type']);
                    }
                    if ($clean !== []) {
                        $rows[] = $clean;
                    }
                }
                if ($rows !== []) {
                    $out[$key] = $rows;
                }

                continue;
            }

            // Forma esperada: {value, evidence}. Si llega la forma vieja (string suelto) no hay cita
            // que verificar: no entra al expediente y cuenta como descartado, para que el médico vea
            // "no coincide con lo dictado" y no un "no se detectaron datos" que lo despistaría.
            if (! is_array($entry)) {
                if ($entry !== null && $entry !== '') {
                    $dropped[] = $key;
                }

                continue;
            }

            $value = $entry['value'] ?? null;
            $evidence = (string) ($entry['evidence'] ?? '');

            if ($value === null || $value === '') {
                continue;
            }

            if (! $this->evidenceSupported($evidence, $normTranscript)) {
                $dropped[] = $key;

                continue;
            }

            $out[$key] = $this->castScalar($value, $field['type']);
        }

        if ($dropped !== []) {
            // Sin PHI: solo las llaves, nunca el contenido descartado.
            Log::warning('Dictado: campos descartados por no tener respaldo en la transcripción', [
                'dropped_keys' => $dropped,
            ]);
        }

        return [
            'transcript' => $transcript,
            'fields' => $out,
            'fields_filled' => count($out),
            'fields_dropped' => count($dropped),
        ];
    }

    /** Cast según el tipo declarado del campo/columna. */
    private function castScalar(mixed $value, string $type): mixed
    {
        return match ($type) {
            'number' => is_numeric($value) ? 0 + $value : (is_string($value) ? trim($value) : $value),
            default => is_string($value) ? trim($value) : (string) $value,
        };
    }

    /**
     * Candado anti-invención: la cita que el modelo dice haber oído debe existir REALMENTE en la
     * transcripción. Se compara normalizado (sin acentos, sin puntuación, sin mayúsculas) porque el
     * modelo suele "limpiar" la cita al copiarla; si no calza literal, se acepta con una cobertura
     * de ≥80% de las palabras significativas, umbral que sigue descartando texto fabricado de cero.
     */
    private function evidenceSupported(string $evidence, string $normTranscript): bool
    {
        $normEvidence = $this->normalizeForMatch($evidence);
        if ($normEvidence === '' || $normTranscript === '') {
            return false;
        }

        if (str_contains($normTranscript, $normEvidence)) {
            return true;
        }

        $words = array_values(array_filter(
            explode(' ', $normEvidence),
            fn ($w) => mb_strlen($w) > 3,
        ));
        // Una cita de una sola palabra significativa no es verificable: no se acepta.
        if (count($words) < 2) {
            return false;
        }

        $hits = count(array_filter($words, fn ($w) => str_contains($normTranscript, $w)));

        return ($hits / count($words)) >= 0.8;
    }

    /** Normaliza para comparar: minúsculas, sin acentos, sin puntuación, espacios colapsados. */
    private function normalizeForMatch(string $s): string
    {
        $s = mb_strtolower($s, 'UTF-8');
        $s = strtr($s, [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u',
            'à' => 'a', 'è' => 'e', 'ì' => 'i', 'ò' => 'o', 'ù' => 'u',
            'ü' => 'u', 'ñ' => 'n',
        ]);
        $s = preg_replace('/[^a-z0-9]+/', ' ', $s) ?? $s;

        return trim(preg_replace('/\s+/', ' ', $s) ?? $s);
    }
}
