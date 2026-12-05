<?php

namespace App\Domain\Ai\Enums;

/**
 * Funciones de IA del RIS de origen. Cada una decide su modelo por defecto (Flash económico para tareas de
 * alto volumen / extracción; Pro para razonamiento clínico). El valor string se guarda en
 * ai_usage_logs.feature para reportar el consumo por función.
 */
enum AiFeature: string
{
    // Captura
    case CAPTURA_ID_PACIENTE = 'captura_id_paciente'; // foto de identificación → datos del paciente

    // Médicos
    case DICTADO_REPORTE = 'dictado_reporte';
    case ESTRUCTURA_DICTADO = 'estructura_dictado';     // Opus separa el dictado en secciones + CIE
    case APOYO_INTERPRETACION = 'apoyo_interpretacion'; // apoyo IA radiológico (imagen) — MedGemma
    case RESIDENTE_CHAT = 'residente_chat';             // asistente clínico que revisa el histórico

    // Administración (a futuro)
    case REPORTE_NARRADO = 'reporte_narrado';

    public function label(): string
    {
        return match ($this) {
            self::CAPTURA_ID_PACIENTE => 'Captura de paciente por foto de ID',
            self::DICTADO_REPORTE => 'Dictado de reporte',
            self::ESTRUCTURA_DICTADO => 'Estructura del dictado (Opus)',
            self::APOYO_INTERPRETACION => 'Apoyo de diagnóstico (imagen)',
            self::RESIDENTE_CHAT => 'Residente (asistente clínico)',
            self::REPORTE_NARRADO => 'Reporte narrado',
        };
    }

    /** Slug del modelo por defecto (debe existir en ai_models.slug). */
    public function defaultModelSlug(): string
    {
        return match ($this) {
            // Upgrade 2026-08-07 (revisión de disponibilidad con gcloud): la clave de la app ya
            // acepta los ESTABLES gemini-3.5/3.6; se retiran los preview del camino crítico
            // (gemini-3.1-pro-preview se colgó 120 s en vivo durante un dictado).
            self::CAPTURA_ID_PACIENTE,
            self::REPORTE_NARRADO => 'gemini-3.6-flash',

            // Dictado (transcripción de audio) → Flash Lite estable más nuevo (rápido).
            self::DICTADO_REPORTE => 'gemini-3.5-flash-lite',

            self::RESIDENTE_CHAT => 'gemini-3.6-flash',

            // Estructura del dictado: Gemini 3.6 Flash ESTABLE (antes 3.1 Pro preview). El provider
            // real lo decide services.dictation.structure_provider (gemini | opus). Con degradación
            // a DICTADO_REPORTE si no responde (FormDictationService).
            self::ESTRUCTURA_DICTADO => 'gemini-3.6-flash',

            // Apoyo radiológico = MedGemma (especializado en imagen médica, vía Vertex).
            self::APOYO_INTERPRETACION => 'medgemma-radiology',
        };
    }
}
