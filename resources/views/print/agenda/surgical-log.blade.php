@extends('print.layout')
@section('doc_type', 'Bitácora de Quirófano')
@section('doc_folio', $surgeries->count() . ' cirugías')
@section('doc_date', $start->format('d/m/Y') . ' — ' . $end->format('d/m/Y'))
@section('content')
    <h2 class="doc-title">Libro / Bitácora de Quirófano</h2>
    <div class="doc-title-underline"></div>
    <p style="font-size:10px; color:#5b6472; margin:0 0 10px;">
        Registro cronológico de intervenciones del {{ $start->format('d/m/Y') }} al {{ $end->format('d/m/Y') }}
        (NOM-004-SSA3 / verificación sanitaria). Tiempos transoperatorios en formato 24 h.
    </p>

    @php
        $statusLabels = [
            'por_confirmar' => 'Por confirmar', 'confirmada' => 'Confirmada', 'en_sala' => 'En sala',
            'finalizada' => 'Finalizada', 'cancelada' => 'Cancelada', 'reprogramada' => 'Reprogramada',
        ];
        $hm = fn ($d) => $d ? \Carbon\Carbon::parse($d)->format('H:i') : '—';
    @endphp
    <table style="width:100%; border-collapse:collapse; font-size:9.5px;">
        <thead>
            <tr style="background:#f1f7f6;">
                <th style="padding:4px 6px; border:1px solid #d7deea; text-align:left;">Fecha</th>
                <th style="padding:4px 6px; border:1px solid #d7deea; text-align:left;">Folio</th>
                <th style="padding:4px 6px; border:1px solid #d7deea; text-align:left;">Paciente</th>
                <th style="padding:4px 6px; border:1px solid #d7deea; text-align:left;">Procedimiento</th>
                <th style="padding:4px 6px; border:1px solid #d7deea; text-align:left;">Sala</th>
                <th style="padding:4px 6px; border:1px solid #d7deea; text-align:left;">Cirujano</th>
                <th style="padding:4px 6px; border:1px solid #d7deea; text-align:left;">Anestesiólogo</th>
                <th style="padding:4px 6px; border:1px solid #d7deea; text-align:left;">Enfermería (I / C)</th>
                <th style="padding:4px 6px; border:1px solid #d7deea; text-align:left;">Entrada</th>
                <th style="padding:4px 6px; border:1px solid #d7deea; text-align:left;">Incisión</th>
                <th style="padding:4px 6px; border:1px solid #d7deea; text-align:left;">Cierre</th>
                <th style="padding:4px 6px; border:1px solid #d7deea; text-align:left;">Salida</th>
                <th style="padding:4px 6px; border:1px solid #d7deea; text-align:left;">Estado</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($surgeries as $s)
                <tr>
                    <td style="padding:3px 6px; border:1px solid #d7deea; white-space:nowrap;">{{ optional($s->scheduled_start)->format('d/m/Y') }}</td>
                    <td style="padding:3px 6px; border:1px solid #d7deea;">#{{ $s->study_id ?? $s->id }}</td>
                    <td style="padding:3px 6px; border:1px solid #d7deea;">{{ $s->patient?->full_name ?? trim(($s->patient?->first_name ?? '') . ' ' . ($s->patient?->paternal_last_name ?? '')) ?: '—' }}</td>
                    <td style="padding:3px 6px; border:1px solid #d7deea;">{{ $s->procedure_planned ?: '—' }}</td>
                    <td style="padding:3px 6px; border:1px solid #d7deea;">{{ $s->operatingRoom?->name ?? '—' }}</td>
                    <td style="padding:3px 6px; border:1px solid #d7deea;">{{ $s->surgeon?->name ?? '—' }}</td>
                    <td style="padding:3px 6px; border:1px solid #d7deea;">{{ $s->anesthesiologist?->name ?? '—' }}</td>
                    <td style="padding:3px 6px; border:1px solid #d7deea;">{{ $s->instrumentista?->name ?? '—' }} / {{ $s->circulante?->name ?? '—' }}</td>
                    <td style="padding:3px 6px; border:1px solid #d7deea;" class="tabular-nums">{{ $hm($s->entered_room_at) }}</td>
                    <td style="padding:3px 6px; border:1px solid #d7deea;" class="tabular-nums">{{ $hm($s->incision_at) }}</td>
                    <td style="padding:3px 6px; border:1px solid #d7deea;" class="tabular-nums">{{ $hm($s->closure_at) }}</td>
                    <td style="padding:3px 6px; border:1px solid #d7deea;" class="tabular-nums">{{ $hm($s->exit_at) }}</td>
                    <td style="padding:3px 6px; border:1px solid #d7deea;">{{ $statusLabels[$s->status] ?? ucfirst((string) $s->status) }}</td>
                </tr>
            @endforeach
            @if (! $surgeries->count())
                <tr><td colspan="13" style="padding:10px; border:1px solid #d7deea; text-align:center; color:#8a93a3;">Sin cirugías en el rango.</td></tr>
            @endif
        </tbody>
    </table>

    <table style="width:100%; margin-top:56px; font-size:11px;">
        <tr>
            <td style="width:50%; text-align:center; padding:0 14px;">
                <div class="sig-line"></div>
                <p style="font-weight:bold; color:#1b3556; margin:0;">Jefatura de Quirófano / Enfermería</p>
            </td>
            <td style="width:50%; text-align:center; padding:0 14px;">
                <div class="sig-line"></div>
                <p style="font-weight:bold; color:#1b3556; margin:0;">Dirección Médica</p>
            </td>
        </tr>
    </table>
@endsection
