@extends('print.layout')
@section('doc_type', 'Hoja de Ingreso / Admisión')
@section('doc_folio', '#' . $study->id)
@section('doc_date', 'Fecha: ' . \Carbon\Carbon::parse($study->study_date)->format('d/m/Y'))
@section('content')
    @include('print.partials.patient-card', ['patient' => $study->patient, 'study' => $study, 'doctor' => $study->doctor])

    <h2 class="doc-title">Hoja de Ingreso Hospitalario</h2>
    <div class="doc-title-underline"></div>

    @php
        $typeLabels = \App\Models\AdmissionRecord::ADMISSION_TYPES;
        $bed = $study->currentBedAssignment?->bed;
        // En el formato en blanco los campos van vacíos y con altura para escribir a mano,
        // no con guiones: un «—» impreso no deja dónde anotar.
        $blank = $isBlank ?? false;
        $none = $blank ? '' : '—';
        $cell = 'padding:5px 8px; border:1px solid #d7deea;' . ($blank ? ' height:1.05cm; vertical-align:top;' : '');
    @endphp
    <table style="width:100%; border-collapse:collapse; margin-bottom:14px; font-size:11px;">
        <tr>
            <td style="{{ $cell }} width:50%;"><span class="label">Fecha y hora de ingreso</span><br>
                {{ $record->admitted_at ? $record->admitted_at->format('d/m/Y H:i') : $none }}</td>
            <td style="{{ $cell }}"><span class="label">Tipo de ingreso</span><br>
                {{ $typeLabels[$record->admission_type] ?? $none }}</td>
        </tr>
        <tr>
            <td style="{{ $cell }}"><span class="label">Servicio</span><br>{{ $record->service ?: 'Cirugía ambulatoria' }}</td>
            <td style="{{ $cell }}"><span class="label">Cama / Área</span><br>
                {{ $bed ? ($bed->name . ($bed->area ? ' · ' . $bed->area : '')) : $none }}</td>
        </tr>
        <tr>
            <td style="{{ $cell }}"><span class="label">Cirujano tratante</span><br>
                {{ $study->surgery?->surgeon?->name ?? $study->doctor?->name ?? $none }}</td>
            <td style="{{ $cell }}"><span class="label">Médico que refiere</span><br>{{ $record->referring_doctor ?: $none }}</td>
        </tr>
        <tr>
            <td style="{{ $cell }}"><span class="label">Responsable legal</span><br>
                {{ $record->responsible_name ?: $none }}
                @if ($record->responsible_relationship) ({{ $record->responsible_relationship }}) @endif
                @if ($record->responsible_phone) · Tel. {{ $record->responsible_phone }} @endif
                @if ($record->responsible_address)<br>{{ $record->responsible_address }} @endif
            </td>
            <td style="{{ $cell }}"><span class="label">Contacto de emergencia</span><br>
                {{ $record->emergency_contact_name ?: $none }}
                @if ($record->emergency_contact_phone) · Tel. {{ $record->emergency_contact_phone }} @endif
            </td>
        </tr>
        <tr>
            <td colspan="2" style="{{ $cell }}">
                <span class="label">Adulto responsable que acompañará al paciente en su egreso (NOM-026-SSA3)</span><br>
                {{ $record->companion_name ?: $none }}
                @if ($record->companion_phone) · Tel. {{ $record->companion_phone }} @endif
            </td>
        </tr>
    </table>

    @foreach ([
        'Pertenencias / objetos de valor' => $record->belongings,
        'Observaciones' => $record->observations,
    ] as $label => $val)
        @if ($val || $blank)
            <div style="margin-bottom:10px;"><span class="label">{{ $label }}</span>
                @if ($blank)
                    <table style="width:100%; border-collapse:collapse;">
                        @include('print.partials.blank-rows', ['cols' => 1, 'rows' => 2])
                    </table>
                @else
                    <div class="section-body">{!! nl2br(e($val)) !!}</div>
                @endif
            </div>
        @endif
    @endforeach

    <table style="width:100%; border-collapse:collapse; margin-bottom:14px; font-size:11px;">
        <tr>
            <td style="{{ $cell }} width:50%;">
                <span class="label">Carta de Derechos Generales de los Pacientes entregada</span><br>
                {{-- En blanco van las dos casillas por marcar; imprimir «No» afirmaría algo que nadie capturó. --}}
                {{ $blank ? 'Sí ☐   No ☐' : ($record->rights_card_given ? 'Sí' : 'No') }}</td>
            <td style="{{ $cell }}">
                <span class="label">Aviso de Privacidad (LFPDPPP) entregado</span><br>
                {{ $blank ? 'Sí ☐   No ☐' : ($record->privacy_notice_given ? 'Sí' : 'No') }}</td>
        </tr>
    </table>

    <p style="font-size:10px; color:#5b6472;">
        El (la) paciente y/o su responsable legal manifiestan que los datos asentados son correctos y reciben
        información sobre el motivo del ingreso y el procedimiento programado
        ({{ $study->studyTypes->pluck('name')->join(', ') ?: 'procedimiento quirúrgico' }}).
    </p>

    <table style="width:100%; margin-top:52px; font-size:11px;">
        <tr>
            <td style="width:33%; text-align:center; padding:0 10px;">
                <div class="sig-line"></div>
                <p style="font-weight:bold; color:#1b3556; margin:0;">Paciente</p>
                <p style="font-size:9.5px; color:#5b6472; margin:1px 0 0;">{{ $study->patient->full_name ?? trim($study->patient->first_name . ' ' . $study->patient->paternal_last_name) }}</p>
            </td>
            <td style="width:33%; text-align:center; padding:0 10px;">
                <div class="sig-line"></div>
                <p style="font-weight:bold; color:#1b3556; margin:0;">Responsable legal</p>
                <p style="font-size:9.5px; color:#5b6472; margin:1px 0 0;">{{ $record->responsible_name ?: 'Nombre y firma' }}</p>

            </td>
            <td style="width:33%; text-align:center; padding:0 10px;">
                <div class="sig-line"></div>
                <p style="font-weight:bold; color:#1b3556; margin:0;">Admisión</p>
                <p style="font-size:9.5px; color:#5b6472; margin:1px 0 0;">{{ $record->admitter?->name ?: 'Nombre y firma' }}</p>
            </td>
        </tr>
    </table>
    <p style="font-size:9px; color:#8a93a3; margin:8px 0 0; text-align:center;">
        Finalizada: {{ optional($record->finalized_at)->format('d/m/Y H:i') ?? ($blank ? '____ / ____ / ________   ____:____ h' : '—') }}
    </p>
@endsection
