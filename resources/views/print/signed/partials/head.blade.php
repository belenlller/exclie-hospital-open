{{-- Encabezado legal de un documento firmado: estado, a quién va la copia, médico (RAM arts. 64-65), establecimiento
     y paciente. TODO sale del snapshot firmado ($i, $e, $p), nunca de datos vivos. Un documento de demostración
     ($s['demo'], dentro de lo firmado) lleva banda, marca de agua y los datos faltantes rotulados. --}}
@php
    $isDemo = ! empty($s['demo']);
    $req = fn ($v) => filled($v) ? $v : ($isDemo ? \App\Domain\Signing\Services\SigningDemo::PLACEHOLDER : '');
@endphp
@if ($isDemo)
    <div aria-hidden="true" style="position:fixed; top:42%; left:-5%; width:110%; text-align:center; transform:rotate(-28deg); font-size:46px; font-weight:800; color:rgba(176,0,32,.13); letter-spacing:2px; pointer-events:none; z-index:40; white-space:nowrap;">DEMOSTRACIÓN — SIN VALIDEZ LEGAL</div>
    <div style="border:2px solid #b00020; background:#fff1f2; color:#b00020; font-weight:800; font-size:13px; text-align:center; padding:6px; margin-bottom:6px; letter-spacing:.4px;">
        {{ $s['demo'] }}
    </div>
    <div style="border:1px dashed #b00020; color:#7f1d1d; font-size:9.5px; padding:5px 8px; margin-bottom:10px;">
        Emitido en el entorno de demostración con un certificado ficticio. {{ \App\Domain\Signing\Services\SigningDemo::REQUIREMENTS }}
    </div>
@endif
@if ($doc->isCancelled())
    <div style="border:3px solid #b00020; color:#b00020; font-weight:700; font-size:16px; text-align:center; padding:6px; margin-bottom:12px;">
        CANCELADO — {{ $doc->cancellation_reason }}
    </div>
@endif
<div style="display:flex; justify-content:space-between; gap:10px; font-size:9.5px; color:#5b6472; margin-bottom:8px;">
    <span>{{ $typeLabel }} · Folio <strong style="color:#172a54;">{{ $doc->folio_display }}</strong> · Emitido {{ $local($s['issued_at_utc'] ?? null) }}</span>
    <span style="font-weight:700; color:#172a54;">{{ $doc->patient_visible ? 'Copia para el paciente' : 'Expediente clínico — nota médica, no se entrega al paciente' }}</span>
</div>
<table class="patient-card">
    <tr>
        <td style="width:55%;">
            <span class="label">Médico</span><br>
            <strong>{{ $i['nombre'] ?? '' }}</strong><br>
            Cédula profesional {{ $i['cedula'] ?? '' }}@isset($i['institucion']) · {{ $i['institucion'] }}@endisset<br>
            @isset($i['especialidad']){{ $i['especialidad'] }}@isset($i['cedula_especialidad']) · Cédula de especialidad {{ $i['cedula_especialidad'] }}@endisset @endisset
        </td>
        <td>
            <span class="label">Establecimiento</span><br>
            <strong>{{ $req($e['nombre'] ?? null) }}</strong><br>
            {{ $req($e['domicilio'] ?? null) }}@isset($e['telefono']) · Tel. {{ $e['telefono'] }}@endisset<br>
            @if (isset($e['clues']) || $isDemo)CLUES {{ $req($e['clues'] ?? null) }}@endif @isset($e['licencia_sanitaria']) · Licencia sanitaria {{ $e['licencia_sanitaria'] }}@endisset
        </td>
    </tr>
    <tr>
        <td colspan="2">
            <span class="label">Paciente</span><br>
            <strong>{{ $p['nombre'] ?? '' }}</strong>
            @isset($p['edad']) · {{ $p['edad'] }} años @endisset
            @isset($p['sexo']) · {{ $p['sexo'] }} @endisset
            @isset($p['fecha_nacimiento']) · Nacimiento {{ \Illuminate\Support\Carbon::parse($p['fecha_nacimiento'])->format('d/m/Y') }} @endisset
            @isset($p['curp']) · CURP {{ $p['curp'] }} @endisset
            @isset($p['expediente']) · Expediente {{ $p['expediente'] }} @endisset
        </td>
    </tr>
</table>
