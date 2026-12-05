@extends('print.layout')
@section('doc_type', 'Solicitud de Transfusión')
@section('doc_folio', 'TRF-' . $req->id)
@section('doc_date', 'Fecha: ' . $req->created_at->format('d/m/Y'))
@section('content')
    @include('print.partials.patient-card', ['patient' => $req->patient, 'doctor' => null])

    <h2 class="doc-title">Solicitud de Transfusión de Hemocomponentes</h2>
    <div class="doc-title-underline"></div>

    <table style="width:100%; border-collapse:collapse; font-size:11px; margin-bottom:12px;">
        <tr style="background:#f1f7f6;">
            <th style="padding:5px 8px; border:1px solid #d7deea; text-align:left;">Hemocomponente</th>
            <th style="padding:5px 8px; border:1px solid #d7deea; text-align:center; width:90px;">Grupo y Rh</th>
            <th style="padding:5px 8px; border:1px solid #d7deea; text-align:center; width:80px;">Unidades</th>
            <th style="padding:5px 8px; border:1px solid #d7deea; text-align:left; width:130px;">Urgencia</th>
            <th style="padding:5px 8px; border:1px solid #d7deea; text-align:left; width:110px;">Estado</th>
        </tr>
        <tr>
            <td style="padding:5px 8px; border:1px solid #d7deea;"><strong>{{ $req->component_label }}</strong></td>
            <td style="padding:5px 8px; border:1px solid #d7deea; text-align:center;"><strong>{{ $req->blood_type }}</strong></td>
            <td style="padding:5px 8px; border:1px solid #d7deea; text-align:center;" class="tabular-nums">{{ $req->units_requested }}</td>
            <td style="padding:5px 8px; border:1px solid #d7deea;">{{ $req->urgency_label }}</td>
            <td style="padding:5px 8px; border:1px solid #d7deea;">{{ $req->status_label }}</td>
        </tr>
    </table>

    <div style="margin-bottom:12px;">
        <span class="label">Indicación clínica</span>
        <div class="section-body">{!! nl2br(e($req->reason)) !!}</div>
    </div>

    @if ($req->units->isNotEmpty())
        <table style="width:100%; border-collapse:collapse; font-size:11px; margin-bottom:12px;">
            <tr style="background:#f1f7f6;">
                <th style="padding:5px 8px; border:1px solid #d7deea; text-align:left;">Unidad asignada</th>
                <th style="padding:5px 8px; border:1px solid #d7deea; text-align:left;">Folio de donación</th>
            </tr>
            @foreach ($req->units as $u)
                <tr>
                    <td style="padding:5px 8px; border:1px solid #d7deea;">#{{ $u->id }} — {{ \App\Models\BloodUnit::COMPONENTS[$u->component] ?? $u->component }} {{ $u->blood_type }}</td>
                    <td style="padding:5px 8px; border:1px solid #d7deea;" class="tabular-nums">{{ $u->donor_code ?: '—' }}</td>
                </tr>
            @endforeach
        </table>
    @endif

    @if ($req->notes)
        <div style="margin-bottom:10px;"><span class="label">Notas</span>
            <div class="section-body">{!! nl2br(e($req->notes)) !!}</div></div>
    @endif

    <p style="font-size:9.5px; color:#8a93a3;">
        Verificar identidad del paciente y compatibilidad ABO/Rh a pie de cama antes de iniciar la
        transfusión (NOM-253-SSA1-2012).
    </p>

    <table style="width:100%; margin-top:48px;">
        <tr>
            <td style="width:50%; text-align:center;">
                <div class="sig-line"></div>
                <p style="font-weight:bold; color:#1b3556; margin:0; font-size:12px;">{{ $req->requestedBy?->name ?? 'Médico solicitante' }}</p>
                <p style="font-size:9.5px; color:#5b6472; margin:1px 0 0;">Médico solicitante</p>
            </td>
            <td style="width:50%; text-align:center;">
                <div class="sig-line"></div>
                <p style="font-weight:bold; color:#1b3556; margin:0; font-size:12px;">Banco de Sangre</p>
                <p style="font-size:9.5px; color:#5b6472; margin:1px 0 0;">Responsable del servicio transfusional</p>
            </td>
        </tr>
    </table>
@endsection
