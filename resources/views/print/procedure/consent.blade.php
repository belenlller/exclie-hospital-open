@extends('print.layout')
@section('doc_type', 'Consentimiento Informado')
@section('doc_folio', '#' . $study->id)
@section('doc_date', 'Fecha: ' . \Carbon\Carbon::parse($study->study_date)->format('d/m/Y'))
@section('content')
    @include('print.partials.patient-card', ['patient' => $study->patient, 'study' => $study, 'doctor' => $study->doctor])

    @php $surgery = $study->surgery; @endphp

    @foreach ($records as $consent)
        <h2 class="doc-title">Consentimiento — {{ \App\Models\ConsentForm::TYPES[$consent->type] ?? ucfirst($consent->type) }}</h2>
        <div class="doc-title-underline"></div>

        {{-- Programación: lugar/procedimiento/fecha-hora se pueblan de datos, nunca pre-impresos. --}}
        @if ($surgery)
            <table style="width:100%; border-collapse:collapse; font-size:11px; margin-bottom:10px;">
                <tr>
                    <td style="padding:4px 8px; border:1px solid #d7deea; width:40%;">{{-- Si la cirugía no capturó el nombre del procedimiento, se cae al servicio del
                             estudio en vez de imprimir «—»: el dato existe y el propio texto del
                             consentimiento, más abajo, ya lo menciona. --}}
                        <span class="label">Procedimiento programado</span><br>{{ $surgery->procedure_planned ?: ($study->studyTypes->pluck('name')->join(', ') ?: '—') }}@if($surgery->laterality) · {{ ucfirst($surgery->laterality) }}@endif</td>
                    <td style="padding:4px 8px; border:1px solid #d7deea; width:35%;"><span class="label">Lugar donde se realiza</span><br>{{ $surgery->branch?->name ?? config('app.name') }}@if($surgery->operatingRoom) · {{ $surgery->operatingRoom->name }}@endif</td>
                    <td style="padding:4px 8px; border:1px solid #d7deea; width:25%;"><span class="label">Programado para</span><br>{{ optional($surgery->scheduled_start)->format('d/m/Y H:i') ?? '—' }}</td>
                </tr>
            </table>
        @endif

        @if (blank($consent->content))
            {{-- Sin texto capturado: renglones para redactar/pegar el consentimiento a mano. --}}
            <table style="width:100%; border-collapse:collapse; margin-bottom:16px;">
                @include('print.partials.blank-rows', ['cols' => 1, 'rows' => 12])
            </table>
        @else
            {{-- El texto es la COPIA guardada al crear el consentimiento (plantilla de Doc. Legales
                 vigente en ese momento): cambiar la plantilla no altera lo ya emitido (NOM-004). --}}
            <div class="section-body" style="margin-bottom:16px; text-align:justify;">{!! nl2br(e($consent->content)) !!}</div>
        @endif

        @if ($consent->type === 'procedimiento')
            {{-- Campos del formato de la clínica (p. 7). Lo no capturado sale con renglón para
                 llenarse a mano. --}}
            @php
                $d = $consent->details ?? [];
                $urg = $d['urgency'] ?? null;
                $line = '<span style="display:inline-block; min-width:60%; border-bottom:1px solid #8a93a3;">&nbsp;</span>';
            @endphp
            <table class="consent-fields" style="width:100%; border-collapse:collapse; font-size:11px; margin-bottom:12px;">
                <tr><td style="padding:4px 0;"><span class="label">Yo</span>
                    @if (! empty($d['granted_by'])) <strong>{{ $d['granted_by'] }}</strong> @else {!! $line !!} @endif</td></tr>
                <tr><td style="padding:4px 0;"><span class="label">Procedimiento o intervención quirúrgica:</span>
                    &nbsp; Electiva ( {{ $urg === 'electiva' ? 'X' : ' ' }} ) &nbsp;&nbsp; Urgente ( {{ $urg === 'urgente' ? 'X' : ' ' }} )</td></tr>
                @foreach (['previous_diagnosis', 'planned_procedure', 'risks', 'benefits', 'alternatives'] as $field)
                    <tr><td style="padding:4px 0;">
                        <span class="label">{{ \App\Models\ConsentForm::PROCEDURE_DETAIL_FIELDS[$field] }}:</span><br>
                        @if (! empty($d[$field])) {!! nl2br(e($d[$field])) !!} @else {!! $line !!}<br>{!! $line !!} @endif
                    </td></tr>
                @endforeach
            </table>
        @endif

        {{-- NOM-004 §10.1.1: paciente/representante + médico + DOS testigos (formato de referencia: 5 firmas). --}}
        <table style="width:100%; margin-top:40px; page-break-inside:avoid;"><tr>
            <td style="text-align:center; width:50%; padding:0 10px;">
                <div class="sig-line" style="margin-bottom:6px;"></div>
                <span style="font-size:11px; color:#1b3556; font-weight:bold;">Nombre completo y firma del paciente</span>
            </td>
            <td style="text-align:center; width:50%; padding:0 10px;">
                <div class="sig-line" style="margin-bottom:6px;"></div>
                <span style="font-size:11px; color:#1b3556;">Nombre completo, <u>parentesco</u> y firma del representante legal</span><br>
                <span style="font-size:9px; color:#8a93a3;">(solo si el paciente no firma por sí mismo)</span>
            </td>
        </tr></table>
        <table style="width:100%; margin-top:34px; page-break-inside:avoid;"><tr>
            <td style="text-align:center; width:34%; padding:0 8px;">
                <div class="sig-line" style="margin-bottom:6px;"></div>
                <span style="font-size:11px; color:#1b3556;">Médico tratante @if($study->doctor) · {{ $study->doctor->name }} @endif</span>
            </td>
            <td style="text-align:center; width:33%; padding:0 8px;">
                <div class="sig-line" style="margin-bottom:6px;"></div>
                <span style="font-size:11px; color:#1b3556;">Testigo 1 @if($consent->witness) · {{ $consent->witness }} @endif</span>
            </td>
            <td style="text-align:center; width:33%; padding:0 8px;">
                <div class="sig-line" style="margin-bottom:6px;"></div>
                <span style="font-size:11px; color:#1b3556;">Testigo 2 @if($consent->witness2) · {{ $consent->witness2 }} @endif</span>
            </td>
        </tr></table>
        <p style="font-size:9px; color:#8a93a3; text-align:center; margin-top:8px;">
            @if($consent->signed_at) Firmado el {{ $consent->signed_at->format('d/m/Y H:i') }} @else Pendiente de firma @endif
        </p>
        @if ($consent->type === 'procedimiento')
            <p style="font-size:9px; color:#8a93a3; text-align:center; margin-top:2px;">
                De requerirse transfusión de sangre o sus componentes, se recabará la carta de
                consentimiento específica (NOM-253-SSA1-2012); no queda autorizada por este documento.
            </p>
        @endif
        @if (! $loop->last)<div style="page-break-after:always;"></div>@endif
    @endforeach
@endsection
