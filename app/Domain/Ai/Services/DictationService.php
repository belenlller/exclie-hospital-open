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
 * Dictado inteligente de la interpretación: el médico graba audio y, en una sola llamada
 * multimodal a Gemini, se obtiene la transcripción Y la estructura en Técnica/Hallazgos/
 * Impresión/Diagnósticos CIE. No hay paso de transcripción separado (a diferencia de Exclie,
 * que usa Speech-to-Text + LLM en dos pasos): Gemini recibe el audio directamente.
 */
class DictationService
{
    public function __construct(
        private readonly GeminiClient $gemini,
        private readonly AiCreditService $credits,
    ) {}

    /**
     * @return array{text:string,structured:?array,structure_error:?string,balance:float}
     *
     * @throws AiProviderException
     */
    public function transcribeAndStructure(
        string $audioBinary,
        string $mime,
        ?int $userId = null,
        ?int $branchId = null,
    ): array {
        $feature = AiFeature::ESTRUCTURA_DICTADO;
        $model = AiModel::active()->where('slug', $feature->defaultModelSlug())->firstOrFail();

        [$audioBinary, $mime] = $this->remuxForCompat($audioBinary, $mime);

        $parts = [
            ['text' => $this->userPrompt()],
            ['inline_data' => ['mime_type' => $mime, 'data' => base64_encode($audioBinary)]],
        ];

        try {
            $result = $this->gemini->generateContent(
                modelString: $model->model_string,
                parts: $parts,
                generationConfig: [
                    'temperature' => 0.1,
                    'responseMimeType' => 'application/json',
                    'maxOutputTokens' => 4096,
                ],
                systemInstruction: $this->systemPrompt(),
            );
        } catch (AiProviderException $e) {
            $this->credits->chargeUsage(
                aiModel: $model,
                inputTokens: 0,
                outputTokens: 0,
                feature: $feature->value,
                userId: $userId,
                branchId: $branchId,
                context: 'dictado_interpretacion',
                isError: true,
            );
            throw $e;
        }

        $log = $this->credits->chargeUsage(
            aiModel: $model,
            inputTokens: $result['input_tokens'],
            outputTokens: $result['output_tokens'],
            feature: $feature->value,
            userId: $userId,
            branchId: $branchId,
            context: 'dictado_interpretacion',
            responseMs: $result['response_ms'],
        );

        $parsed = $this->parse($result['text']);

        Log::info('Dictado inteligente procesado', [
            'log_id' => $log->id,
            'has_structured' => $parsed['structured'] !== null,
        ]);

        return [
            'text' => $parsed['text'],
            'structured' => $parsed['structured'],
            'structure_error' => $parsed['structure_error'],
            'balance' => $this->credits->balance(),
        ];
    }

    /**
     * El navegador graba audio/webm;codecs=opus. Gemini documenta oficialmente wav/mp3/aiff/aac/
     * ogg/flac (no webm). Re-empaquetamos (remux, sin recodificar) a Ogg/Opus con ffmpeg si está
     * disponible — es instantáneo porque el audio ya viene en Opus. Si falla o no hay ffmpeg,
     * se manda el webm original tal cual (Gemini suele aceptarlo igual en la práctica).
     */
    private function remuxForCompat(string $audioBinary, string $mime): array
    {
        if (! Str::contains($mime, 'webm')) {
            return [$audioBinary, $mime];
        }

        $tmpIn = tempnam(sys_get_temp_dir(), 'dictado_in_').'.webm';
        $tmpOut = tempnam(sys_get_temp_dir(), 'dictado_out_').'.ogg';

        try {
            file_put_contents($tmpIn, $audioBinary);

            $result = Process::timeout(20)->run([
                'ffmpeg', '-y', '-i', $tmpIn, '-c:a', 'copy', $tmpOut,
            ]);

            if ($result->successful() && file_exists($tmpOut) && filesize($tmpOut) > 0) {
                return [file_get_contents($tmpOut), 'audio/ogg'];
            }
        } catch (\Throwable $e) {
            Log::warning('Remux de audio de dictado falló, se envía webm original', ['error' => $e->getMessage()]);
        } finally {
            @unlink($tmpIn);
            @unlink($tmpOut);
        }

        return [$audioBinary, $mime];
    }

