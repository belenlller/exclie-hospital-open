{{--
    HISTORIA CLÍNICA — formato de la clínica (p. 8-9), NOM-004-SSA3 §6.1.
    Se arma desde el esquema `historia_clinica` (ProcedureClinicalController::NOTE_SCHEMAS):
    cada sección del papel es un campo del esquema. Una historia vieja capturada como texto
    libre (sin `structured`) se imprime con su texto íntegro, tal como se selló.
--}}
@extends('print.layout')
@section('doc_type', 'Historia Clínica')
@section('doc_folio', 'EXP-' . str_pad((string) $patient->id, 6, '0', STR_PAD_LEFT))
@section('doc_date', 'Fecha: ' . ($note ? $note->created_at->format('d/m/Y') : now()->format('d/m/Y')))
@section('extra_styles')
    @include('print.partials.form-styles')
@endsection
@section('content')
    @include('print.partials.patient-card', ['patient' => $patient, 'study' => $study, 'doctor' => $study?->doctor ?? $note?->author])

    <h2 class="doc-title">Historia Clínica</h2>
    <div class="doc-title-underline"></div>

    @php
        $s = is_array($note?->structured) ? $note->structured : [];
        $legacy = $note && ! $s;
        $f = collect($schema)->keyBy('key');
        $box = fn ($on) => $on ? '☒' : '☐';
        $val = fn (string $key) => is_string($s[$key] ?? null) ? $s[$key] : '';
        $sub = fn (string $key, string $item) => trim((string) (($s[$key] ?? [])[$item] ?? ''));
        $yn = fn (string $key, string $item) => (($s[$key] ?? [])[$item] ?? []);
    @endphp

    @if ($legacy)
        <div class="section-body" style="white-space:pre-wrap; font-size:11px;">{{ $note->content }}</div>
    @else
    <table class="fm">
        <tr><td colspan="4"><span class="lbl">Fecha de elaboración del documento:</span>
            {{ $val('fecha_elaboracion') ? \Carbon\Carbon::parse($val('fecha_elaboracion'))->format('d/m/Y') : '' }}</td></tr>
        <tr>
            <td><span class="lbl">Ocupación</span><br>{{ $sub('generales', 'ocupacion') }}</td>
            <td><span class="lbl">Escolaridad</span><br>{{ $sub('generales', 'escolaridad') }}</td>
            <td><span class="lbl">Estado civil</span><br>{{ $sub('generales', 'estado_civil') }}</td>
            <td><span class="lbl">Religión</span><br>{{ $sub('generales', 'religion') }}</td>
        </tr>
        @foreach (['nivel_socioeconomico', 'nivel_cultural', 'estado_nutricional'] as $k)
            <tr>
                <td>{{ $f[$k]['label'] }}</td>
                @foreach ($f[$k]['options'] as $ok => $ol)
                    <td class="chk">{{ $ol }} {{ $box($val($k) === $ok) }}</td>
                @endforeach
            </tr>
        @endforeach
    </table>

    <div class="band">Interrogatorio · I. Antecedentes hereditarios y familiares</div>
    <table class="fm"><tr><td style="height:1.2cm;">{!! nl2br(e($val('heredofamiliares'))) !!}</td></tr></table>

    <div class="band">II. Antecedentes personales y patológicos</div>
    <table class="fm">
        <tr><th style="width:32%;">&nbsp;</th><th class="c" style="width:7%;">Sí</th><th class="c" style="width:7%;">No</th><th>Especificar</th></tr>
        @foreach ($f['personales_patologicos']['items'] as $ik => $il)
            @php $r = $yn('personales_patologicos', $ik); @endphp
            <tr>
                <td>{{ $il }}</td>
                <td class="c chk">{{ $box(($r['v'] ?? '') === 'si') }}</td>
                <td class="c chk">{{ $box(($r['v'] ?? '') === 'no') }}</td>
                <td>{{ $r['detail'] ?? '' }}</td>
            </tr>
        @endforeach
    </table>

    <div class="band">III. Antecedentes personales no patológicos</div>
    <table class="fm">
        <tr><th style="width:32%;">&nbsp;</th><th class="c" style="width:7%;">Sí</th><th class="c" style="width:7%;">No</th><th>¿Cuántos por día?</th><th>Tiempo</th></tr>
        @foreach ($f['toxicomanias']['items'] as $ik => $il)
            @php $r = $yn('toxicomanias', $ik); @endphp
            <tr>
                <td>{{ $il }}</td>
                <td class="c chk">{{ $box(($r['v'] ?? '') === 'si') }}</td>
                <td class="c chk">{{ $box(($r['v'] ?? '') === 'no') }}</td>
                <td>{{ $r['por_dia'] ?? '' }}</td>
                <td>{{ $r['tiempo'] ?? '' }}</td>
            </tr>
        @endforeach
        @foreach ($f['no_patologicos']['items'] as $ik => $il)
            @php $r = $yn('no_patologicos', $ik); @endphp
            <tr>
                <td>{{ $il }}</td>
                <td class="c chk">{{ $box(($r['v'] ?? '') === 'si') }}</td>
                <td class="c chk">{{ $box(($r['v'] ?? '') === 'no') }}</td>
                @if ($loop->first)
                    <td colspan="2" rowspan="{{ count($f['no_patologicos']['items']) }}">
                        <span class="lbl">Grupo sanguíneo y Rh:</span> <strong>{{ $val('grupo_sanguineo') }}</strong>
                        @if ($val('no_patologicos_otros'))<br><span class="lbl">Otros:</span> {{ $val('no_patologicos_otros') }}@endif
                    </td>
                @endif
            </tr>
        @endforeach
    </table>

    <div class="band">IV. Antecedentes ginecológicos y obstétricos</div>
    <table class="fm">
        <tr>
            @foreach (['gestas' => 'Gestas', 'partos' => 'Partos', 'abortos' => 'Abortos', 'cesareas' => 'Cesáreas'] as $gk => $gl)
                <td><span class="lbl">{{ $gl }}</span><br>{{ $sub('gineco_obstetricos', $gk) }}</td>
            @endforeach
        </tr>
        <tr>
            <td><span class="lbl">Menarca (años)</span><br>{{ $sub('gineco_obstetricos', 'menarca') }}</td>
            <td><span class="lbl">F.U.M.</span><br>{{ $sub('gineco_obstetricos', 'fum') }}</td>
            <td><span class="lbl">IVSA</span><br>{{ $sub('gineco_obstetricos', 'ivsa') }}</td>
            <td><span class="lbl">Último Papanicolaou</span><br>{{ $sub('gineco_obstetricos', 'ultimo_papanicolaou') }}</td>
        </tr>
        <tr>
            @foreach ($f['ciclo_menstrual']['items'] as $ik => $il)
                @php $r = $yn('ciclo_menstrual', $ik); @endphp
                <td class="chk">{{ $il }}: Sí {{ $box(($r['v'] ?? '') === 'si') }} No {{ $box(($r['v'] ?? '') === 'no') }}</td>
            @endforeach
        </tr>
        <tr><td colspan="4"><span class="lbl">Método de planificación familiar:</span> {{ $sub('gineco_obstetricos', 'metodo_planificacion') }}
            @if ($sub('gineco_obstetricos', 'otros'))<br><span class="lbl">Otros:</span> {{ $sub('gineco_obstetricos', 'otros') }}@endif</td></tr>
    </table>

    <div class="band">Padecimiento actual</div>
    <table class="fm"><tr><td style="height:1.4cm;">{!! nl2br(e($val('padecimiento_actual'))) !!}</td></tr></table>

    <div class="band">V. Interrogatorio por aparatos y sistemas</div>
    <table class="fm">
        @foreach ($f['aparatos_sistemas']['items'] as $ik => $il)
            <tr><td style="width:32%;">{{ $il }}</td><td>{{ $sub('aparatos_sistemas', $ik) }}</td></tr>
        @endforeach
    </table>

    @php $v = is_array($s['signos_vitales'] ?? null) ? $s['signos_vitales'] : []; @endphp
    <div class="band">VI. Exploración física</div>
    <table class="fm">
        <tr>
            <td><span class="lbl">T.A.</span> {{ $v['ta'] ?? '' }} mmHg</td>
            <td><span class="lbl">FC/Pulso</span> {{ $v['fc'] ?? '' }} x min</td>
            <td><span class="lbl">FR</span> {{ $v['fr'] ?? '' }} x min</td>
            <td><span class="lbl">Temp</span> {{ $v['temp'] ?? '' }} °C</td>
            <td><span class="lbl">SpO₂</span> {{ $v['spo2'] ?? '' }} %</td>
            <td><span class="lbl">Peso</span> {{ $v['peso'] ?? '' }} kg</td>
            <td><span class="lbl">Talla</span> {{ $v['talla'] ?? '' }}</td>
        </tr>
    </table>
    <table class="fm">
        @foreach ($f['exploracion_fisica']['items'] as $ik => $il)
            <tr><td style="width:32%;">{{ $il }}</td><td>{{ $sub('exploracion_fisica', $ik) }}</td></tr>
        @endforeach
    </table>

    @foreach (['estudios_previos', 'diagnosticos', 'observaciones', 'pronostico'] as $k)
        <div class="band">{{ $f[$k]['label'] }}</div>
        <table class="fm"><tr><td style="height:1cm;">{!! nl2br(e($val($k))) !!}</td></tr></table>
    @endforeach
    @endif

    {{-- Médico que elabora (nombre, firma y cédula profesional). --}}
    <div style="margin-top:34px; text-align:center; page-break-inside:avoid;">
        <p style="font-size:9px; color:#5b6472; margin:0 0 4px; text-transform:uppercase; letter-spacing:.4px;">Médico que elabora (nombre, firma, céd. profesional)</p>
        <div class="sig-line"></div>
        <p style="font-weight:bold; color:#1b3556; margin:0; font-size:12px;">{{ $note?->author?->name ?? '' }}</p>
        @if ($note?->author?->professional_id)<p style="font-size:9.5px; color:#5b6472; margin:1px 0 0;">Cédula profesional: {{ $note->author->professional_id }}</p>@endif
        @if ($note)
            <p style="font-size:9px; color:#8a93a3; margin:2px 0 0;">
                Versión {{ $note->version }} · @if ($note->finalized_at) Finalizada: {{ $note->finalized_at->format('d/m/Y H:i') }} @else BORRADOR @endif
            </p>
        @endif
    </div>
@endsection
