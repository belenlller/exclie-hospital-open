{{--
    Gráfica trans-anestésica (formato p.19) en SVG: imprime nítida en carta a cualquier zoom.
    Geometría en App\Support\AnesthesiaChart. Convención del papel: TA ▼ sistólica / ▲ diastólica
    unidas por una línea, pulso ● unido por línea, FR ○, temperatura △ (eje derecho, °C).
    Debajo, los renglones del papel: SpO₂ · FiO₂ · EtCO₂ · BIS · ventilación, valor por columna.
    Uso: @include('print.partials.anesthesia-chart', ['vitals' => [...], 'agents' => [...]])
--}}
@php
    $AC = \App\Support\AnesthesiaChart::class;
    $segments = $AC::segments($vitals ?? [], $agents ?? []);
    $W = 740; $L = 78; $R = 30; $PW = $W - $L - $R; $cw = $PW / $AC::COLUMNS;
    $TOP = 26;  $PH = 180;          // encabezado de horas + marcas de fármacos; alto de la gráfica
    $rowH = 13;
    $tableRows = [
        'spo2' => 'SpO₂ %', 'fio2' => 'FiO₂ %', 'etco2' => 'EtCO₂', 'bis' => 'BIS',
        'vt' => 'VT ml', 'vfr' => 'FR vent.', 'paw' => 'Paw', 'peep' => 'PEEP', 'ie' => 'Rel. I:E', 'mode' => 'Modo',
    ];
    $H = $TOP + $PH + 6 + count($tableRows) * $rowH + 2;
    $px = fn ($x) => round($L + $x * $cw, 1);
