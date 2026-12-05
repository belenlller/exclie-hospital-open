@extends('print.layout')
@section('doc_type', 'Notas de Enfermería')
@section('doc_folio', '#' . $study->id)
@section('doc_date', 'Fecha: ' . \Carbon\Carbon::parse($study->study_date)->format('d/m/Y'))
@section('content')
    @include('print.partials.patient-card', ['patient' => $study->patient, 'study' => $study, 'doctor' => $study->doctor])

    {{-- Registro de tiempos y equipo del procedimiento (formato de corta estancia). --}}
    @php $surgery = $study->surgery; @endphp
    @if ($surgery)
        <div style="margin-bottom:14px; page-break-inside:avoid;">
            <h2 class="doc-title" style="font-size:13px; text-align:left; margin-bottom:2px;">Registro de procedimiento</h2>
            <div style="width:50px; height:2px; background:#2f5cc4; margin-bottom:8px;"></div>
            <table style="width:100%; border-collapse:collapse; font-size:10.5px;">
                <tr>
                    <td style="padding:4px 8px; border:1px solid #d7deea;"><span class="label">Ingreso a sala</span><br>{{ optional($surgery->entered_room_at)->format('H:i') ?? '—' }}</td>
                    <td style="padding:4px 8px; border:1px solid #d7deea;"><span class="label">Inicio anestesia</span><br>{{ optional($surgery->anesthesia_start)->format('H:i') ?? '—' }}</td>
                    <td style="padding:4px 8px; border:1px solid #d7deea;"><span class="label">Inicio cirugía (incisión)</span><br>{{ optional($surgery->incision_at)->format('H:i') ?? '—' }}</td>
                    <td style="padding:4px 8px; border:1px solid #d7deea;"><span class="label">Término cirugía (cierre)</span><br>{{ optional($surgery->closure_at)->format('H:i') ?? '—' }}</td>
                    <td style="padding:4px 8px; border:1px solid #d7deea;"><span class="label">Salida de sala</span><br>{{ optional($surgery->exit_at)->format('H:i') ?? '—' }}</td>
                </tr>
                <tr>
                    <td colspan="2" style="padding:4px 8px; border:1px solid #d7deea;"><span class="label">Médico</span><br>{{ $surgery->surgeon?->name ?? $study->doctor?->name ?? '—' }}</td>
                    <td colspan="2" style="padding:4px 8px; border:1px solid #d7deea;"><span class="label">Anestesiólogo(a)</span><br>{{ $surgery->anesthesiologist?->name ?? '—' }}</td>
                    <td style="padding:4px 8px; border:1px solid #d7deea;"><span class="label">Tipo de anestesia</span><br>{{ $surgery->anesthesia_type ?: '—' }}</td>
                </tr>
            </table>
        </div>
    @endif

    @foreach ($records as $rec)
        @php $v = is_array($rec->vitals) ? $rec->vitals : []; @endphp
        <div style="margin-bottom:16px; page-break-inside:avoid;">
            <h2 class="doc-title" style="font-size:13px; text-align:left; margin-bottom:2px;">Turno {{ ucfirst($rec->shift) }}</h2>
            <div style="width:50px; height:2px; background:#2f5cc4; margin-bottom:8px;"></div>

            @if (count($v))
                <table style="width:100%; border-collapse:collapse; font-size:11px; margin-bottom:8px;">
                    <tr>
                        <td style="padding:4px 8px; border:1px solid #d7deea;"><span class="label">T/A</span><br>{{ $v['ta'] ?? '—' }}</td>
                        <td style="padding:4px 8px; border:1px solid #d7deea;"><span class="label">FC</span><br>{{ $v['fc'] ?? '—' }}</td>
                        <td style="padding:4px 8px; border:1px solid #d7deea;"><span class="label">FR</span><br>{{ $v['fr'] ?? '—' }}</td>
                        <td style="padding:4px 8px; border:1px solid #d7deea;"><span class="label">Temp</span><br>{{ $v['temp'] ?? '—' }}</td>
                        <td style="padding:4px 8px; border:1px solid #d7deea;"><span class="label">SpO₂</span><br>{{ $v['spo2'] ?? '—' }}</td>
                        <td style="padding:4px 8px; border:1px solid #d7deea;"><span class="label">Dolor</span><br>{{ $v['dolor'] ?? '—' }}@if(!empty($v['dolor_escala'])) <span style="color:#8a93a3;">({{ $v['dolor_escala'] }})</span>@endif</td>
                    </tr>
                </table>
            @endif

            {{-- Escalas de valoración (riesgo de caída, dolor, etc.): la escala usada es dato, no formato. --}}
            @php $scales = is_array($rec->scales) ? array_filter($rec->scales) : []; @endphp
            @if (count($scales))
                <div style="margin-bottom:6px;"><span class="label">Escalas de valoración</span>
                    <div class="section-body" style="font-size:11px;">
                        @foreach ($scales as $sk => $sv)
                            {{ ucfirst(str_replace('_', ' ', $sk)) }}: <strong>{{ is_array($sv) ? implode(' / ', array_map(fn ($x) => is_scalar($x) ? $x : json_encode($x, JSON_UNESCAPED_UNICODE), $sv)) : $sv }}</strong>@if(!$loop->last) · @endif
                        @endforeach
                    </div>
                </div>
            @endif

            @php $liq = is_array($rec->liquids) ? array_filter($rec->liquids) : []; @endphp
            @if (count($liq))
                <div style="margin-bottom:6px;"><span class="label">Líquidos (balance)</span>
                    <div class="section-body" style="font-size:11px;">
                        @foreach ($liq as $lk => $lv)
                            {{ ucfirst(str_replace('_', ' ', $lk)) }}: <strong>{{ is_scalar($lv) ? $lv : json_encode($lv, JSON_UNESCAPED_UNICODE) }}</strong>@if(!$loop->last) · @endif
                        @endforeach
                    </div>
                </div>
            @endif

            @php $meds = is_array($rec->meds_administered) ? $rec->meds_administered : []; @endphp
            @if (count($meds))
                <div style="margin-bottom:6px;"><span class="label">Medicamentos administrados</span>
                    <div class="section-body" style="font-size:11px;">
                        @foreach ($meds as $m)<div>{{ $m['hora'] ?? '' }} — {{ $m['farmaco'] ?? '' }} {{ $m['dosis'] ?? '' }} {{ $m['via'] ?? '' }}</div>@endforeach
                    </div>
                </div>
            @endif

            @php $intraop = is_array($rec->intraop) ? $rec->intraop : []; @endphp
            @if (!empty($intraop['sterilization_validation']) || !empty($intraop['adverse_events']) || !empty($intraop['transfer_service']) || !empty(array_filter($intraop['material_count'] ?? [])))
                <div style="margin-bottom:6px;"><span class="label">Registro transoperatorio</span>
                    @if (!empty($intraop['material_count']))
                        {{-- Cuenta nueva (inicio/intermedio/final/total, p. 14) o la vieja (pre/1ª/2ª/final). --}}
                        @php
                            $mcount = $intraop['material_count'];
                            $isNew = collect($mcount)->contains(fn ($r) => is_array($r) && (isset($r['inicio']) || isset($r['intermedio'])));
                            $mlabels = \App\Support\Clinical\NursingIntraop::MATERIALS + \App\Support\Clinical\NursingIntraop::LEGACY_MATERIALS;
                            $mcols = $isNew ? ['inicio' => 'Inicio', 'intermedio' => 'Intermedio', 'final' => 'Final', 'total' => 'Total']
                                : ['pre' => 'Pre', 'primera' => '1ra Cuenta', 'segunda' => '2da Cuenta', 'final' => 'Final'];
                        @endphp
                        <table style="width:100%; border-collapse:collapse; font-size:10px; margin:4px 0;">
                            <tr style="color:#5b6472;"><td>Material</td>@foreach ($mcols as $cl)<td>{{ $cl }}</td>@endforeach</tr>
                            @foreach ($mlabels as $mk => $ml)
                                @php $row = is_array($mcount[$mk] ?? null) ? $mcount[$mk] : []; @endphp
                                @if (count(array_filter($row, fn ($v) => $v !== null && $v !== '')))
                                <tr>
                                    <td style="padding:2px 4px; border:1px solid #d7deea;">{{ $ml }}</td>
                                    @foreach (array_keys($mcols) as $ck)
                                        <td style="padding:2px 4px; border:1px solid #d7deea; text-align:center;">{{ ($row[$ck] ?? '') !== '' ? $row[$ck] : '—' }}</td>
                                    @endforeach
                                </tr>
                                @endif
                            @endforeach
                        </table>
                    @endif
                    <div class="section-body" style="font-size:11px;">
                        @if (!empty($intraop['sterilization_validation']))Validación de esterilización: <strong>{{ $intraop['sterilization_validation'] === 'positivo' ? 'Positivo' : 'Negativo' }}</strong><br>@endif
                        @if (!empty($intraop['adverse_events']))Eventos adversos: {{ $intraop['adverse_events'] }}<br>@endif
                        @if (!empty($intraop['transfer_service']))Servicio a transferir: {{ $intraop['transfer_service'] }}@endif
                    </div>
                </div>
            @endif

            @if ($rec->observations)
                <div><span class="label">Observaciones</span>
                    <div class="section-body">{!! nl2br(e($rec->observations)) !!}</div></div>
            @endif
            <p style="font-size:9px; color:#8a93a3; margin-top:6px;">
                {{ optional($rec->created_at)->format('d/m/Y H:i') }}@if($rec->nurse) · Registró: {{ $rec->nurse->name }}@endif
            </p>
        </div>
    @endforeach

    {{-- En blanco: registro clínico de enfermería pautado por turno (signos vitales +
         observaciones), como el formato en papel del establecimiento. --}}
    @if ($isBlank ?? false)
        @foreach (['Matutino', 'Vespertino', 'Nocturno'] as $turno)
            <div style="margin-bottom:14px; page-break-inside:avoid;">
                <h2 class="doc-title" style="font-size:13px; text-align:left; margin-bottom:2px;">Turno {{ $turno }}</h2>
                <div style="width:50px; height:2px; background:#2f5cc4; margin-bottom:8px;"></div>
                <table style="width:100%; border-collapse:collapse; font-size:11px; margin-bottom:6px;">
                    <tr>
                        @foreach (['Hora', 'T/A', 'FC', 'FR', 'Temp', 'SpO₂', 'Dolor'] as $sv)
                            <th style="padding:4px 8px; border:1px solid #d7deea; background:#f1f7f6; text-align:left;">
                                <span class="label">{{ $sv }}</span></th>
                        @endforeach
                    </tr>
                    @include('print.partials.blank-rows', ['cols' => 7, 'rows' => 3])
                </table>
                <span class="label">Observaciones</span>
                <table style="width:100%; border-collapse:collapse;">
                    @include('print.partials.blank-rows', ['cols' => 1, 'rows' => 3])
                </table>
            </div>
        @endforeach
    @endif

    <div style="margin-top:40px; text-align:center;">
        <div class="sig-line"></div>
        <p style="font-weight:bold; color:#1b3556; margin:0; font-size:12px;">Enfermería responsable</p>
        <p style="font-size:9px; color:#8a93a3; margin:2px 0 0;">Nombre, firma y turno</p>
    </div>
@endsection
