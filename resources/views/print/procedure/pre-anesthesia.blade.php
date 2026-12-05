{{--
    VALORACIÓN PRE-ANESTÉSICA — formato de la clínica (p.10), NOM-006-SSA3-2011.
    Secciones I-VI del papel: interrogatorio por casillas, exploración, laboratorio y gabinete,
    dificultad potencial de intubación, estado físico (ASA E/U, Goldman, RAQ) y plan anestésico.

    Registros anteriores a la captura estructurada (2026-10-16) no tienen `pre_eval`: salen con
    la hoja pautada y, si existe, el texto libre de «Riesgos y plan anestésico» en la sección VI.
--}}
@extends('print.layout')
@section('doc_type', 'Valoración Pre-anestésica')
@section('doc_folio', '#' . $study->id)
@section('doc_date', 'Fecha: ' . \Carbon\Carbon::parse($study->study_date)->format('d/m/Y'))
@section('extra_styles')
<style>
    .pa { width:100%; border-collapse:collapse; font-size:10px; margin-bottom:6px; }
    .pa td { border:1px solid #d7deea; padding:3px 6px; vertical-align:top; }
    .pa .h { background:#1d4ed8; color:#fff; font-weight:700; font-size:9px; text-transform:uppercase; letter-spacing:.3px; }
    .pa .k { color:#5b6472; font-size:8.5px; text-transform:uppercase; letter-spacing:.3px; display:block; }
    .pa .v { font-weight:600; color:#1b3556; min-height:12px; display:block; }
    .pa .src { font-size:7.5px; color:#8a93a3; font-weight:400; }
</style>
@endsection
@section('content')
    @include('print.partials.patient-card', ['patient' => $study->patient, 'study' => $study, 'doctor' => $study->doctor])

    <h2 class="doc-title">Valoración Pre-anestésica</h2>
    <div class="doc-title-underline"></div>

    @php
        $cat = \App\Models\AnesthesiaRecord::CATALOG;
        $pre = is_array($record->pre_eval) ? $record->pre_eval : [];
        $g = fn (string $path) => data_get($pre, $path);
        // Casilla del papel: ☒ marcado, ☐ sin marcar. «No» explícito también se distingue.
        $box = fn ($v) => $v === 'si' ? '☒' : '☐';
        $line = fn ($v, $w = '2.2cm') => filled($v) ? e($v) : '<span style="display:inline-block; width:' . $w . '; border-bottom:1px solid #8a93a3;">&nbsp;</span>';
        $labs = $labPrefill ?? [];
        $diagnosis = $g('diagnosis') ?: $study->diagnoses?->map(fn ($d) => trim(($d->cie_code ?? '') . ' ' . ($d->cie_title ?? '')))->filter()->implode('; ');
        $surgeryPlanned = $g('surgery') ?: $study->studyTypes?->pluck('name')->implode(', ');
    @endphp

    <table class="pa">
        <tr>
            <td style="width:22%"><span class="k">Fecha</span><span class="v">{{ $g('date') ? \Carbon\Carbon::parse($g('date'))->format('d/m/Y') : '' }}</span></td>
            <td style="width:14%"><span class="k">Hora</span><span class="v">{{ $g('time') }}</span></td>
            <td><span class="k">Hora del último alimento o ingesta de líquidos</span>
                <span class="v">{{ $g('last_meal') ?: ($record->fasting_hours !== null ? 'Ayuno de ' . $record->fasting_hours . ' h' : '') }}</span></td>
        </tr>
        <tr><td colspan="3"><span class="k">Diagnóstico preoperatorio</span><span class="v">{{ $diagnosis }}</span></td></tr>
        <tr><td colspan="3"><span class="k">Cirugía programada</span><span class="v">{{ $surgeryPlanned }}</span></td></tr>
    </table>

    <table class="pa">
        <tr><td colspan="4" class="h">I. Interrogatorio (datos positivos)</td></tr>
        @foreach (array_chunk($cat['history'], 2, true) as $pair)
            <tr>
                @foreach ($pair as $key => $label)
                    <td style="width:22%">{{ $box($g("history.$key.on")) }} {{ $label }}</td>
                    <td style="width:28%">{{ $g("history.$key.detail") }}</td>
                @endforeach
            </tr>
        @endforeach
    </table>

    <table class="pa">
        <tr><td colspan="6" class="h">II. Exploración física</td></tr>
        <tr>
            @foreach ($cat['exam_vitals'] as $key => [$label, $unit])
                <td><span class="k">{{ $label }}</span><span class="v">{{ $g("exam.$key") }} <span class="src">{{ $unit }}</span></span></td>
            @endforeach
        </tr>
        @foreach (array_chunk($cat['exam_findings'], 3, true) as $row)
            <tr>
                @foreach ($row as $key => $label)
                    <td colspan="2"><span class="k">{{ $label }}</span><span class="v">{{ $g("findings.$key") }}</span></td>
                @endforeach
                @for ($i = count($row); $i < 3; $i++) <td colspan="2"></td> @endfor
            </tr>
        @endforeach
    </table>

    <table class="pa">
        <tr><td colspan="5" class="h">III. Laboratorio y gabinete</td></tr>
        @foreach (array_chunk($cat['labs'], 5, true) as $row)
            <tr>
                @foreach ($row as $key => [$label, $unit])
                    @php $captured = $g("labs.$key"); $fromLab = blank($captured) ? ($labs[$key] ?? null) : null; @endphp
                    <td style="width:20%"><span class="k">{{ $label }}</span>
                        <span class="v">{{ $captured ?: $fromLab }} <span class="src">{{ $unit }}</span>@if($fromLab) <span class="src">(lab.)</span>@endif</span></td>
                @endforeach
            </tr>
        @endforeach
        @foreach ($cat['gabinete'] as $key => $label)
            <tr><td colspan="5"><span class="k">{{ $label }}</span><span class="v">{{ $g("gabinete.$key") }}</span></td></tr>
        @endforeach
    </table>
    @if (collect($labs)->keys()->diff(collect($pre['labs'] ?? [])->filter()->keys())->isNotEmpty())
        <p style="font-size:8px; color:#8a93a3; margin:-3px 0 6px;">(lab.) = tomado de los resultados capturados en Laboratorios del expediente.</p>
    @endif

    <table class="pa" style="page-break-inside:avoid;">
        <tr><td colspan="4" class="h">IV. Dificultad potencial de intubación</td></tr>
        <tr>
            <td style="width:25%">Sí {{ $box($g('difficult_airway')) }} &nbsp; No {{ $g('difficult_airway') === 'no' ? '☒' : '☐' }}</td>
            <td style="width:35%"><span class="k">Mallampati</span>
                @foreach (['I', 'II', 'III', 'IV'] as $m) {{ $m }} {{ $record->mallampati === $m ? '☒' : '☐' }}&nbsp; @endforeach</td>
            <td colspan="2"><span class="k">Patil-Aldrete (DTM)</span><span class="v">{!! $line($g('patil_cm')) !!} cm</span></td>
        </tr>
        <tr><td colspan="4" class="h">V. Estado físico</td></tr>
        <tr>
            <td><span class="k">ASA</span>
                @foreach ($cat['asa'] as $a) {{ $a }} {{ $record->asa === $a ? '☒' : '☐' }}&nbsp; @endforeach</td>
            <td><span class="k">E/U (urgencia)</span>{{ $box($g('asa_emergency')) }} Sí &nbsp; {{ $g('asa_emergency') === 'no' ? '☒' : '☐' }} No</td>
            <td colspan="2"><span class="k">Cardiológico · clase (Goldman)</span>
                @foreach ($cat['goldman'] as $c) {{ $c }} {{ $g('goldman') === $c ? '☒' : '☐' }}&nbsp; @endforeach</td>
        </tr>
        <tr><td colspan="4"><span class="k">R A Q</span><span class="v">{{ $g('raq') }}</span></td></tr>
        <tr><td colspan="4" class="h">VI. Plan anestésico</td></tr>
        <tr><td colspan="4" style="height:1.4cm;"><span class="v" style="font-weight:400;">
            {!! nl2br(e($g('plan') ?: $record->pre_assessment)) !!}
            @if ($record->technique) <br><strong>Técnica:</strong> {{ \App\Models\AnesthesiaRecord::TECHNIQUES[$record->technique] ?? $record->technique }} @endif
        </span></td></tr>
    </table>

    <div style="margin-top:30px; text-align:center; page-break-inside:avoid;">
        @if(!empty($signature))
            <img src="{{ $signature }}" alt="Firma autógrafa" style="height:60px; width:auto; margin-bottom:-14px;">
        @endif
        <div class="sig-line"></div>
        <p style="font-weight:bold; color:#1b3556; margin:0; font-size:11.5px;">{{ ($signerName ?? null) ?: 'Nombre y firma del Anestesiólogo' }}</p>
        @if(!empty($signerCedula))<p style="font-size:9px; color:#5b6472; margin:1px 0 0;">Cédula profesional: {{ $signerCedula }}</p>@endif
    </div>
@endsection
