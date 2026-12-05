<?php

namespace App\Domain\Ai\Services;

use App\Support\Institution;
use App\Domain\Ai\Enums\AiFeature;
use App\Domain\Ai\Exceptions\AiProviderException;
use App\Models\AiModel;
use App\Models\Study;
use Illuminate\Support\Str;

/**
 * "El Residente": asistente clínico que responde preguntas sobre el HISTÓRICO COMPLETO de un
 * paciente (no solo el estudio abierto) — antecedentes, alergias, y todos sus procedimientos
 * previos con sus notas/diagnósticos/recetas. Vive en el tab "Residente IA" de Procedimientos.
 */
class ResidentChatService
{
    /** Máximo de procedimientos previos a incluir en el contexto (evita reventar tokens). */
    private const MAX_STUDIES = 20;

    public function __construct(
        private readonly GeminiClient $gemini,
        private readonly AiCreditService $credits,
    ) {}

    /**
     * @param  array<int, array{role:string,text:string}>  $history
     * @return array{reply:string,balance:float}
     *
     * @throws AiProviderException
     */
    public function reply(Study $currentStudy, string $message, array $history, ?int $userId = null, ?int $branchId = null): array
    {
        $feature = AiFeature::RESIDENTE_CHAT;
        $model = AiModel::active()->where('slug', $feature->defaultModelSlug())->firstOrFail();

        $parts = [
            ['text' => $this->userPrompt($currentStudy, $message, $history)],
        ];

        try {
            $result = $this->gemini->generateContent(
                modelString: $model->model_string,
                parts: $parts,
                // maxOutputTokens alto a propósito: Gemini 2.5 Pro consume parte del presupuesto en
                // "thinking" interno antes de la respuesta visible; con 2048 la respuesta se cortaba
                // a media palabra en historiales con varios procedimientos (confirmado en pruebas).
                generationConfig: ['temperature' => 0.3, 'maxOutputTokens' => 8192],
                systemInstruction: $this->systemPrompt(),
            );
        } catch (AiProviderException $e) {
            $this->credits->chargeUsage(
                aiModel: $model, inputTokens: 0, outputTokens: 0, feature: $feature->value,
                userId: $userId, branchId: $branchId, context: 'residente_chat', isError: true,
                patientId: $currentStudy->patient_id,
            );
            throw $e;
        }

        $this->credits->chargeUsage(
            aiModel: $model,
            inputTokens: $result['input_tokens'],
            outputTokens: $result['output_tokens'],
            feature: $feature->value,
            userId: $userId,
            branchId: $branchId,
            context: 'residente_chat',
            responseMs: $result['response_ms'],
            patientId: $currentStudy->patient_id,
        );

        return [
            'reply' => trim($result['text']) ?: '(sin respuesta)',
            'balance' => $this->credits->balance(),
        ];
    }

    private function systemPrompt(): string
    {
        $prompt = <<<'PROMPT'
        Eres "El Residente", un asistente clínico dentro del expediente de
        {{INSTITUCION}}. Tu única función es
        ayudar al equipo médico a consultar el HISTÓRICO COMPLETO de UN paciente específico: sus
        antecedentes, alergias, y todos sus procedimientos previos (diagnósticos, notas quirúrgicas,
        anestesia, recetas, evolución).

        Reglas:
        - Responde SOLO con base en la información del expediente que se te da abajo. Nunca inventes
          datos clínicos que no estén ahí.
        - Si la pregunta no se puede responder con la información disponible, dilo explícitamente
          ("El expediente no registra eso") en vez de adivinar.
        - Sé conciso y clínico (como residente presentando un caso a su adscrito), no coloquial.
        - Si comparas procedimientos, cita fechas/folios para que el médico pueda verificarlo.
        - Responde en español.
        PROMPT;

        return str_replace('{{INSTITUCION}}', Institution::aiContext(), $prompt);
    }

    private function userPrompt(Study $currentStudy, string $message, array $history): string
    {
        $expediente = $this->buildPatientContext($currentStudy);

        $historyText = collect($history)
            ->map(fn ($h) => (($h['role'] ?? '') === 'assistant' ? 'Residente' : 'Médico').': '.($h['text'] ?? ''))
            ->implode("\n");

        return <<<PROMPT
        EXPEDIENTE DEL PACIENTE:
        {$expediente}

        CONVERSACIÓN PREVIA:
        {$historyText}

        PREGUNTA ACTUAL DEL MÉDICO:
        {$message}
        PROMPT;
    }

