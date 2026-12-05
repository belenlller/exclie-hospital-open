{{-- Verificación pública del QR de un documento firmado. Sin login y sin datos clínicos: paciente con iniciales, sin
     diagnóstico, hallazgos ni texto de notas. Marco con la identidad del establecimiento: public/layout. --}}
@extends('public.layout')
@section('title', 'Verificación de '.$typeLabel.' '.$doc->folio_display)
@section('kicker', 'Documento firmado electrónicamente')
@section('content')
    @php($isDemo = $isDemo ?? ($doc->is_demo || ! empty($s['demo'])))
    @if ($isDemo)
        <div class="pub-demo">
            <strong>{{ \App\Domain\Signing\Services\SigningDemo::BAND }}</strong>
            <p style="margin:6px 0 0; font-size:13px">Este documento se emitió en el entorno de demostración con un certificado ficticio: sirve para ver cómo funciona la verificación, no para surtirse ni aceptarse.
                {{ \App\Domain\Signing\Services\SigningDemo::REQUIREMENTS }}</p>
        </div>
    @endif

    <div class="pub-card">
        @if ($doc->isCancelled())
            <div class="pub-status bad"><span class="pub-icon">✕</span><div><h1>Documento CANCELADO</h1>
            {{-- Revisión 2026-11-25 (H7): el motivo es texto libre del médico y esta página no pide sesión
                 (basta el QR): un motivo con datos clínicos quedaba publicado. Solo se publica la sustitución. --}}
            <p>Cancelado el {{ $doc->cancelled_at->setTimezone($tz)->format('d/m/Y H:i') }}.
                {{ $doc->replacedBy ? 'Lo sustituye una versión nueva.' : 'El motivo consta en el expediente.' }}</p>
            @if ($doc->replacedBy)<p>Lo sustituye: <a href="{{ $doc->replacedBy->verificationUrl() }}">{{ $doc->replacedBy->folio_display }}</a></p>@endif
            <p class="pub-small">{{ $doc->type === 'prescription' ? 'No debe surtirse ni aceptarse.' : 'No debe aceptarse.' }}</p>
            {{-- H13 (2026-11-25): la cancelación también se firma; si su firma no corresponde, se dice. --}}
            @if (($cancelacionOk ?? null) === false)<p class="pub-small">La firma de esta cancelación no se pudo comprobar con el certificado registrado.</p>@endif
            </div></div>
        @elseif ($signatureOk && $isDemo)
            <div class="pub-status info"><span class="pub-icon">i</span><div><h1>Estado: Demostración</h1>
            <p class="pub-small">El sello corresponde al contenido y al certificado de demostración (así se vería un documento real verificado), pero no tiene validez legal.</p></div></div>
        @elseif ($signatureOk)
            <div class="pub-status ok"><span class="pub-icon">✓</span><div><h1>Documento auténtico y vigente</h1>
            <p class="pub-small">La firma electrónica corresponde al contenido y al certificado del médico. Si el papel no coincide con lo que ve aquí, no lo acepte.</p></div></div>
        @else
            <div class="pub-status bad"><span class="pub-icon">✕</span><div><h1>La firma no corresponde al contenido</h1>
            <p class="pub-small">No acepte este documento.</p></div></div>
        @endif
    </div>

    <div class="pub-card">
        <dl class="pub-dl">
            <dt>Documento</dt><dd>{{ $typeLabel }} {{ $doc->folio_display }}</dd>
            <dt>Emitido</dt><dd>{{ $doc->issued_at->setTimezone($tz)->format('d/m/Y H:i') }}</dd>
            <dt>Médico</dt><dd>{{ $s['issuer']['nombre'] ?? '' }}</dd>
            <dt>Cédula profesional</dt><dd>{{ $s['issuer']['cedula'] ?? '' }}</dd>
            @isset($s['issuer']['especialidad'])<dt>Especialidad</dt><dd>{{ $s['issuer']['especialidad'] }}@isset($s['issuer']['cedula_especialidad']) · cédula {{ $s['issuer']['cedula_especialidad'] }}@endisset</dd>@endisset
            @isset($s['establishment']['nombre'])<dt>Establecimiento</dt><dd>{{ $s['establishment']['nombre'] }}@isset($s['establishment']['clues']) · CLUES {{ $s['establishment']['clues'] }}@endisset</dd>@endisset
            @if ($isDemo && empty($s['establishment']['clues']))<dt>CLUES</dt><dd>{{ \App\Domain\Signing\Services\SigningDemo::PLACEHOLDER }}</dd>@endif
            <dt>Paciente</dt><dd>{{ $initials }}</dd>
            {{-- Por tipo, solo lo que necesita quien verifica; nunca diagnóstico, hallazgos ni texto clínico. --}}
            @if ($doc->type === 'prescription' && !empty($s['content']['medicamentos']))
                <dt>Medicamentos</dt>
                <dd><ul>@foreach ($s['content']['medicamentos'] as $m)<li>{{ !empty($m['generico']) ? $m['generico'] : $m['medicamento'] }}@isset($m['presentacion']) — {{ $m['presentacion'] }}@endisset @isset($m['dosis'])· {{ $m['dosis'] }}@endisset @isset($m['duracion'])· {{ $m['duracion'] }}@endisset @isset($m['cantidad'])· cantidad {{ $m['cantidad'] }}@endisset</li>@endforeach</ul></dd>
                @isset($s['content']['grupo_cofepris'])<dt>Clasificación</dt><dd>{{ $s['content']['leyenda'] ?? '' }}</dd>@endisset
            @elseif ($doc->type === 'lab_order' && !empty($s['content']['estudios']))
                <dt>Estudios</dt>
                <dd><ul>@foreach ($s['content']['estudios'] as $st)<li>{{ $st['estudio'] }}</li>@endforeach</ul></dd>
            @elseif ($doc->type === 'consent')
                <dt>Tipo</dt><dd>{{ $s['content']['tipo_consentimiento'] ?? 'Consentimiento informado' }}</dd>
            @elseif ($doc->type === 'medical_certificate' && isset($s['content']['reposo_desde']))
                <dt>Reposo</dt><dd>del {{ \Illuminate\Support\Carbon::parse($s['content']['reposo_desde'])->format('d/m/Y') }}@isset($s['content']['reposo_hasta']) al {{ \Illuminate\Support\Carbon::parse($s['content']['reposo_hasta'])->format('d/m/Y') }}@endisset</dd>
            @elseif (! $doc->patient_visible)
                <dt>Contenido</dt><dd>Nota del expediente clínico: su contenido es confidencial y no se muestra aquí.</dd>
            @endif
        </dl>
    </div>

    <div class="pub-card pub-small">
        <p style="margin-top:0">Firma: RSA-SHA256 sobre la cadena canónica del documento con {{ $isDemo ? 'un certificado de DEMOSTRACIÓN (no del SAT; sin consulta OCSP)' : 'la e.firma del SAT' }} (certificado {{ $doc->certificate_serial }}).</p>
        <p>SHA-256: <span class="pub-mono">{{ $doc->content_sha256 }}</span></p>
        @if ($nom151Ok)
            @if ($doc->nom151_provider === \App\Domain\Signing\Services\Nom151Stamper::DEMO_PROVIDER)
                <p>Sello de tiempo de <strong>demostración</strong>, {{ $doc->nom151_at->setTimezone($tz)->format('d/m/Y H:i') }}. No es una constancia NOM-151 de un prestador de servicios de certificación acreditado.</p>
            @else
                <p>Constancia de conservación NOM-151: {{ $doc->nom151_provider ?: 'PSC acreditado' }}, {{ $doc->nom151_at->setTimezone($tz)->format('d/m/Y H:i') }}.</p>
            @endif
        @endif
        <div class="pub-links">
            <a class="pub-btn" href="{{ $doc->verificationUrl() }}/sello.txt">Descargar sello y huella</a>
            <a class="pub-btn" href="{{ $doc->verificationUrl() }}/certificado.cer">Descargar certificado</a>
            @if ($nom151Ok)<a class="pub-btn" href="{{ $doc->verificationUrl() }}/constancia-nom151.tsr">Descargar sello de tiempo</a>@endif
        </div>
    </div>
@endsection
