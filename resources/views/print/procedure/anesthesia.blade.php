@extends('print.layout')
@section('doc_type', 'Hoja de Anestesia Trans-operatoria')
@section('doc_folio', '#' . $study->id)
@section('doc_date', 'Fecha: ' . \Carbon\Carbon::parse($study->study_date)->format('d/m/Y'))
@section('content')
    @include('print.partials.patient-card', ['patient' => $study->patient, 'study' => $study, 'doctor' => $study->doctor])

    <h2 class="doc-title">Registro Anestésico</h2>
    <div class="doc-title-underline"></div>

    @php
        // Formato en blanco: los campos van vacíos con altura para escribir, y las secciones
        // condicionales se imprimen igual (pautadas) — el registro anestésico en papel se llena
        // durante el acto quirúrgico, así que la hoja debe salir completa aunque no haya captura.
        $blank = $isBlank ?? false;
        $none = $blank ? '' : '—';
        $cell = 'padding:5px 8px; border:1px solid #d7deea;' . ($blank ? ' height:1.05cm; vertical-align:top;' : '');
    @endphp
    <table style="width:100%; border-collapse:collapse; margin-bottom:14px; font-size:11px;">
        <tr>
            <td style="{{ $cell }}"><span class="label">ASA</span><br>{{ $record->asa ?: $none }}</td>
            <td style="{{ $cell }}"><span class="label">Mallampati</span><br>{{ $record->mallampati ?: $none }}</td>
            <td style="{{ $cell }}"><span class="label">Caprini (TVP)</span><br>{{ $record->caprini_score !== null ? $record->caprini_score : $none }}</td>
            <td style="{{ $cell }}"><span class="label">Ayuno</span><br>{{ $record->fasting_hours !== null ? $record->fasting_hours . ' h' : $none }}</td>
            <td style="{{ $cell }}"><span class="label">Apto para alta</span><br>
                {{ $blank ? 'Sí ☐  No ☐' : ($record->discharge_fit ? 'Sí' : 'No') }}</td>
        </tr>
        <tr>
            <td colspan="2" style="{{ $cell }}"><span class="label">Técnica anestésica (NOM-006)</span><br>
                {{ \App\Models\AnesthesiaRecord::TECHNIQUES[$record->technique] ?? $none }}</td>
            <td colspan="2" style="{{ $cell }}"><span class="label">Balance (ml): líquidos / sangrado / uresis</span><br>
                <span class="tabular-nums">{{ $record->fluids_ml ?? '____' }} / {{ $record->blood_loss_ml ?? '____' }} / {{ $record->urine_ml ?? '____' }}</span></td>
        </tr>
    </table>

    @if ($record->pre_assessment || $blank)
        <div style="margin-bottom:10px; page-break-inside:avoid;"><span class="label">Valoración preanestésica</span>
            @if ($blank)
                <table style="width:100%; border-collapse:collapse;">
                    @include('print.partials.blank-rows', ['cols' => 1, 'rows' => 3])
                </table>
            @else
                <div class="section-body">{!! nl2br(e($record->pre_assessment)) !!}</div>
            @endif
        </div>
    @endif

    {{-- Laboratorios preoperatorios: poblados del sistema (el formato de referencia los transcribe a mano). --}}
    @if (isset($labItems) && $labItems->isNotEmpty())
        <div style="margin-bottom:10px; page-break-inside:avoid;"><span class="label">Estudios de laboratorio y gabinete (preoperatorios)</span>
            <table style="width:100%; border-collapse:collapse; font-size:10.5px; margin-top:4px;">
                <tr style="background:#f1f7f6;">
                    <th style="padding:3px 8px; border:1px solid #d7deea; text-align:left;">Estudio</th>
                    <th style="padding:3px 8px; border:1px solid #d7deea; text-align:left;">Resultado</th>
                    <th style="padding:3px 8px; border:1px solid #d7deea; text-align:left;">Fecha</th>
                </tr>
                @foreach ($labItems as $li)
                    <tr>
                        <td style="padding:3px 8px; border:1px solid #d7deea;">{{ $li->test_name }}@if($li->has_abnormal) <strong style="color:#b3261e;">*</strong>@endif</td>
                        <td style="padding:3px 8px; border:1px solid #d7deea;">
                            @php $vals = is_array($li->values) ? $li->values : []; @endphp
                            @forelse ($vals as $vk => $vv)
                                {{ is_int($vk) ? '' : ucfirst(str_replace('_', ' ', $vk)) . ': ' }}{{ is_scalar($vv) ? $vv : (is_array($vv) ? implode(' ', array_filter($vv, 'is_scalar')) : '') }}@if(!$loop->last) · @endif
                            @empty
                                —
                            @endforelse
                        </td>
                        <td style="padding:3px 8px; border:1px solid #d7deea;">{{ optional($li->resulted_at)->format('d/m/Y') ?? '—' }}</td>
                    </tr>
                @endforeach
            </table>
            <p style="font-size:8.5px; color:#8a93a3; margin:2px 0 0;">* Con valores fuera de rango — ver reporte de laboratorio.</p>
        </div>
    @endif

    {{-- Tiempos de anestesia (del registro de tiempos de la cirugía). --}}
    @php $surgery = $study->surgery; @endphp
    @if (($surgery && ($surgery->anesthesia_start || $surgery->exit_at)) || $blank)
        <div style="margin-bottom:10px; page-break-inside:avoid;"><span class="label">Tiempo de anestesia</span>
            <div class="section-body" style="font-size:11px;">
                Inicio: <strong>{{ optional($surgery?->anesthesia_start)->format('H:i') ?? ($blank ? '____:____' : '—') }}</strong>
                &nbsp;·&nbsp; Salida de sala: <strong>{{ optional($surgery?->exit_at)->format('H:i') ?? ($blank ? '____:____' : '—') }}</strong>
            </div>
        </div>
    @endif

    @if ($record->premedication || $blank)
        <div style="margin-bottom:10px; page-break-inside:avoid;"><span class="label">Medicación preanestésica</span>
            @if ($blank)
                <table style="width:100%; border-collapse:collapse;">
                    @include('print.partials.blank-rows', ['cols' => 1, 'rows' => 2])
                </table>
            @else
                <div class="section-body">{!! nl2br(e($record->premedication)) !!}</div>
            @endif
        </div>
    @endif

    {{-- ── Hoja trans-operatoria estructurada (formato p.19, NOM-006). Registros anteriores al
         2026-10-16 no tienen estos campos: la sección sale pautada en blanco en vez de omitirse
         solo cuando el formato entero está en blanco; si hay registro viejo, se omite. ── --}}
    @php
        $cat = \App\Models\AnesthesiaRecord::CATALOG;
        $ts = is_array($record->trans_setup) ? $record->trans_setup : [];
        $vitals = is_array($record->vitals) ? $record->vitals : [];
        $agents = is_array($record->agents) ? $record->agents : [];
        $bal = is_array($record->balance) ? $record->balance : [];
        $hasStructured = count($vitals) || count($agents) || count(array_filter(\Illuminate\Support\Arr::dot($ts), fn ($v) => $v !== null && $v !== ''));
        $showStructured = $blank || $hasStructured;
        $t = fn (string $p) => data_get($ts, $p);
        $yn = fn ($v) => $v === 'si' ? 'Sí ☒ No ☐' : ($v === 'no' ? 'Sí ☐ No ☒' : 'Sí ☐ No ☐');
        $opt = fn ($v, $want, $label) => ($v === $want ? '☒ ' : '☐ ') . $label;
    @endphp
    <style>
        .tx { width:100%; border-collapse:collapse; font-size:9.5px; margin-bottom:6px; }
        .tx td { border:1px solid #d7deea; padding:2px 5px; vertical-align:top; }
        .tx .h { background:#1d4ed8; color:#fff; font-weight:700; font-size:8.5px; text-transform:uppercase; letter-spacing:.3px; }
        .tx .k { color:#5b6472; }
    </style>
    @if ($showStructured)
        <table class="tx" style="page-break-inside:avoid;">
            <tr><td class="h" colspan="2" style="width:62%">Valoración pre-inducción</td><td class="h" colspan="2">Monitoreo pre-inducción</td></tr>
            <tr>
                <td colspan="2">
                    <span class="k">T.A.</span> {{ $t('pre_induction.ta') ?: '______' }} &nbsp;
                    <span class="k">Pulso</span> {{ $t('pre_induction.pulso') ?: '____' }} &nbsp;
                    <span class="k">F.R.</span> {{ $t('pre_induction.fr') ?: '____' }} &nbsp;
                    <span class="k">SpO₂</span> {{ $t('pre_induction.spo2') ?: '____' }}<br>
                    <span class="k">Punción venosa · sitio</span> {{ $t('pre_induction.venous_site') ?: '__________' }} &nbsp;
                    <span class="k">calibre</span> {{ $t('pre_induction.venous_gauge') ?: '____' }} &nbsp;
                    <span class="k">permeable</span> {{ $yn($t('pre_induction.venous_patent')) }}
                </td>
                <td colspan="2">
                    <span class="k">Derivaciones EKG</span> {{ $opt($t('monitoring.ekg_leads'), '3', '3') }} {{ $opt($t('monitoring.ekg_leads'), '5', '5') }}
                </td>
            </tr>
            @php $checks = $cat['pre_induction_checks']; $mon = collect($cat['monitoring'])->except('ekg')->all(); @endphp
            @foreach (array_keys(array_pad(array_keys($checks), max(count($checks), count($mon)), null)) as $i)
                @php $ck = array_keys($checks)[$i] ?? null; $mk = array_keys($mon)[$i] ?? null; @endphp
                <tr>
                    <td style="width:30%">@if ($ck) {{ $checks[$ck] }} @endif</td>
                    <td>@if ($ck) {{ $yn($t("pre_induction.checks.$ck.on")) }} {{ $t("pre_induction.checks.$ck.detail") }} @endif</td>
                    <td style="width:24%">@if ($mk) {{ $mon[$mk] }} @endif</td>
                    <td>@if ($mk) {{ $yn($t("monitoring.$mk")) }} @endif</td>
                </tr>
            @endforeach
        </table>

        <table class="tx" style="page-break-inside:avoid;">
            <tr><td class="h" style="width:28%">Posición</td><td class="h" style="width:36%">Anestesia general</td><td class="h">Anestesia regional</td></tr>
            <tr>
                <td>
                    <span class="k">Posición</span> {{ $t('position') ?: '__________' }}<br>
                    <span class="k">Brazos</span> {{ $opt($t('arms'), 'abducidos', 'Ab') }} {{ $opt($t('arms'), 'aducidos', 'Ad') }}<br>
                    <span class="k">Torniquete · sitio</span> {{ $t('tourniquet.site') ?: '________' }}<br>
                    <span class="k">Presión</span> {{ $t('tourniquet.pressure') ?: '____' }} mmHg &nbsp;
                    <span class="k">Duración</span> {{ $t('tourniquet.duration') ?: '____' }}
                </td>
                <td>
                    <span class="k">Inducción</span> {{ $opt($t('general.induction'), 'iv', 'IV') }} {{ $opt($t('general.induction'), 'inhalada', 'Inhalada') }}<br>
                    <span class="k">TOT calibre</span> {{ $t('general.tot_caliber') ?: '____' }}
                    {{ $opt($t('general.tot_route'), 'oral', 'Oral') }} {{ $opt($t('general.tot_route'), 'nasal', 'Nasal') }}<br>
                    <span class="k">Cormack</span> {{ $t('general.cormack') ?: '____' }} &nbsp;
                    <span class="k">Intentos</span> {{ $t('general.attempts') ?? '____' }}<br>
                    <span class="k">Dispositivo supraglótico</span> {{ $t('general.supraglottic') ?: '________' }}<br>
                    @foreach ($cat['general_flags'] as $fk => $fl)
                        {{ $fl }}: {{ $yn($t("general.$fk")) }}@if(!$loop->last)<br>@endif
                    @endforeach
                </td>
                <td>
                    <span class="k">Bloqueo neuroaxial</span>
                    {{ $opt($t('regional.neuraxial'), 'epidural', 'Epidural') }} {{ $opt($t('regional.neuraxial'), 'subaracnoideo', 'Subaracnoideo') }} {{ $opt($t('regional.neuraxial'), 'mixto', 'Mixto') }}<br>
                    <span class="k">Esp. vertebral</span> {{ $t('regional.space') ?: '____' }} &nbsp;
                    <span class="k">Aguja</span> {{ $t('regional.needle') ?: '____' }} &nbsp;
                    <span class="k">Catéter</span> {{ $t('regional.catheter') ?: '____' }}<br>
                    <span class="k">Acceso</span> {{ $opt($t('regional.access'), 'media', 'Línea media') }} {{ $opt($t('regional.access'), 'paramedia', 'Paramedia') }} &nbsp;
                    <span class="k">Nivel</span> {{ $t('regional.level') ?: '____' }}<br>
                    @foreach ($cat['regional_flags'] as $fk => $fl)
                        {{ $fl }}: {{ $yn($t("regional.$fk")) }}<br>
                    @endforeach
                    <span class="k">Bloqueo de plexo</span> {{ $t('regional.plexus') ?: '________' }} &nbsp;
                    <span class="k">Catéter</span> {{ $t('regional.plexus_catheter') ?: '____' }}<br>
                    @foreach ($cat['plexus_flags'] as $fk => $fl)
                        {{ $fl }}: {{ $yn($t("regional.plexus_flags.$fk")) }}<br>
                    @endforeach
                    <span class="k">Anestésicos locales</span> {{ $t('regional.local_anesthetics') ?: '________' }}
                </td>
            </tr>
        </table>

        <div style="margin-bottom:4px;"><span class="label">Registro trans-anestésico (cada 5 min)</span></div>
        @include('print.partials.anesthesia-chart', ['vitals' => $vitals, 'agents' => $agents])

        <div style="page-break-inside:avoid;"><span class="label">Fármacos, soluciones y hemocomponentes</span>
            <table class="tx" style="margin-top:3px;">
                <tr style="background:#f1f7f6;"><td style="width:5%">#</td><td style="width:9%">Hora</td><td style="width:15%">Tipo</td><td>Nombre</td><td style="width:16%">Dosis / volumen</td><td style="width:12%">Vía</td></tr>
                @foreach ($agents as $i => $a)
                    <tr><td>{{ $i + 1 }}</td><td>{{ $a['t'] ?? '' }}</td><td>{{ $cat['agent_kinds'][$a['kind'] ?? ''] ?? '' }}</td>
                        <td>{{ $a['name'] ?? '' }}</td><td>{{ $a['dose'] ?? '' }}</td><td>{{ $a['route'] ?? '' }}</td></tr>
                @endforeach
                @if (! count($agents))
                    @include('print.partials.blank-rows', ['cols' => 6, 'rows' => 4])
                @endif
            </table>
        </div>
    @endif

    {{-- Balance (pie del formato p.19). Ingresos totales / sangrado / diuresis = columnas de siempre. --}}
    @php
        $ingresos = $record->fluids_ml; $egresosTot = collect([$record->blood_loss_ml, $record->urine_ml, $bal['egresos'] ?? null])->filter(fn ($v) => $v !== null);
    @endphp
    @if ($showStructured || count(array_filter($bal, fn ($v) => $v !== null)))
        <table class="tx" style="page-break-inside:avoid;">
            <tr><td class="h" colspan="8">Balance de líquidos (ml)</td></tr>
            <tr>
                <td><span class="k">Ingresos</span><br>{{ $ingresos ?? '____' }}</td>
                <td><span class="k">Egresos</span><br>{{ $egresosTot->isNotEmpty() ? $egresosTot->sum() : '____' }}</td>
                <td><span class="k">Total</span><br>{{ $ingresos !== null && $egresosTot->isNotEmpty() ? sprintf('%+d', $ingresos - $egresosTot->sum()) : '____' }}</td>
                <td><span class="k">Cristaloides</span><br>{{ $bal['cristaloides'] ?? '____' }}</td>
                <td><span class="k">Coloides</span><br>{{ $bal['coloides'] ?? '____' }}</td>
                <td><span class="k">Hemocomponentes</span><br>{{ $bal['hemocomponentes'] ?? '____' }}</td>
                <td><span class="k">Diuresis</span><br>{{ $record->urine_ml ?? '____' }}</td>
                <td><span class="k">Sangrado</span><br>{{ $record->blood_loss_ml ?? '____' }}</td>
            </tr>
        </table>
    @endif

    {{-- Eventos sueltos (captura anterior al 2026-10-16): se imprimen si existen; en blanco ya sale la gráfica. --}}
    @if (is_array($record->trans_events) && count($record->trans_events))
        <div style="margin-bottom:10px; page-break-inside:avoid;"><span class="label">Eventos transanestésicos</span>
            <table style="width:100%; border-collapse:collapse; font-size:11px; margin-top:4px;">
                <tr style="background:#f1f7f6;">
                    <th style="padding:4px 8px; border:1px solid #d7deea; text-align:left;">Hora</th>
                    <th style="padding:4px 8px; border:1px solid #d7deea; text-align:left;">TA</th>
                    <th style="padding:4px 8px; border:1px solid #d7deea; text-align:left;">FC</th>
                    <th style="padding:4px 8px; border:1px solid #d7deea; text-align:left;">SpO₂</th>
                    <th style="padding:4px 8px; border:1px solid #d7deea; text-align:left;">Fármaco</th>
                    <th style="padding:4px 8px; border:1px solid #d7deea; text-align:left;">Dosis</th>
                    <th style="padding:4px 8px; border:1px solid #d7deea; text-align:left;">Nota</th>
                </tr>
                @foreach (($record->trans_events ?: []) as $e)
                    <tr>
                        <td style="padding:4px 8px; border:1px solid #d7deea;">{{ $e['t'] ?? '' }}</td>
                        <td style="padding:4px 8px; border:1px solid #d7deea;">{{ $e['ta'] ?? '' }}</td>
                        <td style="padding:4px 8px; border:1px solid #d7deea;">{{ $e['fc'] ?? '' }}</td>
                        <td style="padding:4px 8px; border:1px solid #d7deea;">{{ $e['spo2'] ?? '' }}</td>
                        <td style="padding:4px 8px; border:1px solid #d7deea;">{{ $e['farmaco'] ?? '' }}</td>
                        <td style="padding:4px 8px; border:1px solid #d7deea;">{{ $e['dosis'] ?? '' }}</td>
                        <td style="padding:4px 8px; border:1px solid #d7deea;">{{ $e['nota'] ?? '' }}</td>
                    </tr>
                @endforeach
            </table>
        </div>
    @endif

    {{-- Aldrete y PADSS: en blanco se imprimen los rubros de la escala con su casilla, que es
         como se califica la recuperación en papel (NOM-026 · alta de corta estancia). --}}
    @php
        $aldrete = is_array($record->aldrete) ? $record->aldrete : [];
        $aldreteRubros = ['actividad' => 'Actividad motora', 'respiracion' => 'Respiración',
            'circulacion' => 'Circulación (TA)', 'conciencia' => 'Estado de conciencia', 'saturacion' => 'Saturación O₂'];
        $padss = is_array($record->padss) ? $record->padss : [];
        $padssRubros = ['signos_vitales' => 'Signos vitales', 'deambulacion' => 'Deambulación',
            'nausea_vomito' => 'Náusea / vómito', 'dolor' => 'Dolor', 'sangrado' => 'Sangrado', 'miccion' => 'Micción'];
    @endphp
    @if (count($aldrete) || $blank)
        <div style="margin-bottom:10px; page-break-inside:avoid;"><span class="label">Escala de Aldrete (recuperación)</span>
            @if ($blank)
                <table class="grid" style="font-size:11px; margin-top:4px;">
                    <tr style="background:#f1f7f6;">
                        @foreach ($aldreteRubros as $rl) <th style="text-align:left;">{{ $rl }}</th> @endforeach
                        <th style="text-align:center;">Total</th>
                    </tr>
                    @include('print.partials.blank-rows', ['cols' => 6, 'rows' => 1])
                </table>
            @else
                <div class="section-body" style="font-size:11px;">
                    @foreach ($aldrete as $k => $v)
                        {{ $aldreteRubros[$k] ?? ucfirst(str_replace('_', ' ', $k)) }}: <strong>{{ $v }}</strong>@if(!$loop->last) · @endif
                    @endforeach
                    @if ($record->aldrete_total !== null) &nbsp;—&nbsp; Total: <strong>{{ $record->aldrete_total }}/10</strong>@endif
                </div>
            @endif
        </div>
    @endif

    @if (count($padss) || $blank)
        <div style="margin-bottom:10px; page-break-inside:avoid;"><span class="label">PADSS — alta a domicilio (ambulatoria)</span>
            @if ($blank)
                <table class="grid" style="font-size:11px; margin-top:4px;">
                    <tr style="background:#f1f7f6;">
                        @foreach ($padssRubros as $rl) <th style="text-align:left;">{{ $rl }}</th> @endforeach
                        <th style="text-align:center;">Total</th>
                    </tr>
                    @include('print.partials.blank-rows', ['cols' => 7, 'rows' => 1])
                </table>
                <p style="font-size:8.5px; color:#8a93a3; margin:2px 0 0;">Total ≥ 9/12 = apta para alta a domicilio.</p>
            @else
                <div class="section-body" style="font-size:11px;">
                    @foreach ($padss as $k => $v)
                        {{ $padssRubros[$k] ?? ucfirst(str_replace('_', ' ', $k)) }}: <strong>{{ $v }}</strong>@if(!$loop->last) · @endif
                    @endforeach
                    @if ($record->padss_total !== null)
                        &nbsp;—&nbsp; Total: <strong>{{ $record->padss_total }}/12</strong>
                        ({{ $record->padss_total >= 9 ? 'apta para alta a domicilio' : 'NO apta aún' }})
                    @endif
                </div>
            @endif
        </div>
    @endif

    @foreach (['Notas postanestésicas' => $record->post_notes, 'Complicaciones postanestésicas' => $record->complications] as $secLabel => $secVal)
        @if ($secVal || $blank)
            <div style="margin-bottom:10px; page-break-inside:avoid;"><span class="label">{{ $secLabel }}</span>
                @if ($blank)
                    <table style="width:100%; border-collapse:collapse;">
                        @include('print.partials.blank-rows', ['cols' => 1, 'rows' => 2])
                    </table>
                @else
                    <div class="section-body">{!! nl2br(e($secVal)) !!}</div>
                @endif
            </div>
        @endif
    @endforeach

    {{-- Destino del paciente al egreso de recuperación (formato de referencia; corta estancia). --}}
    <div style="margin-bottom:10px; page-break-inside:avoid;"><span class="label">Destino del paciente</span>
        <div class="section-body" style="font-size:11px;">
            @if ($record->discharge_fit)
                <strong>Domicilio</strong> (apto para alta — Aldrete {{ $record->aldrete_total !== null ? $record->aldrete_total . '/10' : 's/registro' }})
            @else
                ☐ Domicilio &nbsp;&nbsp; ☐ Hospitalización &nbsp;&nbsp; ☐ Traslado a otra unidad &nbsp;&nbsp; ☐ Urgencias
            @endif
        </div>
    </div>

    <div style="margin-top:46px; text-align:center;">
        @if(!empty($signature))
            <img src="{{ $signature }}" alt="Firma autógrafa" style="height:64px; width:auto; margin-bottom:-14px;">
        @endif
        <div class="sig-line"></div>
        <p style="font-weight:bold; color:#1b3556; margin:0; font-size:12px;">{{ ($signerName ?? null) ?: 'Anestesiólogo(a)' }}</p>
        @if(!empty($signerCedula))<p style="font-size:9.5px; color:#5b6472; margin:1px 0 0;">Cédula profesional: {{ $signerCedula }}</p>@endif
        <p style="font-size:9px; color:#8a93a3; margin:2px 0 0;">Finalizado: {{ optional($record->finalized_at)->format('d/m/Y H:i') ?? '—' }}</p>
    </div>
@endsection
