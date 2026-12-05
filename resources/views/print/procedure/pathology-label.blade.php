@extends('print.layout')
@section('doc_type', 'Etiqueta de Muestra Patológica')
@section('doc_folio', $record->folio)
@section('doc_date', 'Fecha: ' . \Carbon\Carbon::now()->format('d/m/Y'))
@section('content')
    @php $types = \App\Models\PathologyStudy::TYPES; @endphp
    <div style="border:2px solid #2f5cc4; border-radius:6px; padding:14px; max-width:420px; font-size:11px;">
        <p style="font-size:9px; color:#5b6472; text-transform:uppercase; letter-spacing:.04em; margin:0 0 2px;">No. de registro — exclusivo patología</p>
        <p style="font-size:20px; font-weight:bold; color:#2f5cc4; margin:0 0 10px; font-family:monospace;">{{ $record->folio }}</p>

        <table style="width:100%; border-collapse:collapse;">
            <tr><td style="padding:3px 0;"><span class="label">Paciente</span></td><td style="padding:3px 0;">{{ $study->patient->full_name ?? trim(($study->patient->first_name ?? '') . ' ' . ($study->patient->paternal_last_name ?? '')) }}</td></tr>
            <tr><td style="padding:3px 0;"><span class="label">Fecha de nacimiento</span></td><td style="padding:3px 0;">{{ optional($study->patient->birth_date)->format('d/m/Y') ?? '—' }}</td></tr>
            <tr><td style="padding:3px 0;"><span class="label">Pieza</span></td><td style="padding:3px 0;">{{ $record->specimen ?: '—' }}</td></tr>
            <tr><td style="padding:3px 0;"><span class="label">Médico tratante</span></td><td style="padding:3px 0;">{{ $study->doctor->name ?? '—' }}</td></tr>
            <tr><td style="padding:3px 0;"><span class="label">Tipo</span></td><td style="padding:3px 0;">{{ $types[$record->type] ?? '—' }}</td></tr>
            <tr><td style="padding:3px 0;"><span class="label">Fecha de toma</span></td><td style="padding:3px 0;">{{ optional($record->sample_date)->format('d/m/Y') ?? '—' }}</td></tr>
        </table>
    </div>
    <p style="font-size:9px; color:#8a93a3; margin-top:10px;">Adherir esta etiqueta al contenedor de la muestra antes de enviarla a patología.</p>
@endsection
