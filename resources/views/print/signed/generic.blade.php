{{-- Documento firmado genérico (notas NOM-004, nota quirúrgica, solicitud de laboratorio, consentimiento, informe,
     constancia). Se pinta SOLO desde el snapshot firmado; las variables las pasa IssuedDocumentRenderer. --}}
@extends('print.layout')
@section('doc_type', $c['titulo'] ?? $typeLabel)
@section('doc_folio', $doc->folio_display)
@section('doc_date', 'Emitido: '.$local($s['issued_at_utc'] ?? null))
@section('foot_note')
    @if (! empty($s['demo']))<div class="legal" style="color:#b00020; font-weight:700;">{{ \App\Domain\Signing\Services\SigningDemo::BAND }}</div>@endif
    <div class="legal">Documento firmado con {{ ! empty($s['demo']) ? 'certificado de demostración' : 'e.firma (FEA, SAT)' }}. Folio {{ $doc->folio_display }} · verifique en {{ $doc->verificationUrl() }}</div>
@endsection
@section('content')
    @include('print.signed.partials.head')

    <h2 class="doc-title">{{ $c['titulo'] ?? $typeLabel }}</h2>
    <div class="doc-title-underline"></div>

    @if (!empty($c['destinatario']))
        <p style="margin:0 0 10px;"><strong>{{ $c['destinatario'] }}</strong></p>
    @endif

    @if (!empty($c['diagnosticos']))
        <div style="margin-bottom:10px;"><span class="label">Diagnósticos</span>
            <ul style="margin:3px 0 0; padding-left:18px;">@foreach ($c['diagnosticos'] as $d)<li>{{ $d }}</li>@endforeach</ul></div>
    @endif

    @if (!empty($c['estudios']))
        <span class="label">Estudios solicitados</span>
        <table class="grid" style="font-size:11px; margin:4px 0 10px;">
            <tr style="background:#f1f7f6;"><th style="text-align:left;">Estudio</th><th style="text-align:left; width:22%;">LOINC</th></tr>
            @foreach ($c['estudios'] as $st)
                <tr><td>{{ $st['estudio'] }}</td><td style="font-family:monospace;">{{ $st['loinc'] ?? '' }}</td></tr>
            @endforeach
        </table>
        @if (!empty($c['indicaciones']))
            <div style="margin-bottom:10px;"><span class="label">Indicaciones</span><div class="section-body">{!! nl2br(e($c['indicaciones'])) !!}</div></div>
        @endif
        @if (!empty($c['diagnostico_presuntivo']))
            <div style="margin-bottom:10px;"><span class="label">Diagnóstico presuntivo</span>
                <div class="section-body">{{ implode(' · ', (array) $c['diagnostico_presuntivo']) }}</div></div>
        @endif
    @endif

    @foreach ($c['secciones'] ?? [] as $sec)
        <div style="margin-bottom:10px; page-break-inside:avoid;"><span class="label">{{ $sec['titulo'] }}</span>
            <div class="section-body">{!! nl2br(e($sec['texto'])) !!}</div></div>
    @endforeach

    @if (!empty($c['reposo_desde']))
        <p><strong>Reposo:</strong> del {{ \Illuminate\Support\Carbon::parse($c['reposo_desde'])->format('d/m/Y') }}@if (!empty($c['reposo_hasta'])) al {{ \Illuminate\Support\Carbon::parse($c['reposo_hasta'])->format('d/m/Y') }}@endif.</p>
    @endif

    @if (!empty($c['firmado_por_paciente_utc']))
        <p style="font-size:11px;">Firmado por el paciente o su representante el {{ $local($c['firmado_por_paciente_utc']) }}.
            @if (!empty($c['testigos'])) Testigos: {{ implode(' · ', $c['testigos']) }}.@endif</p>
    @endif

    @include('print.signed.partials.seal')
@endsection
