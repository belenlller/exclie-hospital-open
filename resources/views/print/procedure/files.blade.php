@extends('print.layout')
@section('doc_type', 'Índice del Expediente Documental')
@section('doc_folio', '#' . $study->id)
@section('doc_date', 'Fecha: ' . \Carbon\Carbon::parse($study->study_date)->format('d/m/Y'))
@section('content')
    @include('print.partials.patient-card', ['patient' => $study->patient, 'study' => $study, 'doctor' => $study->doctor])

    <h2 class="doc-title">Índice del Expediente Documental</h2>
    <div class="doc-title-underline"></div>

    <p style="font-size:10px; color:#8a93a3; margin:6px 0 12px;">
        Relación de documentos digitalizados que integran el expediente clínico del paciente
        (NOM-004-SSA3). Los archivos resguardan datos personales sensibles (LFPDPPP); su
        consulta queda registrada en la bitácora del sistema.
    </p>

    <table class="grid" style="font-size:11px;">
        <tr style="background:#f1f7f6;">
            <th style="text-align:left; width:6%;">#</th>
            <th style="text-align:left;">Documento</th>
            <th style="text-align:left; width:14%;">Tipo</th>
            <th style="text-align:left; width:10%;">Folio</th>
            <th style="text-align:left; width:18%;">Integró</th>
            <th style="text-align:left; width:14%;">Fecha</th>
        </tr>
        @foreach ($records as $f)
            <tr>
                <td style="font-family:monospace;">{{ $loop->iteration }}</td>
                <td>{{ $f->title }}</td>
                <td>{{ \App\Models\ClinicalFile::KINDS[$f->kind] ?? $f->kind }}</td>
                <td style="font-family:monospace;">{{ $f->study_id ? '#' . $f->study_id : '—' }}</td>
                <td>{{ $f->uploader->name ?? '—' }}</td>
                <td style="font-family:monospace;">{{ \Carbon\Carbon::parse($f->created_at)->format('d/m/Y H:i') }}</td>
            </tr>
        @endforeach
        @if ($isBlank ?? false)
            @include('print.partials.blank-rows', ['cols' => 6, 'rows' => 14])
        @endif
    </table>

    <p style="font-size:11px; margin-top:10px;">
        <span class="label">Total de documentos</span> {{ $isBlank ?? false ? '________' : $records->count() }}
    </p>

    <table style="width:100%; margin-top:40px;"><tr>
        <td style="text-align:center;"><div class="sig-line" style="margin-bottom:6px;"></div><span style="font-size:11px; color:#1b3556;">Integró el expediente</span></td>
        <td style="text-align:center;"><div class="sig-line" style="margin-bottom:6px;"></div><span style="font-size:11px; color:#1b3556;">Recibió / verificó</span></td>
    </tr></table>
@endsection
