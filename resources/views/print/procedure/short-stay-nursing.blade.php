{{--
    REGISTRO DE ENFERMERÍA EN CORTA ESTANCIA + TIME-OUT — formato de la clínica (p. 18).
    Datos de `nursing_records.short_stay` (NursingShortStay). El time-out de aquí es el de
    procedimientos invasivos que valida enfermería; la Lista de Cirugía Segura de la OMS tiene
    su propio impreso (cirugia-segura).
--}}
@extends('print.layout')
@use('App\Support\Clinical\NursingShortStay', 'SS')
@section('doc_type', 'Enfermería en Corta Estancia')
@section('doc_folio', '#' . $study->id)
@section('doc_date', 'Fecha: ' . \Carbon\Carbon::parse($study->study_date)->format('d/m/Y'))
@section('extra_styles')
    @include('print.partials.form-styles')
@endsection
@section('content')
    @include('print.partials.patient-card', ['patient' => $study->patient, 'study' => $study, 'doctor' => $study->doctor])

    <h2 class="doc-title">Registro de Enfermería en Corta Estancia</h2>
    <div class="doc-title-underline"></div>

    @php
        $box = fn ($on) => $on ? '☒' : '☐';
        $alergias = $study->patient->allergies;
        $list = $records->isEmpty() ? collect([null]) : $records;
    @endphp

    <table class="fm">
        <tr>
            <td style="width:50%;"><span class="lbl">Fecha de ingreso:</span>
                {{ $study->admissionRecord?->admitted_at?->format('d/m/Y H:i') ?? \Carbon\Carbon::parse($study->study_date)->format('d/m/Y') }}</td>
            <td><span class="lbl">Servicio:</span> {{ $study->admissionRecord?->service ?: $study->studyTypes->pluck('name')->join(', ') }}</td>
        </tr>
        <tr><td colspan="2"><span class="lbl">Diagnóstico:</span> {{ $diagnoses->pluck('cie_title')->join(', ') }}</td></tr>
        <tr><td colspan="2"><span class="lbl">Alergias:</span> <strong>{{ $alergias->count() ? $alergias->pluck('substance')->join(', ') : 'Negadas / sin registro' }}</strong></td></tr>
    </table>

    @foreach ($list as $rec)
        @php
            $s = is_array($rec?->short_stay) ? $rec->short_stay : [];
            $a = $s['antecedentes'] ?? [];
            $cx = $a['cirugias_previas'] ?? [];
            $prep = $s['preparacion_previa'] ?? [];
            $doc = $s['documento_valida'] ?? [];
        @endphp
        <div style="page-break-inside:avoid;">
        <div class="band">Antecedentes @if ($rec)<span style="font-weight:400; text-transform:none;">· {{ $rec->created_at->format('d/m/Y H:i') }}</span>@endif</div>
        <table class="fm">
            <tr><td class="chk" colspan="2">
                <span class="lbl">Patológicos personales:</span>
                @foreach (['hipertension', 'diabetes', 'enfermedad_renal', 'otra'] as $k) {{ SS::ANTECEDENTS[$k] }} {{ $box(!empty($a[$k])) }} &nbsp; @endforeach
                <br><span class="lbl">Especifique:</span> {{ $a['especifique'] ?? '' }}
            </td></tr>
            <tr><td class="chk" colspan="2">
                Tabaquismo {{ $box(!empty($a['tabaquismo'])) }} &nbsp; Alcoholismo {{ $box(!empty($a['alcoholismo'])) }}
                &nbsp; <span class="lbl">Dependencia a drogas o medicamentos:</span> {{ $a['drogas'] ?? '' }}
            </td></tr>
            <tr><td class="chk" colspan="2"><span class="lbl">Cirugías previas:</span> No {{ $box(($cx['v'] ?? '') === 'no') }} Sí {{ $box(($cx['v'] ?? '') === 'si') }} ¿Cuáles? {{ $cx['detail'] ?? '' }}</td></tr>
            <tr>
                <td style="width:50%;"><span class="lbl">Peso:</span> {{ $s['peso'] ?? '' }} &nbsp; <span class="lbl">Talla:</span> {{ $s['talla'] ?? '' }}</td>
                <td><span class="lbl">Barreras para la atención:</span> {{ $s['barreras'] ?? '' }}</td>
            </tr>
            <tr><td colspan="2"><span class="lbl">Ayuno (horas):</span> {{ $s['ayuno_horas'] ?? '' }} &nbsp; <span class="lbl">Hora de última comida:</span> {{ $s['ultima_comida'] ?? '' }}</td></tr>
            <tr><td colspan="2"><span class="lbl">Medicamentos que esté tomando actualmente:</span> {{ $s['medicamentos_actuales'] ?? '' }}</td></tr>
            <tr><td class="chk" colspan="2"><span class="lbl">Riesgo de caída:</span>
                @foreach (SS::FALL_RISK as $k => $l) {{ $l }} {{ $box(($s['riesgo_caida'] ?? '') === $k) }} &nbsp; @endforeach</td></tr>
            <tr><td class="chk" colspan="2"><span class="lbl">Prótesis dentales:</span> Sí {{ $box(($s['protesis_dental'] ?? '') === 'si') }} No {{ $box(($s['protesis_dental'] ?? '') === 'no') }}</td></tr>
            <tr><td class="chk" colspan="2"><span class="lbl">¿Se realizó la preparación previa al estudio?</span>
                Sí {{ $box(($prep['v'] ?? '') === 'si') }} No {{ $box(($prep['v'] ?? '') === 'no') }} ¿Cuál? {{ $prep['detail'] ?? '' }}</td></tr>
            <tr><td colspan="2"><span class="lbl">Problemas para deglución:</span> {{ $s['deglucion'] ?? '' }}</td></tr>
        </table>

        <div class="band">Signos vitales</div>
        <table class="fm">
            <tr><th>&nbsp;</th>@foreach (SS::PHASE_VITALS as $vl)<th class="c">{{ $vl }}</th>@endforeach</tr>
            @foreach (SS::PHASES as $pk => $pl)
                <tr><th>{{ $pl }}</th>@foreach (array_keys(SS::PHASE_VITALS) as $vk)<td class="num">{{ $s['vitals_phases'][$pk][$vk] ?? '' }}</td>@endforeach</tr>
            @endforeach
        </table>

        <div class="band">Lista de verificación de seguridad en procedimientos invasivos — time-out</div>
        <table class="fm">
            @foreach (SS::TIMEOUT as $tk => $tl)
                @php $t = $s['timeout'][$tk] ?? ''; @endphp
                <tr><td style="width:60%;">{{ $tl }}</td><td class="c chk">Sí {{ $box($t === 'si') }}</td><td class="c chk">No {{ $box($t === 'no') }}</td></tr>
            @endforeach
            <tr><td colspan="3" class="chk"><span class="lbl">Documento contra el que se valida:</span>
                Consentimiento informado {{ $box(!empty($doc['consentimiento'])) }} &nbsp; Otro {{ $box(!empty($doc['otro'])) }} ¿Cuál? {{ $doc['cual'] ?? '' }}</td></tr>
        </table>

        <div style="margin-top:24px; text-align:center;">
            <div class="sig-line"></div>
            <p style="font-weight:bold; color:#1b3556; margin:0; font-size:11px;">{{ $rec?->nurse?->name ?? 'Enfermería responsable' }}</p>
            <p style="font-size:9px; color:#8a93a3; margin:2px 0 0;">Nombre y firma</p>
        </div>
        </div>
    @endforeach
@endsection
