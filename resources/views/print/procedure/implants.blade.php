@extends('print.layout')
@section('doc_type', 'Implantes / Trazabilidad')
@section('doc_folio', '#' . $study->id)
@section('doc_date', 'Fecha: ' . \Carbon\Carbon::parse($study->study_date)->format('d/m/Y'))
@section('content')
    @include('print.partials.patient-card', ['patient' => $study->patient, 'study' => $study, 'doctor' => $study->doctor])

    <h2 class="doc-title">Hoja de Trazabilidad de Implantes / Prótesis</h2>
    <div class="doc-title-underline"></div>

    @php $lat = ['izquierdo' => 'Izquierdo', 'derecho' => 'Derecho', 'bilateral' => 'Bilateral', 'na' => 'N/A']; @endphp
    <table class="grid" style="font-size:10.5px;">
        <tr style="background:#f1f7f6;">
            <th style="text-align:left;">Implante / Prótesis</th>
            <th style="text-align:left;">Marca</th>
            <th style="text-align:left;">Modelo</th>
            <th style="text-align:left;">No. de serie</th>
            <th style="text-align:left;">Lote</th>
            <th style="text-align:center;">Caducidad</th>
            <th style="text-align:center;">Lat.</th>
            <th style="text-align:center;">Cant.</th>
        </tr>
        @foreach ($records as $i)
            <tr>
                <td>{{ $i->description }}</td>
                <td>{{ $i->brand ?? '—' }}</td>
                <td>{{ $i->model ?? '—' }}</td>
                <td class="tabular-nums">{{ $i->serial_number ?? '—' }}</td>
                <td class="tabular-nums">{{ $i->lot_number ?? '—' }}</td>
                <td style="text-align:center;" class="tabular-nums">{{ optional($i->expiry_date)->format('m/Y') ?? '—' }}</td>
                <td style="text-align:center;">{{ $lat[$i->laterality] ?? '—' }}</td>
                <td style="text-align:center;">{{ $i->quantity }}</td>
            </tr>
            @if ($i->notes)
                <tr><td colspan="8" style="font-size:9px; color:#5b6472;">Nota: {{ $i->notes }}</td></tr>
            @endif
        @endforeach
        @if ($isBlank ?? false)
            @include('print.partials.blank-rows', ['cols' => 8, 'rows' => 8])
        @endif
    </table>
    <p style="font-size:9px; color:#8a93a3; margin-top:8px;">Registro de tecnovigilancia (COFEPRIS). Conserve la etiqueta/calcomanía del dispositivo en el expediente físico cuando aplique.</p>

    <table style="width:100%; margin-top:46px;"><tr>
        <td style="text-align:center;"><div class="sig-line" style="margin-bottom:6px;"></div><span style="font-size:11px; color:#1b3556;">Cirujano responsable</span></td>
        <td style="text-align:center;"><div class="sig-line" style="margin-bottom:6px;"></div><span style="font-size:11px; color:#1b3556;">Enfermería (registró)</span></td>
    </tr></table>
@endsection
