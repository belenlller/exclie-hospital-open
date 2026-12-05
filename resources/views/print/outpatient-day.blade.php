@extends('print.layout')
@section('doc_type', 'Consulta Externa')
@section('doc_folio', 'Agenda del día')
@section('doc_date', 'Día: ' . $date->format('d/m/Y') . ' · Corte: ' . $printedAt->format('H:i'))
@section('content')
    <h2 class="doc-title">Consulta Externa — Agenda del Día</h2>
    <div class="doc-title-underline"></div>

    <table style="width:100%; border-collapse:collapse; font-size:10.5px; margin-bottom:12px;">
        <tr style="background:#f1f7f6;">
            <th style="padding:5px 8px; border:1px solid #d7deea; text-align:left; width:52px;">Hora</th>
            <th style="padding:5px 8px; border:1px solid #d7deea; text-align:left;">Consultorio</th>
            <th style="padding:5px 8px; border:1px solid #d7deea; text-align:left;">Paciente</th>
            <th style="padding:5px 8px; border:1px solid #d7deea; text-align:left;">Tipo</th>
            <th style="padding:5px 8px; border:1px solid #d7deea; text-align:left;">Médico</th>
            <th style="padding:5px 8px; border:1px solid #d7deea; text-align:left; width:80px;">Estado</th>
            <th style="padding:5px 8px; border:1px solid #d7deea; text-align:center; width:58px;">Llegada</th>
            <th style="padding:5px 8px; border:1px solid #d7deea; text-align:center; width:52px;">Espera</th>
        </tr>
        @forelse ($appointments as $a)
            <tr>
                <td style="padding:4px 8px; border:1px solid #d7deea;" class="tabular-nums"><strong>{{ $a['scheduled_at'] }}</strong></td>
                <td style="padding:4px 8px; border:1px solid #d7deea;">{{ $a['room'] }}</td>
                <td style="padding:4px 8px; border:1px solid #d7deea;">{{ $a['patient_name'] }}</td>
                <td style="padding:4px 8px; border:1px solid #d7deea;">{{ $a['type'] }}</td>
                <td style="padding:4px 8px; border:1px solid #d7deea;">{{ $a['doctor'] ?? '—' }}</td>
                <td style="padding:4px 8px; border:1px solid #d7deea;">{{ $a['status_label'] }}</td>
                <td style="padding:4px 8px; border:1px solid #d7deea; text-align:center;" class="tabular-nums">{{ $a['arrived_at'] ?? '—' }}</td>
                <td style="padding:4px 8px; border:1px solid #d7deea; text-align:center;" class="tabular-nums">{{ $a['wait_minutes'] !== null ? $a['wait_minutes'] . ' min' : '—' }}</td>
            </tr>
        @empty
            <tr>
                <td colspan="8" style="padding:8px; border:1px solid #d7deea; text-align:center; color:#8a93a3;">
                    Sin citas para este día.
                </td>
            </tr>
        @endforelse
    </table>

    <p style="font-size:9.5px; color:#8a93a3;">
        El tiempo de espera se deriva de la hora de llegada al inicio de la consulta. Citas
        atendidas generan episodio en el expediente (NOM-004).
    </p>
@endsection
