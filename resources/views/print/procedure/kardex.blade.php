@extends('print.layout')
@section('doc_type', 'Kárdex de Enfermería')
@section('doc_folio', '#' . $study->id)
@section('doc_date', 'Fecha: ' . \Carbon\Carbon::parse($study->study_date)->format('d/m/Y'))
@section('content')
    @include('print.partials.patient-card', ['patient' => $study->patient, 'study' => $study, 'doctor' => $study->doctor])

    <h2 class="doc-title">Kárdex de Enfermería</h2>
    <div class="doc-title-underline"></div>

    {{-- Formato evolutivo: se imprimen TODOS los kárdex del procedimiento (uno por
         turno/día), no solo el primero. --}}
    @unless ($isBlank ?? false)
        <p style="font-size:10px; color:#8a93a3; margin:4px 0 10px;">
            {{ $records->count() }} {{ $records->count() === 1 ? 'kárdex registrado' : 'kárdex registrados' }}, en orden cronológico.
        </p>
    @endunless

    {{-- En blanco se imprime UN kárdex vacío (la instancia sin guardar que manda el
         controlador), para que enfermería lo llene a mano en el turno. --}}
    @foreach (($isBlank ?? false) ? collect([$record]) : $records as $record)
        <div style="margin-bottom:18px; page-break-inside:avoid;">
        <div style="background:#f1f7f6; border:1px solid #d7deea; padding:4px 8px; font-size:10px; color:#1b3556;">
            @if ($isBlank ?? false)
                <strong>Kárdex</strong> · Fecha y turno: ______________________
            @else
                <strong>Kárdex {{ $loop->iteration }} de {{ $records->count() }}</strong>
                · <span style="font-family:monospace;">{{ \Carbon\Carbon::parse($record->created_at)->format('d/m/Y H:i') }}</span>
            @endif
        </div>

    {{-- Encabezado del papel (p. 13): signos vitales, diagnóstico, procedimiento y alergias. --}}
    @php $kv = is_array($record->vitals) ? $record->vitals : []; @endphp
    <table style="width:100%; border-collapse:collapse; margin-bottom:6px; font-size:10.5px; table-layout:fixed;">
        <tr>
            @foreach (\App\Models\NursingKardex::VITALS as $vk => $vl)
                <td style="padding:4px 6px; border:1px solid #d7deea;"><span class="label">{{ $vl }}</span><br>{{ $kv[$vk] ?? '' }}</td>
            @endforeach
        </tr>
        <tr><td colspan="6" style="padding:4px 6px; border:1px solid #d7deea;"><span class="label">Diagnóstico</span><br>{{ ($diagnoses ?? collect())->pluck('cie_title')->join(', ') }}</td></tr>
        <tr><td colspan="6" style="padding:4px 6px; border:1px solid #d7deea;"><span class="label">Procedimiento</span><br>{{ $study->surgery?->procedure_planned ?: $study->studyTypes->pluck('name')->join(', ') }}</td></tr>
        @php $alergias = $study->patient->allergies ?? collect(); @endphp
        <tr><td colspan="6" style="padding:4px 6px; border:1px solid #d7deea;"><span class="label">Alergias</span><br>
            <strong style="{{ $alergias->count() ? 'color:#b91c1c;' : '' }}">{{ $alergias->count() ? $alergias->pluck('substance')->join(', ') : 'Negadas / sin registro' }}</strong></td></tr>
    </table>

    <table style="width:100%; border-collapse:collapse; margin-bottom:14px; font-size:11px;">
        <tr>
            <td style="padding:5px 8px; border:1px solid #d7deea; width:50%; height:1cm;"><span class="label">Dieta</span><br>{{ $record->diet ?: '—' }}</td>
            <td style="padding:5px 8px; border:1px solid #d7deea;"><span class="label">Fórmula</span><br>{{ $record->formula ?: '—' }}</td>
        </tr>
        @if ($record->notes || ($isBlank ?? false))
        <tr><td colspan="2" style="padding:5px 8px; border:1px solid #d7deea; height:1.6cm; vertical-align:top;"><span class="label">Indicaciones</span><br>{{ $record->notes }}</td></tr>
        @endif
    </table>

    <span class="label">Medicamentos</span>
    <table style="width:100%; border-collapse:collapse; font-size:10.5px; margin-top:4px;">
        <tr style="background:#f1f7f6;">
            <th style="padding:5px 7px; border:1px solid #d7deea; text-align:left;">Medicamento</th>
            <th style="padding:5px 7px; border:1px solid #d7deea; text-align:left;">Dosis</th>
            <th style="padding:5px 7px; border:1px solid #d7deea; text-align:left;">Vía</th>
            <th style="padding:5px 7px; border:1px solid #d7deea; text-align:left;">Frecuencia</th>
            <th style="padding:5px 7px; border:1px solid #d7deea; text-align:left;">Horario</th>
            <th style="padding:5px 7px; border:1px solid #d7deea; text-align:center;">M</th>
            <th style="padding:5px 7px; border:1px solid #d7deea; text-align:center;">V</th>
            <th style="padding:5px 7px; border:1px solid #d7deea; text-align:center;">N</th>
        </tr>
        @forelse ($record->meds as $m)
            <tr style="{{ $m->suspended ? 'color:#9ca3af; text-decoration:line-through;' : '' }}">
                <td style="padding:5px 7px; border:1px solid #d7deea;">{{ $m->medication }}</td>
                <td style="padding:5px 7px; border:1px solid #d7deea;">{{ $m->dose }}</td>
                <td style="padding:5px 7px; border:1px solid #d7deea;">{{ $m->route }}</td>
                <td style="padding:5px 7px; border:1px solid #d7deea;">{{ $m->frequency }}</td>
                <td style="padding:5px 7px; border:1px solid #d7deea;">{{ $m->schedule }}</td>
                <td style="padding:5px 7px; border:1px solid #d7deea; text-align:center;">{{ $m->shift_morning ? '✓' : '' }}</td>
                <td style="padding:5px 7px; border:1px solid #d7deea; text-align:center;">{{ $m->shift_evening ? '✓' : '' }}</td>
                <td style="padding:5px 7px; border:1px solid #d7deea; text-align:center;">{{ $m->shift_night ? '✓' : '' }}</td>
            </tr>
        @empty
            @if ($isBlank ?? false)
                @include('print.partials.blank-rows', ['cols' => 8, 'rows' => 14])
            @else
                <tr><td colspan="8" style="padding:6px; border:1px solid #d7deea; color:#8a93a3;">Sin medicamentos registrados</td></tr>
            @endif
        @endforelse
    </table>
        </div>
    @endforeach

    {{-- Sección «Soluciones» del papel: el mismo registro que imprime el Registro Clínico de
         Enfermería (soluciones parenterales y hemoderivados). --}}
    <span class="label">Soluciones</span>
    <table style="width:100%; border-collapse:collapse; font-size:10.5px; margin-top:4px;">
        <tr style="background:#f1f7f6;">
            <th style="padding:5px 7px; border:1px solid #d7deea; text-align:left;">Fecha</th>
            <th style="padding:5px 7px; border:1px solid #d7deea; text-align:left;">Solución</th>
            <th style="padding:5px 7px; border:1px solid #d7deea; text-align:left;">Dosis</th>
            <th style="padding:5px 7px; border:1px solid #d7deea; text-align:left;">Horario</th>
            <th style="padding:5px 7px; border:1px solid #d7deea; text-align:left;">Inicio / término</th>
        </tr>
        @forelse ($solutions ?? collect() as $sol)
            <tr style="{{ $sol->voided_at ? 'color:#9ca3af; text-decoration:line-through;' : '' }}">
                <td style="padding:5px 7px; border:1px solid #d7deea;">{{ optional($sol->started_at ?? $sol->created_at)->format('d/m/Y') }}</td>
                <td style="padding:5px 7px; border:1px solid #d7deea;">{{ $sol->prescription }}@if ($sol->kind === 'hemoderivado') (hemoderivado)@endif</td>
                <td style="padding:5px 7px; border:1px solid #d7deea;">{{ $sol->dose }}</td>
                <td style="padding:5px 7px; border:1px solid #d7deea;">{{ $sol->schedule }}</td>
                <td style="padding:5px 7px; border:1px solid #d7deea;">{{ optional($sol->started_at)->format('H:i') }} — {{ optional($sol->ended_at)->format('H:i') }}</td>
            </tr>
        @empty
            @include('print.partials.blank-rows', ['cols' => 5, 'rows' => 2])
        @endforelse
    </table>
    <p style="font-size:9px; color:#8a93a3; margin-top:8px;">M = matutino · V = vespertino · N = nocturno</p>
@endsection
