{{--
    RECUPERACIÓN POST-ANESTÉSICA (UCPA) — formatos de la clínica p.15 (Registro de enfermería en
    recuperación) y p.16 (Aldrete por intervalos, dolor EVA/Wong-Baker, notas y autorización de
    egreso). Captura: RecoveryRecord.

    Registros anteriores (sin RecoveryRecord) salen como salían: el Aldrete único de la hoja de
    anestesia se marca en la columna de «Entrada» y el resto queda pautado para llenarse a mano.
--}}
@extends('print.layout')
@section('doc_type', 'Recuperación Posanestésica')
@section('doc_folio', '#' . $study->id)
@section('doc_date', 'Fecha: ' . \Carbon\Carbon::parse($study->study_date)->format('d/m/Y'))
@section('extra_styles')
<style>
    .ucpa { width:100%; border-collapse:collapse; font-size:9.5px; }
    .ucpa td, .ucpa th { border:1px solid #d7deea; padding:3px 6px; }
    .ucpa th { background:#1d4ed8; color:#fff; font-size:8.5px; text-transform:uppercase; letter-spacing:.3px; }
    .ucpa .t { background:#f1f7f6; font-weight:700; color:#1b3556; width:3.2cm; }
    .ucpa .c { text-align:center; }
    .ald { width:100%; border-collapse:collapse; font-size:9px; margin-top:4px; }
    .ald td, .ald th { border:1px solid #d7deea; padding:2px 5px; }
    .ald th { background:#f1f7f6; color:#1b3556; font-size:8px; text-transform:uppercase; }
    .ald .pt { width:.9cm; text-align:center; font-weight:700; }
    .ald .col { width:1.15cm; text-align:center; font-weight:700; color:#1d4ed8; }
    .ald .rub { background:#f8fafc; font-weight:700; color:#1b3556; width:2.2cm; }
    .k { color:#5b6472; font-size:8.5px; text-transform:uppercase; letter-spacing:.3px; }
</style>
@endsection
@section('content')
    @include('print.partials.patient-card', ['patient' => $study->patient, 'study' => $study, 'doctor' => $study->doctor])

    <h2 class="doc-title">Registro de Enfermería en Recuperación</h2>
    <div class="doc-title-underline"></div>

    @php
        $rec = $recovery;
        $version = $rec->aldrete_version ?: 'clasico';
        $intervals = collect(is_array($rec->intervals) ? $rec->intervals : []);
        $legacy = is_array($record->aldrete) ? array_filter($record->aldrete, fn ($v) => $v !== null && $v !== '') : [];
        // Expediente anterior a la hoja de recuperación: su Aldrete único (escala modificada,
        // con SpO₂) se imprime como la columna de entrada.
        if ($intervals->isEmpty() && $legacy) {
            $version = 'modificado';
            $intervals = collect([['moment' => 'entrada'] + $legacy + ['total' => $record->aldrete_total]]);
        }
        $order = array_keys(\App\Models\RecoveryRecord::MOMENTS);
        $intervals = $intervals->sortBy(fn ($r) => [array_search($r['moment'] ?? 'control', $order), $r['t'] ?? ''])->values();
        $byMoment = $intervals->filter(fn ($r) => ($r['moment'] ?? '') !== 'control')->keyBy('moment');
        $moments = ['entrada' => 'Entrada', '30' => '30', '60' => '60', '90' => '90', '120' => '120', 'salida' => 'Salida'];
        $dims = \App\Models\RecoveryRecord::dimensionsFor($version);
        $scale = \App\Models\RecoveryRecord::ALDRETE;
        $va = is_array($rec->venous_access) ? $rec->venous_access : [];
        $surgery = $study->surgery;
        $room = $rec->room ?: $study->currentBedAssignment?->bed?->name;
        $allergies = $study->patient?->allergies?->pluck('substance')->filter()->implode(', ');
        $diagnosis = $study->diagnoses?->map(fn ($d) => trim(($d->cie_code ?? '') . ' ' . ($d->cie_title ?? '')))->filter()->implode('; ');
        $technique = \App\Models\AnesthesiaRecord::TECHNIQUES[$record->technique ?? ''] ?? ($surgery?->anesthesia_type ?: null);
        $fill = fn ($v) => filled($v) ? e($v) : '&nbsp;';
        // Columnas de signos: todos los renglones capturados; en blanco, 12 columnas pautadas.
        $vitalCols = $intervals->isNotEmpty() ? $intervals : collect(array_fill(0, 12, []));
    @endphp

    <table class="ucpa" style="margin-bottom:6px;">
        <tr>
            <td class="t">No. de habitación</td><td>{!! $fill($room) !!}</td>
            <td class="t">Médico tratante</td><td>{!! $fill($surgery?->surgeon?->name ?? $study->doctor?->name) !!}</td>
        </tr>
        <tr>
            <td class="t">Alergias</td><td>{!! $fill($allergies) !!}</td>
            <td class="t">Diagnóstico</td><td>{!! $fill($diagnosis) !!}</td>
        </tr>
        <tr>
            <td class="t">Cirugía realizada</td><td>{!! $fill($study->studyTypes?->pluck('name')->implode(', ')) !!}</td>
            <td class="t">Hora de ingreso al área</td><td>{!! $fill($rec->arrival_time) !!}</td>
        </tr>
        <tr>
            <td class="t">Tipo de anestesia</td><td>{!! $fill($technique) !!}</td>
            <td class="t">Acceso venoso</td><td>{!! $fill($va['site'] ?? null) !!}</td>
        </tr>
        <tr>
            <td class="t">Anestesiólogo</td><td>{!! $fill($surgery?->anesthesiologist?->name) !!}</td>
            <td class="t">Calibre · instalación</td>
            <td>{!! $fill(trim(($va['gauge'] ?? '') . (! empty($va['installed_on']) ? ' · ' . \Carbon\Carbon::parse($va['installed_on'])->format('d/m/Y') : ''))) !!}</td>
        </tr>
    </table>

    <div><span class="label">Signos vitales</span></div>
    <table class="ucpa" style="margin-top:3px;">
        <tr>
            <td class="t">Horario</td>
            @foreach ($vitalCols as $r)
                <td class="c" style="font-weight:700;">{{ $r['t'] ?? '' }}@if(isset($r['moment']) && $r['moment'] !== 'control')<br><span style="font-size:7px; color:#8a93a3; font-weight:400;">{{ $moments[$r['moment']] ?? '' }}</span>@endif</td>
            @endforeach
        </tr>
        @foreach (['spo2' => 'Saturación %', 'fc' => 'Frecuencia cardiaca', 'ta' => 'Presión arterial', 'fr' => 'Frecuencia respiratoria', 'temp' => 'Temperatura', 'drain_ml' => 'Gasto de drenaje (ml)'] as $key => $label)
            <tr style="page-break-inside:avoid;">
                <td class="t">{{ $label }}</td>
                @foreach ($vitalCols as $r)
                    <td class="c" style="height:.55cm;">
                        @if ($key === 'ta')
                            {{ isset($r['ta_sys']) || isset($r['ta_dia']) ? (($r['ta_sys'] ?? '') . '/' . ($r['ta_dia'] ?? '')) : '' }}
                        @else
                            {{ $r[$key] ?? '' }}
                        @endif
                    </td>
                @endforeach
            </tr>
        @endforeach
        <tr><td class="t">Sonda Foley</td><td colspan="{{ $vitalCols->count() }}">{!! $fill($rec->foley) !!}</td></tr>
        <tr><td class="t">Tipo de drenaje</td><td colspan="{{ $vitalCols->count() }}">{!! $fill($rec->drain_type) !!}</td></tr>
    </table>

    {{-- Escala de dolor EVA 0–10 / Wong-Baker (cabecera del formato p.16). --}}
    <div style="margin-top:10px; page-break-inside:avoid;">
        <span class="label">Escala de valoración del dolor (EVA / Wong-Baker / numérica)</span>
        <svg viewBox="0 0 740 46" width="100%" style="display:block; margin-top:3px;" xmlns="http://www.w3.org/2000/svg">
            @php $evaColors = ['#2e7d32','#43a047','#7cb342','#c0ca33','#fdd835','#ffb300','#fb8c00','#f4511e','#e53935','#c62828','#b71c1c']; @endphp
            @foreach ($evaColors as $i => $col)
                <rect x="{{ 40 + $i * 60 }}" y="2" width="60" height="14" fill="{{ $col }}" />
                <text x="{{ 70 + $i * 60 }}" y="27" font-size="9" text-anchor="middle" fill="#1b3556">{{ $i }}</text>
            @endforeach
            @foreach ([0 => 'Sin dolor', 2 => 'Poco dolor', 4 => 'Moderado', 6 => 'Fuerte', 8 => 'Muy fuerte', 10 => 'Insoportable'] as $i => $txt)
                <text x="{{ 70 + $i * 60 }}" y="40" font-size="8" text-anchor="middle" fill="#5b6472">{{ $txt }}</text>
            @endforeach
        </svg>
    </div>

    <div style="margin-top:6px;"><span class="label">Valoración de anestesia en cuidados post-operatorios · {{ \App\Models\RecoveryRecord::VERSIONS[$version] }}</span></div>
    <table class="ald">
        <tr>
            <th class="rub">Rubro</th><th>Criterio</th><th class="pt">Pts.</th>
            @foreach ($moments as $m) <th class="col">{{ $m }}</th> @endforeach
        </tr>
        @foreach ($dims as $key)
            @php [$titulo, $criterios] = $scale[$key]; @endphp
            @foreach ($criterios as $puntos => $texto)
                <tr style="page-break-inside:avoid;">
                    @if ($loop->first)
                        <td class="rub" rowspan="{{ count($criterios) }}">{{ $titulo }}</td>
                    @endif
                    <td>{{ $texto }}</td>
                    <td class="pt">{{ $puntos }}</td>
                    @foreach (array_keys($moments) as $m)
                        @php $val = $byMoment[$m][$key] ?? null; @endphp
                        <td class="col">{{ $val !== null && $val !== '' && (int) $val === $puntos ? $puntos : '' }}</td>
                    @endforeach
                </tr>
            @endforeach
        @endforeach
        <tr>
            <td class="rub">Total</td>
            <td colspan="2" style="text-align:right; font-weight:700;">Suma (máx. 10)</td>
            @foreach (array_keys($moments) as $m)
                @php $tot = $byMoment[$m]['total'] ?? null; @endphp
                <td class="col" style="{{ $tot !== null && $tot < $minScore ? 'color:#b3261e;' : '' }}">{{ $tot ?? '' }}</td>
            @endforeach
        </tr>
        <tr>
            <td class="rub">Dolor (EVA)</td>
            <td colspan="2" style="text-align:right;">0 – 10</td>
            @foreach (array_keys($moments) as $m) <td class="col">{{ $byMoment[$m]['eva'] ?? '' }}</td> @endforeach
        </tr>
    </table>
    <p style="font-size:8.5px; color:#5b6472; margin:3px 0 0; font-weight:700;">
        SE REQUIERE UNA CALIFICACIÓN MÍNIMA DE {{ $minScore }} PARA SER DADO DE ALTA, A EXCEPCIÓN DE QUE EL MÉDICO LO INDIQUE EN EL EXPEDIENTE.
    </p>
    @if ($rec->discharge_score !== null && $rec->discharge_score < ($rec->discharge_min_score ?? $minScore))
        <p style="font-size:9px; color:#b3261e; margin:3px 0 0;">
            Egreso autorizado con Aldrete {{ $rec->discharge_score }} (mínimo {{ $rec->discharge_min_score ?? $minScore }}) por indicación médica:
            {{ $rec->discharge_override_reason ?: 'sin motivo registrado' }}.
        </p>
    @endif

    <table class="ucpa" style="margin-top:10px; page-break-inside:avoid;">
        <tr><th style="width:50%;">Nota enfermería</th><th>Nota anestésica</th></tr>
        <tr>
            <td style="height:3cm; vertical-align:top;">{!! nl2br(e($rec->nursing_note)) !!}</td>
            <td style="vertical-align:top;">{!! nl2br(e($rec->anesthesia_note)) !!}</td>
        </tr>
        <tr>
            <td style="height:1.3cm; vertical-align:bottom;">
                @if (! empty($nursingSignature))<img src="{{ $nursingSignature }}" alt="Firma" style="height:38px; display:block;">@endif
                <span class="k">Firma enfermera:</span> {{ $rec->nursingSigner?->name }}
                @if ($rec->nursing_signed_at)<span style="font-size:8px; color:#8a93a3;"> · {{ $rec->nursing_signed_at->format('d/m/Y H:i') }}</span>@endif
            </td>
            <td style="vertical-align:bottom;">
                @if (! empty($anesthesiaSignature))<img src="{{ $anesthesiaSignature }}" alt="Firma" style="height:38px; display:block;">@endif
                <span class="k">Firma anestesiólogo:</span> {{ $rec->anesthesiaSigner?->name }}
                @if ($rec->anesthesia_signed_at)<span style="font-size:8px; color:#8a93a3;"> · {{ $rec->anesthesia_signed_at->format('d/m/Y H:i') }}</span>@endif
            </td>
        </tr>
    </table>

    <table class="ucpa" style="margin-top:10px; page-break-inside:avoid;">
        <tr><th colspan="4" style="text-align:left;">Autorización de egreso de recuperación</th></tr>
        <tr>
            <td class="t">Nombre</td><td style="width:38%;">{!! $fill($rec->discharge_authorized_name) !!}</td>
            <td class="t">Firma</td><td style="height:.9cm;">@if ($rec->discharge_authorized_at)<span style="font-size:8px; color:#8a93a3;">Autorizado electrónicamente por {{ $rec->dischargeAuthorizer?->name }}</span>@endif</td>
        </tr>
        <tr>
            <td class="t">Fecha</td><td>{!! $fill(optional($rec->discharge_authorized_at)->format('d/m/Y')) !!}</td>
            <td class="t">Hora</td><td>{!! $fill(optional($rec->discharge_authorized_at)->format('H:i')) !!}</td>
        </tr>
    </table>
@endsection
