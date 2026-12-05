{{--
    REGISTRO CLÍNICO DE ENFERMERÍA — formato de la clínica (p. 12).

    Una hoja por DÍA CLÍNICO (07:00 → 06:59) con datos:
      · Gráfica horaria en SVG (8, 10 … 24, 2, 4, 6): FC (rojo, línea continua) sobre la
        escala 50-170 y temperatura (azul, punteada) sobre 35-41 °C, igual que el papel.
      · Debajo, por columna horaria: T/A, FR, SatO₂, glicemia capilar, peso, talla, dolor y área.
      · Control de líquidos por turno (TM/TV/TN) con totales y BALANCE calculados en el
        servidor (NursingChartService::balance). Los renglones anulados no suman.
      · Medicamentos (del kárdex), sondas/catéter, soluciones y hemoderivados, observaciones.
    Sin captura sale la hoja en blanco, pautada, para llenarse a mano.
--}}
@extends('print.layout')
@use('App\Services\Nursing\NursingChartService', 'Chart')
@use('App\Models\NursingFluidEntry', 'Fluid')
@section('doc_type', 'Registro Clínico de Enfermería')
@section('doc_folio', '#' . $study->id)
@section('doc_date', 'Fecha: ' . \Carbon\Carbon::parse($study->study_date)->format('d/m/Y'))
@section('extra_styles')
    @include('print.partials.form-styles')
    <style>
        .grid-h td, .grid-h th { padding:2px 3px; font-size:8.5px; }
        .chart { width:100%; height:auto; display:block; border:1px solid #c9d2e0; border-bottom:none; }
    </style>
@endsection
@section('content')
    @php
        // Geometría del SVG (viewBox 1000 de ancho): columna de etiquetas = 16 %, 12 columnas horarias.
        $W = 1000; $labelW = 160; $colW = ($W - $labelW) / 12; $headH = 22; $rowH = 22; $plotH = 12 * $rowH;
        $H = $headH + $plotH + 6;
        $slotLabel = fn ($s) => $s === 0 ? '24' : (string) $s;
        $days = $sheets ?: ['' => ['slots' => [], 'fluids' => Chart::balance(collect()), 'vitals' => collect()]];
        $ml = fn ($n) => $n ? number_format($n) : '';
    @endphp

    @foreach ($days as $day => $sheet)
        <div @class(['sheet-break' => ! $loop->first])>
        @include('print.partials.patient-card', ['patient' => $study->patient, 'study' => $study, 'doctor' => $study->doctor])

        <h2 class="doc-title" style="margin-bottom:2px;">Registro Clínico de Enfermería</h2>
        <p style="text-align:center; font-size:10px; color:#5b6472; margin:0 0 6px;">
            @if ($day !== '')
                Día clínico {{ \Carbon\Carbon::parse($day)->format('d/m/Y') }} 08:00 → {{ \Carbon\Carbon::parse($day)->addDay()->format('d/m/Y') }} 06:00
            @else
                Fecha: ____/____/________
            @endif
            @if ($study->currentBedAssignment?->bed) · Cama {{ $study->currentBedAssignment->bed->name }} @endif
        </p>

        @php $plot = Chart::plot($sheet['slots'], $labelW, $colW, $headH, $plotH); @endphp
        <svg class="chart" viewBox="0 0 {{ $W }} {{ $H }}" xmlns="http://www.w3.org/2000/svg" font-family="Helvetica, Arial, sans-serif" role="img" aria-label="Gráfica horaria de frecuencia cardiaca y temperatura">
            <rect x="0" y="0" width="{{ $W }}" height="{{ $headH }}" fill="#f1f7f6" />
            <text x="40" y="15" font-size="11" font-weight="700" fill="#1b3556" text-anchor="middle">F.C.</text>
            <text x="120" y="15" font-size="11" font-weight="700" fill="#1b3556" text-anchor="middle">TEMP</text>
            @foreach (Chart::SLOTS as $i => $slot)
                <text x="{{ $labelW + ($i + 0.5) * $colW }}" y="15" font-size="11" font-weight="700" fill="#1b3556" text-anchor="middle">{{ $slotLabel($slot) }}</text>
            @endforeach
            {{-- Rejilla: una línea por cada 10 lpm; etiqueta de temperatura cada 20 lpm (1 °C). --}}
            @for ($k = 0; $k <= 12; $k++)
                @php $y = $headH + $k * $rowH; $fc = 170 - $k * 10; @endphp
                <line x1="0" y1="{{ $y }}" x2="{{ $W }}" y2="{{ $y }}" stroke="{{ $fc % 20 === 10 ? '#9fb0c8' : '#d7deea' }}" stroke-width="1" />
                <text x="40" y="{{ $y + 4 }}" font-size="10" fill="#1b3556" text-anchor="middle">{{ $fc }}</text>
                @if ($fc % 20 === 10)
                    <text x="120" y="{{ $y + 4 }}" font-size="10" fill="#1d4ed8" text-anchor="middle">{{ 35 + ($fc - 50) / 20 }}</text>
                @endif
            @endfor
            <line x1="80" y1="0" x2="80" y2="{{ $H }}" stroke="#c9d2e0" />
            @for ($i = 0; $i <= 12; $i++)
                <line x1="{{ $labelW + $i * $colW }}" y1="0" x2="{{ $labelW + $i * $colW }}" y2="{{ $H }}" stroke="#c9d2e0" />
            @endfor
            {{-- Series --}}
            @if (count($plot['fc']) > 1)
                <polyline fill="none" stroke="#dc2626" stroke-width="2" points="{{ collect($plot['fc'])->map(fn ($p) => $p['x'] . ',' . $p['y'])->implode(' ') }}" />
            @endif
            @foreach ($plot['fc'] as $p)
                <circle cx="{{ $p['x'] }}" cy="{{ $p['y'] }}" r="4" fill="#dc2626" />
                <text x="{{ $p['x'] + 6 }}" y="{{ $p['y'] - 5 }}" font-size="9" fill="#dc2626">{{ $p['v'] }}</text>
            @endforeach
            @if (count($plot['temp']) > 1)
                <polyline fill="none" stroke="#1d4ed8" stroke-width="2" stroke-dasharray="6 4" points="{{ collect($plot['temp'])->map(fn ($p) => $p['x'] . ',' . $p['y'])->implode(' ') }}" />
            @endif
            @foreach ($plot['temp'] as $p)
                <rect x="{{ $p['x'] - 4 }}" y="{{ $p['y'] - 4 }}" width="8" height="8" fill="#1d4ed8" />
                <text x="{{ $p['x'] + 6 }}" y="{{ $p['y'] + 12 }}" font-size="9" fill="#1d4ed8">{{ $p['v'] }}</text>
            @endforeach
        </svg>
        <table class="fm grid-h">
            <colgroup><col style="width:16%;">@for ($i = 0; $i < 12; $i++)<col style="width:7%;">@endfor</colgroup>
            @foreach ([
                'Tensión arterial' => fn ($v) => $v->taText(),
                'Frecuencia respiratoria' => fn ($v) => $v->fr,
                'Sat O₂ (%)' => fn ($v) => $v->spo2,
                'Glicemia capilar' => fn ($v) => $v->glucose,
                'Peso (kg)' => fn ($v) => $v->weight,
                'Talla (m)' => fn ($v) => $v->height,
                'Escala de dolor 0-10' => fn ($v) => $v->pain,
                'Área de dolor' => fn ($v) => $v->pain_area,
            ] as $rowLabel => $get)
                <tr>
                    <th style="text-transform:none; font-size:8.5px;">{{ $rowLabel }}</th>
                    @foreach (Chart::SLOTS as $slot)
                        @php $vs = $sheet['slots'][$slot] ?? null; @endphp
                        <td class="num">{{ $vs ? $get($vs) : '' }}</td>
                    @endforeach
                </tr>
            @endforeach
        </table>
        <p class="muted-note">● F.C. (lpm, escala izquierda) &nbsp; ■ Temperatura (°C, escala derecha). Si hay dos tomas en la misma columna se grafica la más reciente; todas constan en el expediente electrónico.</p>

        {{-- Control de líquidos --}}
        @php $b = $sheet['fluids']; @endphp
        <div class="band">Control de líquidos (ml)</div>
        <table class="fm">
            <colgroup><col style="width:6%;"><col style="width:34%;"><col style="width:15%;"><col style="width:15%;"><col style="width:15%;"><col style="width:15%;"></colgroup>
            <tr><th colspan="2">Concepto</th>@foreach (Fluid::SHIFTS as $sk => $sl)<th class="c">{{ $sk }}</th>@endforeach<th class="c">Total 24 h</th></tr>
            @foreach (['ingreso' => 'Ingresos', 'egreso' => 'Egresos'] as $dir => $dirLabel)
                @foreach (Fluid::CATEGORIES[$dir] as $ck => $cl)
                    <tr>
                        @if ($loop->first)<th rowspan="{{ count(Fluid::CATEGORIES[$dir]) + 1 }}" style="writing-mode:vertical-rl; transform:rotate(180deg); text-align:center;">{{ $dirLabel }}</th>@endif
                        <td>{{ $cl }}</td>
                        @foreach (Fluid::SHIFTS as $sk => $sl)<td class="r">{{ $ml($b['shifts'][$sk][$dir][$ck] ?? 0) }}</td>@endforeach
                        <td class="r">{{ $ml(array_sum(array_map(fn ($sh) => $sh[$dir][$ck] ?? 0, $b['shifts']))) }}</td>
                    </tr>
                @endforeach
                <tr style="font-weight:700;">
                    <td>TOTAL {{ mb_strtoupper($dirLabel) }}</td>
                    @foreach (Fluid::SHIFTS as $sk => $sl)<td class="r">{{ $ml($b['shifts'][$sk][$dir === 'ingreso' ? 'ingresos' : 'egresos']) }}</td>@endforeach
                    <td class="r">{{ $ml($b[$dir === 'ingreso' ? 'ingresos' : 'egresos']) }}</td>
                </tr>
            @endforeach
            <tr style="font-weight:700; background:#f1f7f6;">
                <td colspan="2">BALANCE (ingresos − egresos)</td>
                @foreach (Fluid::SHIFTS as $sk => $sl)
                    @php $bal = $b['shifts'][$sk]['balance']; @endphp
                    <td class="r">{{ ($b['shifts'][$sk]['ingresos'] || $b['shifts'][$sk]['egresos']) ? ($bal > 0 ? '+' : '') . number_format($bal) : '' }}</td>
                @endforeach
                <td class="r">{{ ($b['ingresos'] || $b['egresos']) ? ($b['balance'] > 0 ? '+' : '') . number_format($b['balance']) : '' }}</td>
            </tr>
        </table>

        {{-- Medicamentos (del kárdex) · Sondas y catéter --}}
        <table style="width:100%; border-collapse:collapse; margin-top:8px;"><tr>
            <td style="width:62%; vertical-align:top; padding-right:6px;">
                <div class="band" style="margin-top:0;">Medicamentos</div>
                <table class="fm">
                    <tr><th style="width:44%;">Prescripción</th><th>Dosis</th><th>Vía</th><th>Horario</th></tr>
                    @forelse (($kardex?->meds ?? collect())->sortBy('created_at') as $m)
                        <tr @class(['void' => $m->suspended])><td>{{ $m->medication }}</td><td>{{ $m->dose }}</td><td>{{ $m->route }}</td><td>{{ $m->schedule ?: $m->frequency }}</td></tr>
                    @empty
                        @include('print.partials.blank-rows', ['cols' => 4, 'rows' => 6])
                    @endforelse
                </table>
            </td>
            <td style="vertical-align:top;">
                @foreach (\App\Models\NursingDevice::KINDS as $kind => $kindLabel)
                    <div class="band" @if($loop->first) style="margin-top:0;" @endif>{{ $kindLabel === 'Sonda' ? 'Sondas' : $kindLabel }}</div>
                    @php $list = $devices->where('kind', $kind); @endphp
                    <table class="fm">
                        @forelse ($list as $d)
                            <tr @class(['void' => $d->voided_at])><td>
                                @if ($d->description)<strong>{{ $d->description }}</strong><br>@endif
                                <span class="lbl">Instalación:</span> {{ $d->installed_on?->format('d/m/Y') }}<br>
                                <span class="lbl">Calibre:</span> {{ $d->caliber }}<br>
                                @if ($kind === 'sonda')<span class="lbl">Globo:</span> {{ $d->balloon }}<br>@else<span class="lbl">Sitio de punción:</span> {{ $d->puncture_site }}<br>@endif
                                <span class="lbl">Retiro:</span> {{ $d->removed_on?->format('d/m/Y') }}
                                @if ($d->voided_at)<br><em>Anulado: {{ $d->void_reason }}</em>@endif
                            </td></tr>
                        @empty
                            <tr><td><span class="lbl">Fecha de instalación:</span><br><span class="lbl">Calibre:</span><br>
                                <span class="lbl">{{ $kind === 'sonda' ? 'Globo:' : 'Sitio de punción:' }}</span><br><span class="lbl">Fecha de retiro:</span></td></tr>
                        @endforelse
                    </table>
                @endforeach
            </td>
        </tr></table>

        {{-- Soluciones parenterales y hemoderivados · Observaciones --}}
        <table style="width:100%; border-collapse:collapse; margin-top:4px;"><tr>
            <td style="width:62%; vertical-align:top; padding-right:6px;">
                <div class="band">Soluciones parenterales y hemoderivados</div>
                <table class="fm">
                    <tr><th style="width:40%;">Prescripción</th><th>Dosis</th><th class="c">Hora I</th><th class="c">Hora T</th><th>Horario</th></tr>
                    @forelse ($solutions as $sol)
                        <tr @class(['void' => $sol->voided_at])>
                            <td>{{ $sol->prescription }}@if ($sol->kind === 'hemoderivado') <span class="lbl">(hemoderivado)</span>@endif</td>
                            <td>{{ $sol->dose }}</td>
                            <td class="num">{{ $sol->started_at?->format('d/m H:i') }}</td>
                            <td class="num">{{ $sol->ended_at?->format('d/m H:i') }}</td>
                            <td>{{ $sol->schedule }}</td>
                        </tr>
                    @empty
                        @include('print.partials.blank-rows', ['cols' => 5, 'rows' => 4])
                    @endforelse
                </table>
            </td>
            <td style="vertical-align:top;">
                <div class="band">Observaciones</div>
                <table class="fm"><tr><td style="height:2.6cm;">
                    @foreach ($observations as $o)
                        <div style="margin-bottom:3px;"><span class="lbl">{{ $o->created_at->format('d/m H:i') }} · {{ $o->nurse?->name }}:</span> {{ $o->observations }}</div>
                    @endforeach
                </td></tr></table>
            </td>
        </tr></table>

        <table style="width:100%; margin-top:22px; page-break-inside:avoid;"><tr>
            @foreach (Fluid::SHIFTS as $sk => $sl)
                <td style="width:33%; text-align:center; padding:0 8px;">
                    <div class="sig-line" style="margin-bottom:4px;"></div>
                    <span style="font-size:9.5px; color:#1b3556;">Enfermería turno {{ $sl }}</span><br>
                    <span style="font-size:8.5px; color:#8a93a3;">Nombre y firma</span>
                </td>
            @endforeach
        </tr></table>
        </div>
    @endforeach
@endsection