@endphp
@foreach ($segments as $seg)
    <svg viewBox="0 0 {{ $W }} {{ $H }}" width="100%" style="display:block; margin:4px 0 2px; page-break-inside:avoid; font-family:Arial, sans-serif;" xmlns="http://www.w3.org/2000/svg">
        {{-- Rejilla de 5 min: línea fina; cada 15 min media; cada hora gruesa. --}}
        @for ($c = 0; $c <= $AC::COLUMNS; $c++)
            <line x1="{{ $px($c) }}" y1="{{ $TOP - 12 }}" x2="{{ $px($c) }}" y2="{{ $H - 2 }}"
                  stroke="{{ $c % 12 === 0 ? '#8a93a3' : ($c % 3 === 0 ? '#b9c2d0' : '#e3e8ef') }}" stroke-width="{{ $c % 12 === 0 ? 1 : .6 }}" />
        @endfor
        @foreach ($seg['labels'] as $c => $label)
            <text x="{{ $px($c) + 2 }}" y="10" font-size="8" fill="#1b3556">{{ $label }}</text>
        @endforeach
        @if ($seg['start'] === null)
            <text x="4" y="10" font-size="7.5" fill="#8a93a3">Hora →</text>
        @endif
        <text x="4" y="{{ $TOP - 3 }}" font-size="7" fill="#5b6472">Fármacos ↓</text>
        @foreach ($seg['agents'] as $a)
            <circle cx="{{ $px($a['x']) }}" cy="{{ $TOP - 6 }}" r="5" fill="#fff" stroke="#2f5cc4" stroke-width=".8" />
            <text x="{{ $px($a['x']) }}" y="{{ $TOP - 3.5 }}" font-size="6.5" text-anchor="middle" fill="#2f5cc4">{{ $a['n'] }}</text>
        @endforeach

        {{-- Escala 0–200 (izquierda) y °C (derecha). --}}
        <g transform="translate(0,{{ $TOP }})">
            <rect x="{{ $L }}" y="0" width="{{ $PW }}" height="{{ $PH }}" fill="none" stroke="#8a93a3" stroke-width=".8" />
            @for ($v = 0; $v <= $AC::Y_MAX; $v += 20)
                <line x1="{{ $L }}" y1="{{ $AC::y($v, $PH) }}" x2="{{ $L + $PW }}" y2="{{ $AC::y($v, $PH) }}" stroke="{{ $v % 40 === 0 ? '#c9d1dc' : '#e9edf2' }}" stroke-width=".6" />
                <text x="{{ $L - 3 }}" y="{{ $AC::y($v, $PH) + 3 }}" font-size="7.5" text-anchor="end" fill="#1b3556">{{ $v }}</text>
            @endfor
            @for ($t = $AC::TEMP_MIN; $t <= $AC::TEMP_MAX; $t += 3)
                <text x="{{ $L + $PW + 3 }}" y="{{ $AC::yTemp($t, $PH) + 3 }}" font-size="7" fill="#b45309">{{ $t }}°</text>
            @endfor
            <text x="4" y="14" font-size="7.5" fill="#1b3556">▼▲ TA</text>
            <text x="4" y="26" font-size="7.5" fill="#1b3556">● Pulso</text>
            <text x="4" y="38" font-size="7.5" fill="#1b3556">○ F. resp.</text>
            <text x="4" y="50" font-size="7.5" fill="#b45309">△ Temp.</text>

            @php
                $pts = $seg['points'];
                $line = function (string $key, callable $yFn) use ($pts, $px, $PH) {
                    $p = array_filter($pts, fn ($r) => isset($r[$key]) && $r[$key] !== null);
                    return implode(' ', array_map(fn ($r) => $px($r['x']) . ',' . $yFn((float) $r[$key], $PH), $p));
                };
            @endphp
            {{-- Pulso: puntos unidos. --}}
            <polyline points="{{ $line('pulso', [$AC, 'y']) }}" fill="none" stroke="#1b3556" stroke-width=".9" />
            {{-- Temperatura: línea punteada en el eje derecho. --}}
            <polyline points="{{ $line('temp', [$AC, 'yTemp']) }}" fill="none" stroke="#b45309" stroke-width=".8" stroke-dasharray="2,2" />
            @foreach ($pts as $p)
                @php $x = $px($p['x']); @endphp
                @if (isset($p['ta_sys'], $p['ta_dia']))
                    <line x1="{{ $x }}" y1="{{ $AC::y($p['ta_sys'], $PH) }}" x2="{{ $x }}" y2="{{ $AC::y($p['ta_dia'], $PH) }}" stroke="#b3261e" stroke-width=".7" />
                @endif
                @isset($p['ta_sys'])
                    @php $y = $AC::y($p['ta_sys'], $PH); @endphp
                    <path d="M{{ $x - 3.5 }},{{ $y - 5 }} L{{ $x + 3.5 }},{{ $y - 5 }} L{{ $x }},{{ $y }} Z" fill="#b3261e" />
                @endisset
                @isset($p['ta_dia'])
                    @php $y = $AC::y($p['ta_dia'], $PH); @endphp
                    <path d="M{{ $x - 3.5 }},{{ $y + 5 }} L{{ $x + 3.5 }},{{ $y + 5 }} L{{ $x }},{{ $y }} Z" fill="#b3261e" />
                @endisset
                @isset($p['pulso'])
                    <circle cx="{{ $x }}" cy="{{ $AC::y($p['pulso'], $PH) }}" r="2.3" fill="#1b3556" />
                @endisset
                @isset($p['fr'])
                    <circle cx="{{ $x }}" cy="{{ $AC::y($p['fr'], $PH) }}" r="2.2" fill="#fff" stroke="#2f5cc4" stroke-width="1" />
                @endisset
                @isset($p['temp'])
                    @php $y = $AC::yTemp($p['temp'], $PH); @endphp
                    <path d="M{{ $x }},{{ $y - 3.5 }} L{{ $x + 3.2 }},{{ $y + 2 }} L{{ $x - 3.2 }},{{ $y + 2 }} Z" fill="#fff" stroke="#b45309" stroke-width=".9" />
                @endisset
            @endforeach
        </g>

        {{-- Renglones del papel: el valor de cada columna de 5 min. --}}
        <g transform="translate(0,{{ $TOP + $PH + 6 }})">
            @foreach (array_keys($tableRows) as $i => $key)
                @php $y = $i * $rowH; @endphp
                <rect x="0" y="{{ $y }}" width="{{ $W }}" height="{{ $rowH }}" fill="{{ $i % 2 ? '#ffffff' : '#f6f9fb' }}" opacity=".7" />
                <text x="4" y="{{ $y + 9.5 }}" font-size="7.5" fill="#1b3556">{{ $tableRows[$key] }}</text>
                @foreach ($seg['cells'] as $c => $row)
                    @if (isset($row[$key]) && $row[$key] !== '')
                        <text x="{{ $px($c + .5) }}" y="{{ $y + 9.5 }}" font-size="7.5" text-anchor="middle" fill="#1d4ed8">{{ $row[$key] }}</text>
                    @endif
                @endforeach
                <line x1="0" y1="{{ $y + $rowH }}" x2="{{ $W }}" y2="{{ $y + $rowH }}" stroke="#e3e8ef" stroke-width=".6" />
            @endforeach
        </g>
    </svg>
@endforeach
<p style="font-size:8px; color:#8a93a3; margin:0 0 8px;">
    ▼ TA sistólica · ▲ TA diastólica · ● Pulso · ○ Frecuencia respiratoria (escala 0–200) · △ Temperatura (escala derecha, °C) ·
    Columnas de 5 min · Los números en círculo remiten a la tabla de fármacos.
</p>
