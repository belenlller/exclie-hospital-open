{{-- Pie de firma electrónica: QR a la verificación pública, certificado, huella SHA-256 y sello. Es lo que hace
     verificable el papel en farmacia, laboratorio u otro hospital (sustituye a la firma autógrafa: RAM art. 64). --}}
<div style="margin-top:22px; border-top:1px solid #d7deea; padding-top:10px; page-break-inside:avoid; display:flex; gap:12px; align-items:flex-start;">
    <img src="{{ $qr }}" alt="QR de verificación" style="width:92px; height:92px; flex-shrink:0;">
    <div style="font-size:9px; color:#334155; min-width:0;">
        @if (! empty($s['demo']))
            <div style="color:#b00020; font-weight:700; margin-bottom:3px;">Firmado con un certificado de DEMOSTRACIÓN, sin validez legal (no es una e.firma del SAT).</div>
        @endif
        <div><strong>Documento firmado electrónicamente</strong> con {{ ! empty($s['demo']) ? 'el certificado de demostración' : 'la e.firma (Firma Electrónica Avanzada, SAT)' }} de
            {{ $i['nombre'] ?? '' }}, certificado {{ $doc->certificate_serial }}, el {{ $local($s['issued_at_utc'] ?? null) }}.
            Verifique su autenticidad y vigencia escaneando el código o en
            <span style="font-family:monospace;">{{ $doc->verificationUrl() }}</span></div>
        <div style="margin-top:4px;">SHA-256: <span style="font-family:monospace; font-size:8px; overflow-wrap:anywhere;">{{ $doc->content_sha256 }}</span></div>
        <div style="margin-top:4px; font-family:monospace; font-size:6.5px; color:#475569; overflow-wrap:anywhere; word-break:break-all;">Sello: {{ $doc->signature }}</div>
    </div>
</div>
