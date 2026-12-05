
{{-- Verificación pública de un impreso. Sin PHI: ver PrintVerificationController. Marco con la identidad del
     establecimiento: public/layout. --}}
@extends('public.layout')
@section('title', 'Verificación de impreso')
@section('kicker', 'Verificación de impresos')
@section('content')
    <div class="pub-card">
        @if ($doc)
            <div class="pub-status ok"><span class="pub-icon">✓</span><div><h1>Documento emitido por el sistema</h1>
                <p class="pub-small">El folio existe y corresponde a un impreso de este establecimiento.</p></div></div>
            <dl class="pub-dl" style="margin-top:14px">
                <dt>Folio</dt><dd>{{ $doc->displayCode() }}</dd>
                <dt>Documento</dt><dd>{{ $doc->document_type }}</dd>
                <dt>Emitido</dt><dd>{{ $doc->issued_at->timezone(config('app.timezone'))->format('d/m/Y H:i') }}</dd>
                <dt>Huella</dt><dd class="pub-mono">{{ substr($doc->content_hash, 0, 16) }}</dd>
            </dl>
            <p class="pub-small" style="margin-top:14px">Esta página confirma que el folio existe y cuándo se emitió. Por privacidad no muestra
                datos del paciente; para cotejar el contenido, solicite el documento al establecimiento.</p>
        @else
            <div class="pub-status bad"><span class="pub-icon">✕</span><div><h1>Folio no encontrado</h1>
                <p class="pub-small">El código no corresponde a ningún documento emitido por este establecimiento.
                Revise que lo haya tecleado completo o comuníquese con el establecimiento.</p></div></div>
        @endif
    </div>
@endsection
