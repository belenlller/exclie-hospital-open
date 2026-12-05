@extends('print.layout')
@section('doc_type', 'Resultados de Laboratorio')
@section('doc_folio', 'RES-' . $study->id)
@section('doc_date', 'Fecha: ' . now()->format('d/m/Y'))
@section('content')
    @include('print.partials.patient-card', ['patient' => $study->patient, 'doctor' => $study->doctor])

    <h2 class="doc-title">Reporte de Resultados de Laboratorio</h2>
    <div class="doc-title-underline"></div>

    <p style="font-size:10.5px; color:#5b6472; margin:0 0 10px;">
        Estudios: {{ $study->studyTypes->pluck('name')->join(', ') }}.
        Valores de referencia según sexo y edad del paciente al momento de la toma.
    </p>

    <table style="width:100%; border-collapse:collapse; font-size:11px; margin-bottom:14px;">
        <tr style="background:#f1f7f6;">
            <th style="padding:5px 8px; border:1px solid #d7deea; text-align:left;">Analito</th>
            <th style="padding:5px 8px; border:1px solid #d7deea; text-align:right; width:90px;">Resultado</th>
            <th style="padding:5px 8px; border:1px solid #d7deea; text-align:left; width:75px;">Unidad</th>
            <th style="padding:5px 8px; border:1px solid #d7deea; text-align:center; width:110px;">Referencia</th>
            <th style="padding:5px 8px; border:1px solid #d7deea; text-align:center; width:70px;">Bandera</th>
        </tr>
        @foreach ($rows as $row)
            <tr>
                <td style="padding:5px 8px; border:1px solid #d7deea;">
                    {{ $row['name'] }}
                    @if ($row['loinc'])<span style="color:#8a93a3; font-size:9px;"> · LOINC {{ $row['loinc'] }}</span>@endif
                </td>
                <td style="padding:5px 8px; border:1px solid #d7deea; text-align:right;" class="tabular-nums">
                    <strong>{{ $row['value'] }}</strong>
                </td>
                <td style="padding:5px 8px; border:1px solid #d7deea;">{{ $row['unit'] ?: '—' }}</td>
                <td style="padding:5px 8px; border:1px solid #d7deea; text-align:center;" class="tabular-nums">{{ $row['reference'] }}</td>
                <td style="padding:5px 8px; border:1px solid #d7deea; text-align:center; font-weight:bold; color:{{ $row['out_of_range'] ? '#b45309' : '#0f766e' }};">
                    {{ $row['flag_label'] }}{{ $row['flag_symbol'] ? ' ('.$row['flag_symbol'].')' : '' }}
                </td>
            </tr>
        @endforeach
    </table>

    <p style="font-size:9.5px; color:#8a93a3;">
        L = por debajo de referencia · H = por encima de referencia. Los resultados se versionan de
        forma inmutable (NOM-004); este reporte muestra la versión vigente de cada analito.
    </p>

    <div style="margin-top:52px; text-align:center;">
        <div class="sig-line"></div>
        <p style="font-weight:bold; color:#1b3556; margin:0; font-size:12px;">Químico responsable del laboratorio</p>
        <p style="font-size:9.5px; color:#5b6472; margin:1px 0 0;">Laboratorio Clínico</p>
    </div>
@endsection
