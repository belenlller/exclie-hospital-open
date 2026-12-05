@extends('print.layout')
@section('doc_type', 'Solicitud de Procedimiento')
@section('doc_folio', '#' . $study->id)
@section('doc_date', 'Fecha: ' . \Carbon\Carbon::parse($study->study_date)->format('d/m/Y'))
@section('content')
    @include('print.partials.patient-card', ['patient' => $study->patient, 'study' => $study, 'doctor' => $study->doctor])

    <h2 class="doc-title">Solicitud / Orden de Procedimiento</h2>
    <div class="doc-title-underline"></div>

    <table style="width:100%; border-collapse:collapse; font-size:11px; margin-bottom:14px;">
        <tr>
            <td style="padding:5px 8px; border:1px solid #d7deea; width:25%;"><span class="label">Unidad</span><br>{{ $study->branch->name ?? '—' }}</td>
            <td style="padding:5px 8px; border:1px solid #d7deea; width:25%;"><span class="label">Convenio / aseguradora</span><br>{{ $study->payer->name ?? '—' }}</td>
            <td style="padding:5px 8px; border:1px solid #d7deea; width:25%;"><span class="label">Fecha de registro</span><br>{{ \Carbon\Carbon::parse($study->study_date)->format('d/m/Y H:i') }}</td>
            <td style="padding:5px 8px; border:1px solid #d7deea; width:25%;"><span class="label">Médico que envía</span><br>{{ $study->doctor->name ?? 'A quien corresponda' }}</td>
        </tr>
    </table>

    <span class="label">Procedimiento(s) solicitado(s)</span>
    <table class="grid" style="font-size:11px; margin-top:4px;">
        <tr style="background:#f1f7f6;">
            <th style="text-align:left;">Procedimiento / servicio</th>
            <th style="text-align:left; width:30%;">Modalidad / departamento</th>
        </tr>
        @forelse ($study->studyTypes as $t)
            <tr>
                <td>{{ $t->name }}</td>
                <td>{{ $t->modality->name ?? '—' }}</td>
            </tr>
        @empty
            <tr><td colspan="2" style="text-align:center; color:#8a93a3;">Sin procedimientos registrados.</td></tr>
        @endforelse
    </table>

    @if ($study->notes)
        <div style="margin-top:12px;">
            <span class="label">Indicaciones / notas clínicas</span>
            <div class="section-body" style="font-size:11px;">{{ $study->notes }}</div>
        </div>
    @endif

    @if ($study->placeholder_reason)
        <div style="margin-top:8px;">
            <span class="label">Causa / a quién corresponde</span>
            <div class="section-body" style="font-size:11px;">{{ $study->placeholder_reason }}</div>
        </div>
    @endif

    <table style="width:100%; margin-top:44px;"><tr>
        <td style="text-align:center;"><div class="sig-line" style="margin-bottom:6px;"></div><span style="font-size:11px; color:#1b3556;">Médico solicitante</span></td>
        <td style="text-align:center;"><div class="sig-line" style="margin-bottom:6px;"></div><span style="font-size:11px; color:#1b3556;">Recepción</span></td>
    </tr></table>
@endsection
