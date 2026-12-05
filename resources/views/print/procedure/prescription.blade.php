@extends('print.layout')
@section('doc_type', ($record->is_discharge ?? false) ? 'Hoja de Indicaciones e Indicaciones al Alta' : 'Hoja de Indicaciones Médicas')
@section('doc_folio', '#' . $study->id)
@section('doc_date', 'Fecha: ' . \Carbon\Carbon::parse($study->study_date)->format('d/m/Y'))
@section('content')
    @include('print.partials.patient-card', ['patient' => $study->patient, 'study' => $study, 'doctor' => $study->doctor])

    <h2 class="doc-title">Hoja de Indicaciones</h2>
    <div class="doc-title-underline"></div>

    {{-- Sin diagnósticos: en Indicaciones no se manejan (decisión 2026-08-13). --}}

    @php $solutions = is_array($record->solutions) ? $record->solutions : []; @endphp
    @if (count($solutions) || ($isBlank ?? false))
        <span class="label">Soluciones</span>
        <table style="width:100%; border-collapse:collapse; font-size:11px; margin-top:4px; margin-bottom:10px;">
            <tr style="background:#f1f7f6;">
                <th style="padding:5px 7px; border:1px solid #d7deea; text-align:left;">Solución</th>
                <th style="padding:5px 7px; border:1px solid #d7deea; text-align:left;">Volumen</th>
                <th style="padding:5px 7px; border:1px solid #d7deea; text-align:left;">Tiempo</th>
                <th style="padding:5px 7px; border:1px solid #d7deea; text-align:left;">Velocidad</th>
                <th style="padding:5px 7px; border:1px solid #d7deea; text-align:left;">Aditivos</th>
            </tr>
            @forelse ($solutions as $sol)
                <tr>
                    <td style="padding:5px 7px; border:1px solid #d7deea;">{{ $sol['solution'] ?? '' }}</td>
                    <td style="padding:5px 7px; border:1px solid #d7deea;">{{ $sol['volume'] ?? '' }}</td>
                    <td style="padding:5px 7px; border:1px solid #d7deea;">{{ $sol['duration'] ?? '' }}</td>
                    <td style="padding:5px 7px; border:1px solid #d7deea;">{{ $sol['rate'] ?? '' }}</td>
                    <td style="padding:5px 7px; border:1px solid #d7deea;">{{ $sol['additives'] ?? '' }}</td>
                </tr>
                @if (!empty($sol['instructions']))
                    <tr><td colspan="5" style="padding:2px 7px 6px; border:1px solid #d7deea; border-top:none; font-size:10px; color:#5b6472;">↳ {{ $sol['instructions'] }}</td></tr>
                @endif
            @empty
                @include('print.partials.blank-rows', ['cols' => 5, 'rows' => 4])
            @endforelse
        </table>
    @endif

    @php $items = is_array($record->items) ? $record->items : []; @endphp
    <span class="label">Medicamentos</span>
    <table style="width:100%; border-collapse:collapse; font-size:11px; margin-top:4px;">
        <tr style="background:#f1f7f6;">
            <th style="padding:5px 7px; border:1px solid #d7deea; text-align:left;">Medicamento</th>
            <th style="padding:5px 7px; border:1px solid #d7deea; text-align:left;">Presentación</th>
            <th style="padding:5px 7px; border:1px solid #d7deea; text-align:left;">Dosis</th>
            <th style="padding:5px 7px; border:1px solid #d7deea; text-align:left;">Vía</th>
            <th style="padding:5px 7px; border:1px solid #d7deea; text-align:left;">Frecuencia</th>
            <th style="padding:5px 7px; border:1px solid #d7deea; text-align:left;">Duración</th>
            <th style="padding:5px 7px; border:1px solid #d7deea; text-align:left;">Cantidad</th>
        </tr>
        @forelse ($items as $it)
            <tr>
                <td style="padding:5px 7px; border:1px solid #d7deea;">{{ $it['medication'] ?? '' }}</td>
                <td style="padding:5px 7px; border:1px solid #d7deea;">{{ $it['presentation'] ?? '' }}</td>
                <td style="padding:5px 7px; border:1px solid #d7deea;">{{ $it['dose'] ?? '' }}</td>
                <td style="padding:5px 7px; border:1px solid #d7deea;">{{ $it['route'] ?? '' }}</td>
                <td style="padding:5px 7px; border:1px solid #d7deea;">{{ $it['frequency'] ?? '' }}</td>
                <td style="padding:5px 7px; border:1px solid #d7deea;">{{ $it['duration'] ?? '' }}</td>
                <td style="padding:5px 7px; border:1px solid #d7deea;">{{ $it['quantity'] ?? '' }}</td>
            </tr>
            @if (!empty($it['instructions']))
                <tr><td colspan="7" style="padding:2px 7px 6px; border:1px solid #d7deea; border-top:none; font-size:10px; color:#5b6472;">↳ {{ $it['instructions'] }}</td></tr>
            @endif
        @empty
            @if ($isBlank ?? false)
                @include('print.partials.blank-rows', ['cols' => 7, 'rows' => 10])
            @else
                <tr><td colspan="7" style="padding:6px; border:1px solid #d7deea; color:#8a93a3;">Sin medicamentos</td></tr>
            @endif
        @endforelse
    </table>

    @if ($record->indications)
        <div style="margin-top:12px;"><span class="label">Indicaciones generales y Cuidados</span>
            <div class="section-body">{!! nl2br(e($record->indications)) !!}</div></div>
    @endif

    @php
        $di = is_array($record->discharge_instructions) ? $record->discharge_instructions : [];
        $diLabels = ['diet' => 'Dieta', 'activity' => 'Actividad física', 'wound_care' => 'Cuidado de la herida', 'warning_signs' => 'Signos de alarma — acudir a Urgencias si presenta', 'follow_up' => 'Próxima cita', 'emergency_contact' => 'Contacto de urgencia'];
        // La sección de alta solo se imprime si el médico presionó "Alta" (is_discharge).
        $diHasContent = ($record->is_discharge ?? false) && collect($di)->filter(fn ($v) => filled($v))->isNotEmpty();
    @endphp
    @if ($diHasContent)
        <h2 class="doc-title" style="margin-top:16px;">Hoja de Indicaciones al Alta</h2>
        <div class="doc-title-underline"></div>
        @foreach ($diLabels as $key => $label)
            @if (!empty($di[$key]))
                <div style="margin-bottom:8px;"><span class="label">{{ $label }}</span>
                    <div class="section-body">{!! nl2br(e($di[$key])) !!}</div></div>
            @endif
        @endforeach
    @endif

    <div style="margin-top:50px; text-align:center;">
        @if(!empty($signature))
            <img src="{{ $signature }}" alt="Firma autógrafa" style="height:64px; width:auto; margin-bottom:-14px;">
        @endif
        <div class="sig-line"></div>
        {{-- Sin médico identificado se imprime la línea en blanco, NO el nombre de quien
             capturó ni el del médico que refirió: la receta la firma quien prescribe, con su
             cédula (Reglamento de Insumos para la Salud, arts. 28-29). Ver BT-056. --}}
        <p style="font-weight:bold; color:#1b3556; margin:0; font-size:12px;">{{ ($signerName ?? null) ?: 'Nombre y firma del médico prescriptor' }}</p>
        <p style="font-size:10px; color:#5b6472; margin:1px 0 0;">Cédula profesional: {{ ($signerCedula ?? null) ?: '____________________' }}</p>
    </div>

    {{-- Histórico: la receta vigente es la que se entrega y firma, pero el expediente debe
         conservar la secuencia de prescripciones del procedimiento. --}}
    @if (isset($previous) && $previous->count())
        <div style="margin-top:26px; page-break-inside:avoid;">
            <span class="label">Recetas previas de este procedimiento ({{ $previous->count() }})</span>
            <table class="grid" style="font-size:10px; margin-top:4px;">
                <tr style="background:#f8fafc;">
                    <th style="text-align:left; width:16%;">Fecha</th>
                    <th style="text-align:left; width:24%;">Prescribió</th>
                    <th style="text-align:left;">Medicamentos</th>
                </tr>
                @foreach ($previous as $p)
                    @php $pitems = is_array($p->items) ? $p->items : []; @endphp
                    <tr>
                        <td style="font-family:monospace;">{{ \Carbon\Carbon::parse($p->created_at)->format('d/m/Y') }}</td>
                        <td>{{ $p->prescriber->name ?? '—' }}</td>
                        <td>
                            @php
                                // Resumen legible de los medicamentos de la receta previa.
                                $resumen = collect($pitems)->map(function ($it) {
                                    $nombre = $it['medication'] ?? $it['name'] ?? '—';
                                    $dosis = $it['dose'] ?? '';
                                    return trim($nombre . ' ' . $dosis);
                                })->filter()->implode('; ');
                            @endphp
                            {{ $resumen !== '' ? $resumen : '—' }}
                        </td>
                    </tr>
                @endforeach
            </table>
        </div>
    @endif
@endsection
