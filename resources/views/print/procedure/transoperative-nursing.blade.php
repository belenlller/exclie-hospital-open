{{--
    REGISTRO DE PROCEDIMIENTO TRANS-OPERATORIO — formato de la clínica (p. 14).
    Tiempos y equipo salen de la cirugía (AgendaQX) y de la nota quirúrgica; la cuenta de
    materiales y textiles, los medicamentos administrados, muestras patológicas, servicio a
    transferir e incidentes, del registro de enfermería (`nursing_records.intraop`).
    TOTAL de la cuenta = inicio + intermedio, calculado en el servidor (NursingIntraop).
    Registros viejos con la cuenta pre/1ª/2ª/final (gasas, compresas, cotonoides) se imprimen
    en sus mismas columnas de inicio/intermedio/final.
--}}
@extends('print.layout')
@use('App\Support\Clinical\NursingIntraop')
@section('doc_type', 'Registro Trans-operatorio')
@section('doc_folio', '#' . $study->id)
@section('doc_date', 'Fecha: ' . \Carbon\Carbon::parse($study->study_date)->format('d/m/Y'))
@section('extra_styles')
    @include('print.partials.form-styles')
@endsection
@section('content')
    @include('print.partials.patient-card', ['patient' => $study->patient, 'study' => $study, 'doctor' => $study->doctor])

    <h2 class="doc-title">Registro de Procedimiento Trans-operatorio</h2>
    <div class="doc-title-underline"></div>

    @php
        $sx = $study->surgery;
        $qx = $study->surgicalNote;
        $hora = fn ($v) => $v ? \Carbon\Carbon::parse($v)->format('H:i') : '';
        $box = fn ($on) => $on ? '☒' : '☐';
        $list = $records->isEmpty() ? collect([null]) : $records;
    @endphp

    @php
        // Equipo: lo asentado en la nota quirúrgica manda; si aún no hay nota, lo programado.
        $deNota = $qx && ($qx->assistant_surgeon_id || $qx->second_assistant_surgeon_id);
        $ayudantes = collect($deNota
            ? [$qx->assistantSurgeon?->name, $qx->secondAssistantSurgeon?->name]
            : [$sx?->assistantSurgeon?->name, $sx?->secondAssistantSurgeon?->name])->filter()->join(' · ');
    @endphp
    <table class="fm">
        <colgroup><col style="width:16%;"><col style="width:34%;"><col style="width:22%;"><col style="width:28%;"></colgroup>
        <tr><th>Fecha</th><td>{{ \Carbon\Carbon::parse($study->study_date)->format('d/m/Y') }}</td><th>Hora de ingreso a sala</th><td class="num">{{ $hora($sx?->entered_room_at) }}</td></tr>
        <tr><th>Médico</th><td>{{ $qx?->surgeonRef?->name ?? $sx?->surgeon?->name ?? $study->doctor?->name }}</td><th>Hora de salida de sala</th><td class="num">{{ $hora($sx?->exit_at) }}</td></tr>
        <tr><th>Ayudantes</th><td>{{ $ayudantes }}</td><th>Inicio anestesia</th><td class="num">{{ $hora($sx?->anesthesia_start) }}</td></tr>
        <tr><th>Anestesiólogo</th><td>{{ $qx?->anesthesiologistRef?->name ?? $sx?->anesthesiologist?->name }}</td><th>Término de anestesia</th><td class="num">{{ $hora($sx?->anesthesia_end) }}</td></tr>
        <tr><th>Circulante</th><td>{{ $qx?->circulante?->name ?? $sx?->circulante?->name }}</td><th>Inicio cirugía</th><td class="num">{{ $hora($sx?->incision_at) }}</td></tr>
        <tr><th>Instrumentista</th><td>{{ $qx?->instrumentista?->name ?? $sx?->instrumentista?->name }}</td><th>Término de cirugía</th><td class="num">{{ $hora($sx?->closure_at) }}</td></tr>
        <tr><th>Procedimiento</th><td>{{ $qx?->operacion_realizada ?: ($sx?->procedure_planned ?: $study->studyTypes->pluck('name')->join(', ')) }}</td><th>Tipo de anestesia</th><td>{{ $sx?->anesthesia_type }}</td></tr>
    </table>

    @foreach ($list as $rec)
        @php
            $io = is_array($rec?->intraop) ? $rec->intraop : [];
            $mc = is_array($io['material_count'] ?? null) ? $io['material_count'] : [];
            $rows = NursingIntraop::MATERIALS + array_intersect_key(NursingIntraop::LEGACY_MATERIALS, $mc);
        @endphp
        <div style="page-break-inside:avoid;">
        <div class="band">Cuenta de materiales y textiles @if ($rec) <span style="font-weight:400; text-transform:none;">· {{ $rec->created_at->format('d/m/Y H:i') }}</span>@endif</div>
        <table class="fm">
            <colgroup><col style="width:22%;"><col style="width:26%;"><col style="width:18%;"><col style="width:12%;"><col style="width:12%;"><col style="width:10%;"></colgroup>
            <tr><th>&nbsp;</th><th class="c">Inicio</th><th class="c">Intermedio</th><th class="c">Final</th><th class="c">Total</th><th class="c">Cuadra</th></tr>
            @foreach ($rows as $mk => $ml)
                @php $c = is_array($mc[$mk] ?? null) ? $mc[$mk] : []; @endphp
                <tr>
                    <th style="text-transform:uppercase;">{{ $mk === 'otras' && !empty($io['otras_label']) ? 'Otras: ' . $io['otras_label'] : $ml }}</th>
                    <td class="num">{{ $c['inicio'] ?? ($c['pre'] ?? '') }}</td>
                    <td class="num">{{ $c['intermedio'] ?? trim(($c['primera'] ?? '') . (isset($c['segunda']) && $c['segunda'] !== '' ? ' / ' . $c['segunda'] : '')) }}</td>
                    <td class="num">{{ $c['final'] ?? '' }}</td>
                    <td class="num"><strong>{{ $c['total'] ?? '' }}</strong></td>
                    <td class="c">{{ array_key_exists('ok', $c) && $c['ok'] !== null ? ($c['ok'] ? 'Sí' : 'NO') : '' }}</td>
                </tr>
            @endforeach
        </table>

        <div class="band">Medicamentos y soluciones administrados</div>
        <table class="fm">
            <colgroup><col style="width:16%;"><col style="width:30%;"><col style="width:12%;"><col style="width:10%;"><col style="width:32%;"></colgroup>
            <tr><th>Fecha y hora</th><th>Nombre del medicamento</th><th>Dosis</th><th>Vía</th><th>Nombre y firma de quien administra</th></tr>
            @forelse ($io['medications'] ?? [] as $m)
                <tr>
                    <td class="num">{{ $m['at'] ? \Carbon\Carbon::parse($m['at'])->format('d/m H:i') : '' }}</td>
                    <td>{{ $m['medicamento'] }}</td><td>{{ $m['dosis'] }}</td><td>{{ $m['via'] }}</td>
                    <td>{{ $m['administra'] }}</td>
                </tr>
            @empty
                @include('print.partials.blank-rows', ['cols' => 5, 'rows' => 4])
            @endforelse
        </table>

        @php $pa = is_array($io['pathology'] ?? null) ? $io['pathology'] : []; $inc = is_array($io['incidents'] ?? null) ? $io['incidents'] : []; @endphp
        <table class="fm" style="margin-top:6px;">
            <tr>
                <td class="chk" style="width:30%;"><span class="lbl">Muestras patológicas:</span> Sí {{ $box(($pa['v'] ?? '') === 'si') }} No {{ $box(($pa['v'] ?? '') === 'no') }}</td>
                <td><span class="lbl">Espécimen:</span> {{ $pa['especimen'] ?? '' }}</td>
            </tr>
            <tr><td colspan="2"><span class="lbl">Patólogo:</span> {{ $pa['patologo'] ?? '' }}</td></tr>
            <tr><td colspan="2"><span class="lbl">Médico tratante:</span> {{ ($pa['medico_tratante'] ?? '') ?: ($sx?->surgeon?->name ?? '') }}</td></tr>
        </table>

        <div class="band">Nota de enfermería</div>
        <table class="fm"><tr><td style="height:2.2cm;">
            @if (!empty($io['sterilization_validation']))<span class="lbl">Validación de esterilización:</span> {{ $io['sterilization_validation'] === 'positivo' ? 'Positivo' : 'Negativo' }}<br>@endif
            @if (array_filter($io['instrument_count'] ?? []))<span class="lbl">Conteo de instrumental:</span> {{ collect($io['instrument_count'])->filter()->map(fn ($v, $k) => ucfirst($k) . ' ' . $v)->implode(' · ') }}<br>@endif
            {!! nl2br(e($rec?->observations ?? '')) !!}
        </td></tr></table>

        <table class="fm" style="margin-top:6px;">
            <tr><td><span class="lbl">Servicio a transferir al paciente:</span> {{ $io['transfer_service'] ?? '' }}</td></tr>
            <tr><td class="chk"><span class="lbl">Incidentes y accidentes:</span> Sí {{ $box(($inc['v'] ?? '') === 'si' || (!empty($io['adverse_events']) && ($inc['v'] ?? '') === '')) }} No {{ $box(($inc['v'] ?? '') === 'no') }}</td></tr>
            <tr><td style="height:1cm;"><span class="lbl">Especifique:</span> {{ $inc['detail'] ?? '' }} {{ $io['adverse_events'] ?? '' }}</td></tr>
        </table>

        <div style="margin-top:26px; text-align:center;">
            <div class="sig-line"></div>
            <p style="font-weight:bold; color:#1b3556; margin:0; font-size:11px;">{{ $rec?->nurse?->name ?? 'Nombre y firma enfermería' }}</p>
        </div>
        </div>
    @endforeach
@endsection