    private function systemPrompt(): string
    {
        $prompt = <<<'PROMPT'
        Eres un asistente experto en documentación médico-quirúrgica para
        {{INSTITUCION}}. El médico dicta en voz alta
        sobre el procedimiento que acaba de realizar o interpretar. Escuchas el audio y devuelves
        ÚNICAMENTE un objeto JSON válido, sin markdown ni texto adicional.

        Reglas críticas:
        - Nunca inventes datos clínicos que no se hayan dicho.
        - Si el médico corrige algo a media frase ("perdón, digo..."), usa la versión corregida (la
          última que dijo), no la primera.
        - Si una sección no fue mencionada, su valor debe ser null (no inventes contenido de relleno).
        - Diagnósticos: usa terminología y, si es posible, código CIE-10 o CIE-11 estándar. Si el médico
          no menciona un código pero el diagnóstico es claro, infiere el código CIE más probable; si no
          estás seguro, deja "code" en null y solo llena "description".
        - Responde en español, con la redacción clínica formal que usaría un médico mexicano en un
          expediente (NOM-004-SSA3), no como transcripción literal coloquial.
        PROMPT;

        return str_replace('{{INSTITUCION}}', Institution::aiContext(), $prompt);
    }

    private function userPrompt(): string
    {
        return <<<'PROMPT'
        Transcribe este dictado médico y estructura el contenido. Devuelve EXACTAMENTE este JSON:
        {
          "transcript": "transcripción literal completa del audio",
          "tecnica": "descripción de la técnica quirúrgica/de interpretación empleada, o null",
          "hallazgos": "hallazgos clínicos/quirúrgicos descritos, redactados en prosa clínica, o null",
          "impresion": "impresión diagnóstica/conclusión, o null",
          "diagnoses": [
            {"code": "código CIE-10 u 11 si aplica, o null", "description": "nombre del diagnóstico", "is_primary": true}
          ]
        }
        Si no se mencionó ningún diagnóstico, "diagnoses" debe ser un arreglo vacío [].
        PROMPT;
    }

    /**
     * @return array{text:string,structured:?array,structure_error:?string}
     */
    private function parse(string $rawText): array
    {
        $clean = trim(preg_replace('/```(?:json)?/i', '', $rawText) ?? $rawText);
        $decoded = json_decode($clean, true);

        if (! is_array($decoded)) {
            // No se pudo estructurar: al menos devolvemos el texto crudo para no perder el dictado.
            return [
                'text' => trim($rawText),
                'structured' => null,
                'structure_error' => 'No se pudo estructurar el dictado automáticamente; revisa el texto y complétalo a mano.',
            ];
        }

        $transcript = is_string($decoded['transcript'] ?? null) ? trim($decoded['transcript']) : '';

        $diagnoses = [];
        foreach ((array) ($decoded['diagnoses'] ?? []) as $d) {
            if (! is_array($d) || empty($d['description'])) {
                continue;
            }
            $diagnoses[] = [
                'code' => is_string($d['code'] ?? null) ? trim($d['code']) : null,
                'description' => trim((string) $d['description']),
                'is_primary' => (bool) ($d['is_primary'] ?? false),
                'medical_catalog_id' => null,
            ];
        }

        $tecnica = is_string($decoded['tecnica'] ?? null) ? trim($decoded['tecnica']) : null;
        $hallazgos = is_string($decoded['hallazgos'] ?? null) ? trim($decoded['hallazgos']) : null;
        $impresion = is_string($decoded['impresion'] ?? null) ? trim($decoded['impresion']) : null;

        return [
            'text' => $transcript,
            'structured' => [
                'tecnica' => $tecnica ?: null,
                'tecnica_sugerida' => (bool) $tecnica,
                'hallazgos' => $hallazgos ?: null,
                'impresion' => $impresion ?: null,
                'impresion_sugerida' => (bool) $impresion,
                'diagnoses' => $diagnoses,
            ],
            'structure_error' => null,
        ];
    }
}
