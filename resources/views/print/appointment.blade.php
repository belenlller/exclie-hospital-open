@extends('print.layout')
@section('doc_type', 'Comprobante de Cita')
@section('doc_folio', $appointment->folio)
@section('doc_date', 'Emitido: ' . now()->format('d/m/Y H:i'))
@section('content')
    @include('print.partials.patient-card', ['patient' => $appointment->patient, 'doctor' => null])

    <h2 class="doc-title">Cita de Consulta Externa</h2>
    <div class="doc-title-underline"></div>

    <table style="width:100%; border-collapse:collapse; font-size:11px; margin-bottom:12px;">
        <tr style="background:#f1f7f6;">
            <th style="padding:5px 8px; border:1px solid #d7deea; text-align:left; width:150px;">Fecha y hora</th>
            <th style="padding:5px 8px; border:1px solid #d7deea; text-align:left;">Consultorio</th>
            <th style="padding:5px 8px; border:1px solid #d7deea; text-align:left;">Tipo de cita</th>
            <th style="padding:5px 8px; border:1px solid #d7deea; text-align:left;">Médico</th>
        </tr>
        <tr>
            <td style="padding:5px 8px; border:1px solid #d7deea;"><strong>{{ $appointment->scheduled_at->format('d/m/Y H:i') }}</strong></td>
            <td style="padding:5px 8px; border:1px solid #d7deea;">
                {{ $appointment->consultingRoom?->name }}
                @if ($appointment->consultingRoom?->specialty)
                    <br><span style="color:#8a93a3;">{{ $appointment->consultingRoom->specialty }}</span>
                @endif
            </td>
            <td style="padding:5px 8px; border:1px solid #d7deea;">{{ $appointment->appointmentType?->name }}</td>
            <td style="padding:5px 8px; border:1px solid #d7deea;">{{ $appointment->attending?->name ?? 'Por asignar' }}</td>
        </tr>
    </table>

    @if ($appointment->payer)
        <div style="margin-bottom:10px;"><span class="label">Convenio / dependencia</span>
            <div class="section-body">{{ $appointment->payer->name }}</div></div>
    @endif

    @if ($appointment->reason)
        <div style="margin-bottom:10px;"><span class="label">Motivo de consulta</span>
            <div class="section-body">{{ $appointment->reason }}</div></div>
    @endif

    @if ($appointment->observations)
        <div style="margin-bottom:10px;"><span class="label">Observaciones</span>
            <div class="section-body">{{ $appointment->observations }}</div></div>
    @endif

    <p style="font-size:9.5px; color:#8a93a3;">
        Presentarse 15 minutos antes con identificación oficial. Si no puede asistir, llame para
        reagendar su cita.
    </p>
@endsection