    private function buildPatientContext(Study $currentStudy): string
    {
        $patient = $currentStudy->patient;

        $lines = [];
        $lines[] = 'Paciente: '.$patient->full_name.' — '.($patient->gender ?? 'sexo no registrado')
            .', '.($patient->age !== null ? $patient->age.' años' : 'edad no registrada');
        if ($patient->curp) {
            $lines[] = 'CURP: '.$patient->curp;
        }
        if ($patient->civil_status) {
            $lines[] = 'Estado civil: '.$patient->civil_status;
        }
        if ($patient->occupation) {
            $lines[] = 'Ocupación: '.$patient->occupation;
        }

        $allergies = $patient->allergies()->get();
        $lines[] = '';
        $lines[] = 'ALERGIAS: '.($allergies->isEmpty() ? 'sin alergias registradas' : $allergies
            ->map(fn ($a) => $a->substance.($a->severity ? " ({$a->severity})" : '').($a->reaction ? " — {$a->reaction}" : ''))
            ->implode('; '));

        $antecedents = $patient->antecedents()->get()->groupBy('type');
        $lines[] = '';
        $lines[] = 'ANTECEDENTES:';
        if ($antecedents->isEmpty()) {
            $lines[] = '  Sin antecedentes registrados.';
        } else {
            foreach ($antecedents as $type => $items) {
                $label = \App\Models\PatientAntecedent::TYPES[$type] ?? $type;
                $lines[] = "  {$label}: ".$items->pluck('description')->implode('; ');
            }
        }

        $studies = $patient->studies()
            ->with([
                'studyTypes:id,name', 'diagnoses', 'surgicalNote', 'anesthesiaRecord',
                'prescriptions' => fn ($q) => $q->where('is_current', true),
                'interpretations' => fn ($q) => $q->where('is_current', true),
            ])
            ->orderByDesc('study_date')
            ->limit(self::MAX_STUDIES)
            ->get();

        $lines[] = '';
        $lines[] = 'PROCEDIMIENTOS ('.$studies->count().' en el expediente, más reciente primero):';

        foreach ($studies as $study) {
            $marker = $study->id === $currentStudy->id ? ' [ESTE ES EL PROCEDIMIENTO ABIERTO AHORA]' : '';
            $lines[] = '';
            $lines[] = "— Folio #{$study->id}{$marker} · ".optional($study->study_date)->format('d/m/Y')
                .' · '.($study->studyTypes->pluck('name')->implode(', ') ?: 'Sin tipo')
                .' · Estado: '.$study->status?->label();

            if ($study->diagnoses->isNotEmpty()) {
                $lines[] = '  Diagnósticos: '.$study->diagnoses
                    ->map(fn ($d) => trim(($d->cie_code ? "{$d->cie_code} " : '').$d->cie_title).' ('.$d->kind.')')
                    ->implode('; ');
            }

            $interp = $study->interpretations->first();
            if ($interp) {
                if ($interp->impresion) {
                    $lines[] = '  Impresión diagnóstica: '.Str::limit($interp->impresion, 400);
                }
                if ($interp->text) {
                    $lines[] = '  Hallazgos: '.Str::limit($interp->text, 400);
                }
            }

            $note = $study->surgicalNote;
            if ($note) {
                if ($note->diagnosis_pre_op || $note->diagnosis_post_op) {
                    $lines[] = '  Dx quirúrgico: pre-op '.($note->diagnosis_pre_op ?: '—').' / post-op '.($note->diagnosis_post_op ?: '—');
                }
                if ($note->operacion_realizada) {
                    $lines[] = '  Operación realizada: '.Str::limit($note->operacion_realizada, 300);
                }
                if ($note->findings) {
                    $lines[] = '  Hallazgos quirúrgicos: '.Str::limit($note->findings, 300);
                }
                if ($note->incidents) {
                    $lines[] = '  Incidentes/complicaciones: '.Str::limit($note->incidents, 300);
                }
            }

            $anes = $study->anesthesiaRecord;
            if ($anes && ($anes->asa || $anes->pre_assessment)) {
                $lines[] = '  Anestesia: ASA '.($anes->asa ?: '—')
                    .($anes->pre_assessment ? ' — '.Str::limit($anes->pre_assessment, 200) : '');
            }

            foreach ($study->prescriptions as $rx) {
                $meds = collect($rx->items ?? [])->pluck('medication')->filter()->implode(', ');
                if ($meds) {
                    $lines[] = '  Receta: '.$meds.($rx->diagnosis ? " (dx: {$rx->diagnosis})" : '');
                }
            }
        }

        return implode("\n", $lines);
    }
}
