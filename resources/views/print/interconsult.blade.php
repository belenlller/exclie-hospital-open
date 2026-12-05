@extends('print.layout')
@section('doc_type', 'Interconsulta')
@section('doc_folio', $ic->folio)
@section('doc_date', 'Solicitada: ' . $ic->requested_at->format('d/m/Y H:i'))
@section('content')
    @include('print.partials.patient-card', ['patient' => $ic->patient, 'doctor' => null])

    <h2 class="doc-title">Solicitud de Interconsulta — {{ $ic->specialty }}</h2>
    <div class="doc-title-underline"></div>

    <table style="width:100%; border-collapse:collapse; font-size:11px; margin-bottom:12px;">
        <tr style="background:#f1f7f6;">
            <th style="padding:5px 8px; border:1px solid #d7deea; text-align:left;">Especialidad solicitada</th>
            <th style="padding:5px 8px; border:1px solid #d7deea; text-align:left; width:100px;">Prioridad</th>
            <th style="padding:5px 8px; border:1px solid #d7deea; text-align:left; width:110px;">Estado</th>
            <th style="padding:5px 8px; border:1px solid #d7deea; text-align:left; width:110px;">Episodio</th>
        </tr>
        <tr>
            <td style="padding:5px 8px; border:1px solid #d7deea;"><strong>{{ $ic->specialty }}</strong></td>
            <td style="padding:5px 8px; border:1px solid #d7deea;">
                @if ($ic->priority === 'urgente')
                    <strong style="color:#b42318;">URGENTE</strong>
                @else
                    {{ $ic->priority_label }}
                @endif
            </td>
            <td style="padding:5px 8px; border:1px solid #d7deea;">{{ $ic->status_label }}</td>
            <td style="padding:5px 8px; border:1px solid #d7deea;" class="tabular-nums">#{{ $ic->study_id }}</td>
        </tr>
    </table>

    <div style="margin-bottom:12px;">
        <span class="label">Motivo / pregunta clínica</span>
        <div class="section-body">{!! nl2br(e($ic->reason)) !!}</div>
    </div>

    @if ($ic->summary)
        <div style="margin-bottom:12px;">
            <span class="label">Resumen clínico</span>
            <div class="section-body">{!! nl2br(e($ic->summary)) !!}</div>
        </div>
    @endif

    @if ($ic->responseNote)
        <h2 class="doc-title" style="margin-top:18px;">Respuesta del Interconsultante</h2>
        <div class="doc-title-underline"></div>
        <div style="margin-bottom:12px;">
            <div class="section-body">{!! nl2br(e($ic->responseNote->content)) !!}</div>
        </div>
        <p style="font-size:9.5px; color:#8a93a3;">
            Respuesta sellada como nota de interconsulta del expediente (NOM-004-SSA3-2012) el
            {{ $ic->responded_at?->format('d/m/Y H:i') }}. Las correcciones se emiten como nueva
            versión de la nota, nunca editando la original.
        </p>
    @endif

    <table style="width:100%; margin-top:48px;">
        <tr>
            <td style="width:50%; text-align:center;">
                <div style="border-top:1px solid #333; margin:0 30px; padding-top:4px; font-size:10px;">
                    {{ $ic->requestedBy?->name ?? 'Médico solicitante' }}<br>Solicitó
                </div>
            </td>
            <td style="width:50%; text-align:center;">
                <div style="border-top:1px solid #333; margin:0 30px; padding-top:4px; font-size:10px;">
                    {{ $ic->assignedTo?->name ?? 'Médico interconsultante' }}<br>{{ $ic->responseNote ? 'Respondió' : 'Recibió' }}
                </div>
            </td>
        </tr>
    </table>
@endsection
