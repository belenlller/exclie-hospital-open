@extends('print.layout')
@section('doc_type', 'Terapias de Rehabilitación')
@section('doc_folio', '#' . $study->id)
@section('doc_date', 'Fecha: ' . \Carbon\Carbon::parse($study->study_date)->format('d/m/Y'))
@section('content')
    {{-- El membrete lo pone `print.layout` por CONFIGURACIÓN (emisor/letterhead), no aquí:
         la marca de la clínica no se quema en la vista (lección de un clon hermano). --}}
    @include('print.partials.patient-card', ['patient' => $study->patient, 'study' => $study, 'doctor' => $study->doctor])

    <h2 class="doc-title">Hoja de Sesiones de Terapia de Rehabilitación</h2>
    <div class="doc-title-underline"></div>

    <table class="grid" style="font-size:11px;">
        <tr style="background:#f1f7f6;">
            <th style="text-align:center; width:40px;">Sesión</th>
            <th style="text-align:left;">Fecha</th>
            <th style="text-align:center;">Hora</th>
            <th style="text-align:left;">Tipo de terapia</th>
            <th style="text-align:center;">Asistió</th>
            <th style="text-align:left;">Terapeuta</th>
            <th style="text-align:left;">Notas de la sesión</th>
        </tr>
        @forelse ($records as $s)
            <tr>
                <td style="text-align:center;" class="tabular-nums">{{ $s->session_number }}</td>
                {{-- Fecha y hora formateadas en el SERVIDOR (Carbon del cast), no en la plantilla. --}}
                <td class="tabular-nums">{{ $s->scheduled_at?->format('d/m/Y') }}</td>
                <td style="text-align:center;" class="tabular-nums">{{ $s->scheduled_at?->format('H:i') }}</td>
                <td>{{ $s->therapyType->name ?? '—' }}</td>
                <td style="text-align:center;">{{ $s->attended_at ? 'Sí' : 'No' }}</td>
                <td>{{ $s->therapist->name ?? '—' }}</td>
                <td>{{ $s->notes ?: '—' }}</td>
            </tr>
        @empty
            @if ($isBlank ?? false)
                @include('print.partials.blank-rows', ['cols' => 7, 'rows' => 12])
            @else
                <tr><td colspan="7" style="text-align:center; color:#8a93a3;">Sin sesiones de terapia registradas.</td></tr>
            @endif
        @endforelse
    </table>

    @php
        $asistidas = $records->whereNotNull('attended_at')->count();
    @endphp
    <p style="font-size:10px; color:#1b3556; margin-top:10px;">
        Sesiones registradas: <strong class="tabular-nums">{{ $records->count() }}</strong> ·
        Asistencias: <strong class="tabular-nums">{{ $asistidas }}</strong> ·
        Inasistencias: <strong class="tabular-nums">{{ $records->count() - $asistidas }}</strong>
    </p>
    <p style="font-size:9px; color:#8a93a3; margin-top:4px;">
        Documento del expediente clínico de la paciente (NOM-004-SSA3). La rehabilitación forma parte de la
        atención posquirúrgica y se registra sobre el mismo expediente, no en un padrón aparte.
    </p>

    <table style="width:100%; margin-top:46px;"><tr>
        <td style="text-align:center;"><div class="sig-line" style="margin-bottom:6px;"></div><span style="font-size:11px; color:#1b3556;">Terapeuta / médico tratante</span></td>
        <td style="text-align:center;"><div class="sig-line" style="margin-bottom:6px;"></div><span style="font-size:11px; color:#1b3556;">Paciente</span></td>
    </tr></table>
@endsection
