@extends('print.layout')
@section('doc_type', 'Nota de Egreso / Alta')
@section('doc_folio', '#' . $study->id)
@section('doc_date', 'Fecha: ' . \Carbon\Carbon::parse($study->study_date)->format('d/m/Y'))
@section('content')
    @include('print.partials.patient-card', ['patient' => $study->patient, 'study' => $study, 'doctor' => $study->doctor])

    <h2 class="doc-title">Nota de Egreso (NOM-004-SSA3 §8.9)</h2>
    <div class="doc-title-underline"></div>

    @include('print.partials.diagnoses', ['diagnoses' => $diagnoses ?? collect()])

    @php
        $schema = collect(\App\Http\Controllers\ProcedureClinicalController::NOTE_SCHEMAS['egreso'] ?? [])->keyBy('key');
        $structured = is_array($record->structured) ? $record->structured : [];
        $aldrete = $anesthesia && is_array($anesthesia->aldrete) ? $anesthesia->aldrete : [];
        $box = fn ($on) => $on ? '☒' : '☐';
        $plan = is_array($structured['planificacion_alta'] ?? null) ? $structured['planificacion_alta'] : [];
        $riesgo = is_array($structured['factores_riesgo'] ?? null) ? $structured['factores_riesgo'] : [];
        $cell = 'padding:4px 8px; border:1px solid #d7deea;';
    @endphp

    {{-- Formato de la clínica (p. 26): planificación del alta con casillas Sí/No. --}}
    <table style="width:100%; border-collapse:collapse; margin-bottom:8px; font-size:10px; table-layout:fixed;">
        <tr><td colspan="4" style="{{ $cell }} background:#f1f7f6;"><strong>Planificación del alta:</strong> a su egreso el paciente requerirá</td></tr>
        @foreach (collect($schema['planificacion_alta']['items'])->chunk(2) as $pair)
            <tr>
                @foreach ($pair as $ik => $il)
                    @php $a = $plan[$ik]['v'] ?? ''; @endphp
                    <td style="{{ $cell }} width:32%;">{{ $il }}</td>
                    <td style="{{ $cell }} font-family:'DejaVu Sans',sans-serif;">Sí {{ $box($a === 'si') }} &nbsp; No {{ $box($a === 'no') }}</td>
                @endforeach
            </tr>
        @endforeach
    </table>

    <table style="width:100%; border-collapse:collapse; margin-bottom:14px; font-size:11px;">
        <tr>
            <td style="padding:5px 8px; border:1px solid #d7deea; width:50%;"><span class="label">Fecha de ingreso</span><br>
                {{ $study->admissionRecord?->admitted_at?->format('d/m/Y H:i')
                    ?? \Carbon\Carbon::parse($study->study_date)->format('d/m/Y') }}</td>
            <td style="padding:5px 8px; border:1px solid #d7deea;"><span class="label">Fecha de egreso</span><br>
                {{ optional($record->finalized_at ?? $record->updated_at)->format('d/m/Y H:i') }}</td>
        </tr>
        <tr>
            <td style="padding:5px 8px; border:1px solid #d7deea;"><span class="label">Motivo de egreso</span><br>{{ $structured['motivo_egreso'] ?? '' }}</td>
            <td style="padding:5px 8px; border:1px solid #d7deea;"><span class="label">Estado de alta</span><br>{{ \App\Support\Clinical\NoteSchema::render($schema['estado_alta'], $structured['estado_alta'] ?? null) }}</td>
        </tr>
    </table>

    {{-- El resto de la nota, en el orden del papel. Los campos con casillas y los que ya
         salieron arriba no se repiten; las notas viejas imprimen los campos que traigan. --}}
    @foreach ($schema->except(['planificacion_alta', 'motivo_egreso', 'estado_alta', 'factores_riesgo', 'causa_muerte']) as $field)
        @php $text = \App\Support\Clinical\NoteSchema::render($field, $structured[$field['key']] ?? null); @endphp
        @if ($text !== '')
            <div style="margin-bottom:10px;"><span class="label">{{ $field['label'] }}</span>
                <div class="section-body">{!! nl2br(e($text)) !!}</div></div>
        @endif
    @endforeach

    <table style="width:100%; border-collapse:collapse; margin-bottom:12px; font-size:10.5px;">
        <tr><td style="{{ $cell }} font-family:'DejaVu Sans',sans-serif;"><span class="label">Atención de factores de riesgo</span><br>
            @foreach ($schema['factores_riesgo']['items'] as $ik => $il){{ $il }} {{ $box(!empty($riesgo[$ik])) }} &nbsp; @endforeach</td></tr>
        <tr><td style="{{ $cell }}"><span class="label">En caso de defunción anotar causa de muerte</span><br>{{ $structured['causa_muerte'] ?? '' }}</td></tr>
    </table>

    {{-- Recuperación (UCPA) con Aldrete por intervalos: si existe, MANDA sobre el Aldrete único
         viejo de la hoja de anestesia. Se imprime el de SALIDA y el mínimo vigente al autorizar. --}}
    @php
        $recovery = $study->recoveryRecord ?? null;
        $aldreteSalida = $recovery?->exitScore();
        $aldreteMin = $recovery?->discharge_min_score ?? (int) \App\Models\Setting::get(\App\Models\RecoveryRecord::MIN_SETTING, 8);
    @endphp
    @if ($aldreteSalida !== null)
        <div style="margin-bottom:12px;"><span class="label">Recuperación postanestésica — Escala de Aldrete (NOM-026)</span>
            <div class="section-body">
                Aldrete de salida ({{ $recovery->aldrete_version === 'modificado' ? 'modificado' : 'clásico' }}): <strong>{{ $aldreteSalida }}/10</strong>
                — mínimo para egreso {{ $aldreteMin }}
                ({{ $aldreteSalida >= $aldreteMin ? 'apto para egreso' : 'bajo el mínimo' }})
                @if ($recovery->discharge_override_reason)
                    · Egreso autorizado bajo el mínimo: {{ $recovery->discharge_override_reason }}
                @endif
            </div>
        </div>
    @elseif (count($aldrete) || ($anesthesia?->aldrete_total !== null))
        <div style="margin-bottom:12px;"><span class="label">Recuperación postanestésica — Escala de Aldrete (NOM-026)</span>
            <div class="section-body">
                @foreach ($aldrete as $k => $v){{ ucfirst($k) }}: {{ $v }}@if (! $loop->last) · @endif @endforeach
                @if ($anesthesia?->aldrete_total !== null)
                    — Total: <strong>{{ $anesthesia->aldrete_total }}/10</strong>
                    ({{ $anesthesia->discharge_fit ? 'apto para egreso' : 'NO apto para egreso' }})
                @endif
            </div>
        </div>
    @endif

    @php $di = $prescription && is_array($prescription->discharge_instructions) ? $prescription->discharge_instructions : []; @endphp
    @if (count($di))
        <div style="margin-bottom:12px;"><span class="label">Instrucciones postoperatorias entregadas por escrito (NOM-026)</span>
            <div class="section-body">
                <ul style="margin:4px 0 0 16px; padding:0;">
                    @foreach ($di as $inst)
                        <li>{{ is_array($inst) ? implode(' ', array_filter($inst)) : $inst }}</li>
                    @endforeach
                </ul>
            </div>
        </div>
    @endif

    <table style="width:100%; margin-top:52px; font-size:11px;">
        <tr>
            <td style="width:50%; text-align:center; padding:0 14px;">
                @if(!empty($signature))
                    <img src="{{ $signature }}" alt="Firma autógrafa" style="height:64px; width:auto; margin-bottom:-14px;">
                @endif
                <div class="sig-line"></div>
                <p style="font-weight:bold; color:#1b3556; margin:0;">{{ $record->author?->name ?? 'Médico responsable' }}</p>
                <p style="font-size:9.5px; color:#5b6472; margin:1px 0 0;">Médico que autoriza el egreso</p>
            </td>
            <td style="width:50%; text-align:center; padding:0 14px;">
                <div class="sig-line"></div>
                <p style="font-weight:bold; color:#1b3556; margin:0;">Paciente / adulto responsable</p>
                <p style="font-size:9.5px; color:#5b6472; margin:1px 0 0;">
                    Recibí instrucciones postoperatorias y recomendaciones por escrito
                    @if (!empty($structured['acompanante'])) — {{ $structured['acompanante'] }} @endif
                </p>
            </td>
        </tr>
    </table>
    <p style="font-size:9px; color:#8a93a3; margin:8px 0 0; text-align:center;">
        Versión {{ $record->version }} · Finalizada: {{ optional($record->finalized_at)->format('d/m/Y H:i') ?? 'BORRADOR' }}
    </p>
@endsection
