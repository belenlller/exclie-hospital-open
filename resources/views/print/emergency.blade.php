@extends('print.layout')
@section('doc_type', 'Hoja de Urgencias')
@section('doc_folio', 'URG-' . $visit->id)
@section('doc_date', 'Fecha: ' . $visit->arrived_at->format('d/m/Y'))
@section('content')
    @include('print.partials.patient-card', ['patient' => $visit->patient, 'doctor' => null])

    <h2 class="doc-title">Hoja de Urgencias — Nota inicial y Triage</h2>
    <div class="doc-title-underline"></div>

    <table style="width:100%; border-collapse:collapse; font-size:11px; margin-bottom:12px;">
        <tr>
            <td style="padding:4px 8px; width:25%;"><span class="label">Llegada</span></td>
            <td style="padding:4px 8px;">{{ $visit->arrived_at->format('d/m/Y H:i') }}</td>
            <td style="padding:4px 8px; width:25%;"><span class="label">Estado</span></td>
            <td style="padding:4px 8px;">{{ $visit->status_label }}</td>
        </tr>
    </table>

    <div style="margin-bottom:12px;">
        <span class="label">Motivo de consulta</span>
        <div class="section-body">{!! nl2br(e($visit->chief_complaint)) !!}</div>
    </div>

    @php
        // Color imprimible del nivel (hex, no token Tailwind): mismo mapa clínico.
        $hex = [1 => '#dc2626', 2 => '#ea580c', 3 => '#d97706', 4 => '#16a34a', 5 => '#2563eb'];
    @endphp
    @if ($visit->triage_info)
        <table style="width:100%; border-collapse:collapse; font-size:11px; margin-bottom:12px;">
            <tr style="background:#f1f7f6;">
                <th style="padding:5px 8px; border:1px solid #d7deea; text-align:left;">Clasificación de triage</th>
                <th style="padding:5px 8px; border:1px solid #d7deea; text-align:left;">Tiempo objetivo</th>
                <th style="padding:5px 8px; border:1px solid #d7deea; text-align:left;">Valoró</th>
                <th style="padding:5px 8px; border:1px solid #d7deea; text-align:left;">Hora</th>
            </tr>
            <tr>
                <td style="padding:5px 8px; border:1px solid #d7deea;">
                    <span style="display:inline-block; width:10px; height:10px; border-radius:50%; background:{{ $hex[$visit->triage_level] ?? '#64748b' }}; margin-right:5px;"></span>
                    <strong>Nivel {{ $visit->triage_level }} — {{ $visit->triage_info['label'] }}</strong>
                </td>
                <td style="padding:5px 8px; border:1px solid #d7deea;">{{ $visit->triage_info['target'] }}</td>
                <td style="padding:5px 8px; border:1px solid #d7deea;">{{ $visit->triageBy?->name ?? '—' }}</td>
                <td style="padding:5px 8px; border:1px solid #d7deea;">{{ $visit->triage_at?->format('H:i') ?? '—' }}</td>
            </tr>
        </table>

        <table style="width:100%; border-collapse:collapse; font-size:11px; margin-bottom:12px;">
            <tr style="background:#f1f7f6;">
                <th style="padding:5px 8px; border:1px solid #d7deea;">T/A</th>
                <th style="padding:5px 8px; border:1px solid #d7deea;">FC (lpm)</th>
                <th style="padding:5px 8px; border:1px solid #d7deea;">FR (rpm)</th>
                <th style="padding:5px 8px; border:1px solid #d7deea;">Temp (°C)</th>
                <th style="padding:5px 8px; border:1px solid #d7deea;">SpO₂ (%)</th>
            </tr>
            <tr>
                <td style="padding:5px 8px; border:1px solid #d7deea; text-align:center;" class="tabular-nums">{{ $visit->vital_ta ?: '—' }}</td>
                <td style="padding:5px 8px; border:1px solid #d7deea; text-align:center;" class="tabular-nums">{{ $visit->vital_fc ?? '—' }}</td>
                <td style="padding:5px 8px; border:1px solid #d7deea; text-align:center;" class="tabular-nums">{{ $visit->vital_fr ?? '—' }}</td>
                <td style="padding:5px 8px; border:1px solid #d7deea; text-align:center;" class="tabular-nums">{{ $visit->vital_temp ?? '—' }}</td>
                <td style="padding:5px 8px; border:1px solid #d7deea; text-align:center;" class="tabular-nums">{{ $visit->vital_spo2 ?? '—' }}</td>
            </tr>
        </table>
    @else
        <p style="font-size:11px; color:#5b6472;">Pendiente de clasificación de triage.</p>
    @endif

    @if ($visit->notes)
        <div style="margin-bottom:10px;"><span class="label">Notas</span>
            <div class="section-body">{!! nl2br(e($visit->notes)) !!}</div></div>
    @endif

    @if ($visit->study_id)
        <p style="font-size:11px; color:#1b3556;"><strong>Desenlace:</strong> hospitalizado — procedimiento #{{ $visit->study_id }}.</p>
    @elseif ($visit->discharged_at)
        <p style="font-size:11px; color:#1b3556;"><strong>Desenlace:</strong> alta el {{ $visit->discharged_at->format('d/m/Y H:i') }}.</p>
    @endif

    <div style="margin-top:52px; text-align:center;">
        <div class="sig-line"></div>
        <p style="font-weight:bold; color:#1b3556; margin:0; font-size:12px;">
            {{ $visit->attendedBy?->name ?? $visit->triageBy?->name ?? 'Médico de Urgencias' }}
        </p>
        <p style="font-size:9.5px; color:#5b6472; margin:1px 0 0;">Médico de Urgencias</p>
    </div>
@endsection
