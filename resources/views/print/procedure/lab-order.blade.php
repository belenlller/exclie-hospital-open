@extends('print.layout')
@section('doc_type', 'Solicitud de Estudios')
@section('doc_folio', 'LAB-' . $order->id)
@section('doc_date', 'Fecha: ' . $order->created_at->format('d/m/Y'))
@section('content')
    @include('print.partials.patient-card', ['patient' => $study->patient, 'study' => $study, 'doctor' => $study->doctor])

    <h2 class="doc-title">Solicitud de Estudios de Laboratorio y Gabinete</h2>
    <div class="doc-title-underline"></div>

    <p style="font-size:10.5px; color:#5b6472; margin:0 0 10px;">
        Estudios preoperatorios para: {{ $study->surgery?->procedure_planned ?: ($study->studyTypes->pluck('name')->join(', ') ?: 'procedimiento quirúrgico') }}.
        Presentar los resultados en admisión antes de la fecha de la cirugía.
    </p>

    <table style="width:100%; border-collapse:collapse; font-size:11px; margin-bottom:14px;">
        <tr style="background:#f1f7f6;">
            <th style="padding:5px 8px; border:1px solid #d7deea; text-align:left;">Estudio solicitado</th>
            <th style="padding:5px 8px; border:1px solid #d7deea; text-align:left; width:110px;">Código LOINC</th>
            <th style="padding:5px 8px; border:1px solid #d7deea; text-align:left; width:110px;">Estatus</th>
        </tr>
        @foreach ($order->items as $item)
            <tr>
                <td style="padding:5px 8px; border:1px solid #d7deea;">{{ $item->test_name }}</td>
                <td style="padding:5px 8px; border:1px solid #d7deea;" class="tabular-nums">{{ $item->loinc ?: '—' }}</td>
                <td style="padding:5px 8px; border:1px solid #d7deea;">{{ $item->status === 'cargado' ? 'Resultado cargado' : 'Pendiente' }}</td>
            </tr>
        @endforeach
    </table>

    @if ($order->notes)
        <div style="margin-bottom:10px;"><span class="label">Indicaciones</span>
            <div class="section-body">{!! nl2br(e($order->notes)) !!}</div></div>
    @endif

    <div style="margin-top:52px; text-align:center;">
        <div class="sig-line"></div>
        <p style="font-weight:bold; color:#1b3556; margin:0; font-size:12px;">
            {{ $study->surgery?->surgeon?->name ?? $study->doctor?->name ?? $order->orderer?->name ?? 'Médico solicitante' }}
        </p>
        <p style="font-size:9.5px; color:#5b6472; margin:1px 0 0;">Médico solicitante</p>
    </div>
@endsection
