{{-- Receta firmada (una por grupo COFEPRIS). Se pinta SOLO desde el snapshot firmado. Denominación genérica
     primero (RIS art. 31), luego el nombre capturado. --}}
@extends('print.layout')
@section('doc_type', $c['titulo'] ?? 'Receta médica')
@section('doc_folio', $doc->folio_display)
@section('doc_date', 'Emitida: '.$local($s['issued_at_utc'] ?? null))
@section('foot_note')
    @if (! empty($s['demo']))<div class="legal" style="color:#b00020; font-weight:700;">{{ \App\Domain\Signing\Services\SigningDemo::BAND }}</div>@endif
    <div class="legal">Receta firmada con {{ ! empty($s['demo']) ? 'certificado de demostración' : 'e.firma (FEA, SAT)' }}. Folio {{ $doc->folio_display }} · verifique en {{ $doc->verificationUrl() }}</div>
@endsection
@section('content')
    @include('print.signed.partials.head')

    <h2 class="doc-title">{{ $c['titulo'] ?? 'Receta médica' }}</h2>
    <div class="doc-title-underline"></div>
    <p style="text-align:center; font-weight:700; color:#2f5cc4; margin:-6px 0 12px;">{{ $c['leyenda'] ?? '' }}</p>

    @if (!empty($c['medicamentos']))
        <table class="grid" style="font-size:11px;">
            <tr style="background:#f1f7f6;">
                <th style="text-align:left;">Medicamento</th><th style="text-align:left;">Dosis</th><th style="text-align:left;">Vía</th>
                <th style="text-align:left;">Frecuencia</th><th style="text-align:left;">Duración</th><th style="text-align:left;">Cantidad</th>
            </tr>
            @foreach ($c['medicamentos'] as $m)
                <tr>
                    <td><strong>{{ !empty($m['generico']) ? $m['generico'] : $m['medicamento'] }}</strong>
                        @if (!empty($m['generico']) && mb_strtolower($m['generico']) !== mb_strtolower($m['medicamento'])) <span style="color:#5b6472;">({{ $m['medicamento'] }})</span>@endif
                        @isset($m['presentacion'])<br><span style="color:#5b6472;">{{ $m['presentacion'] }}</span>@endisset</td>
                    <td>{{ $m['dosis'] ?? '' }}</td><td>{{ $m['via'] ?? '' }}</td><td>{{ $m['frecuencia'] ?? '' }}</td>
                    <td>{{ $m['duracion'] ?? '' }}</td><td>{{ $m['cantidad'] ?? '' }}</td>
                </tr>
                @isset($m['indicaciones'])
                    <tr><td colspan="6" style="font-size:10px; color:#5b6472; border-top:none;">↳ {{ $m['indicaciones'] }}</td></tr>
                @endisset
            @endforeach
        </table>
    @endif

    @if (!empty($c['soluciones']))
        <div style="margin-top:12px;"><span class="label">Soluciones</span>
            <table class="grid" style="font-size:11px; margin-top:4px;">
                <tr style="background:#f1f7f6;"><th style="text-align:left;">Solución</th><th style="text-align:left;">Volumen</th><th style="text-align:left;">Tiempo</th><th style="text-align:left;">Velocidad</th><th style="text-align:left;">Aditivos</th></tr>
                @foreach ($c['soluciones'] as $sol)
                    <tr><td>{{ $sol['solucion'] }}</td><td>{{ $sol['volumen'] ?? '' }}</td><td>{{ $sol['tiempo'] ?? '' }}</td><td>{{ $sol['velocidad'] ?? '' }}</td><td>{{ $sol['aditivos'] ?? '' }}</td></tr>
                @endforeach
            </table>
        </div>
    @endif

    @if (!empty($c['indicaciones_generales']))
        <div style="margin-top:12px;"><span class="label">Indicaciones generales y cuidados</span>
            <div class="section-body">{!! nl2br(e($c['indicaciones_generales'])) !!}</div></div>
    @endif

    @if (!empty($c['indicaciones_alta']))
        <h2 class="doc-title" style="margin-top:16px;">Indicaciones al alta</h2>
        <div class="doc-title-underline"></div>
        @foreach ($c['indicaciones_alta'] as $sec)
            <div style="margin-bottom:8px;"><span class="label">{{ $sec['titulo'] }}</span>
                <div class="section-body">{!! nl2br(e($sec['texto'])) !!}</div></div>
        @endforeach
    @endif

    @include('print.signed.partials.seal')
@endsection
