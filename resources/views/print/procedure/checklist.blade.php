@extends('print.layout')
@section('doc_type', 'Cirugía Segura (Checklist OMS)')
@section('doc_folio', '#' . $study->id)
@section('doc_date', 'Fecha: ' . \Carbon\Carbon::parse($study->study_date)->format('d/m/Y'))
@section('content')
    @include('print.partials.patient-card', ['patient' => $study->patient, 'study' => $study, 'doctor' => $study->doctor])

    <h2 class="doc-title">Lista de Verificación de Cirugía Segura</h2>
    <div class="doc-title-underline"></div>

    @php
        $answerLabels = \App\Models\SurgicalChecklist::ANSWERS;
        $phases = [
            'sign_in' => ['title' => 'Entrada (antes de la anestesia)', 'data' => is_array($record->sign_in) ? $record->sign_in : []],
            'time_out' => ['title' => 'Tiempo fuera (antes de la incisión)', 'data' => is_array($record->time_out) ? $record->time_out : []],
            'sign_out' => ['title' => 'Salida (antes de salir de quirófano)', 'data' => is_array($record->sign_out) ? $record->sign_out : []],
        ];
    @endphp

    @foreach ($phases as $phaseKey => $phase)
        <div style="margin-bottom:12px;">
            <span class="label">{{ $phase['title'] }}</span>
            <table style="width:100%; border-collapse:collapse; font-size:11px; margin-top:4px;">
                @foreach (\App\Models\SurgicalChecklist::ITEMS[$phaseKey] as $k => $label)
                    {{-- Guarda defensiva: datos legacy/mal sembrados pueden traer booleanos en vez de {answer, by, at}. --}}
                    @php $v = is_array($phase['data'][$k] ?? null) ? $phase['data'][$k] : null; @endphp
                    <tr>
                        <td style="padding:4px 8px; border:1px solid #d7deea;">
                            {{ $label }}
                            {{-- NOM-004: una corrección en el expediente deja constancia. Si el ítem
                                 cambió de respuesta, el impreso lo dice — antes desaparecía. --}}
                            @foreach ($v['history'] ?? [] as $previo)
                                <div style="font-size:9px; color:#8a6d1f; margin-top:2px;">
                                    Antes: {{ $answerLabels[$previo['answer']] ?? '—' }}
                                    @if (!empty($previo['by'])) · {{ $previo['by'] }} @endif
                                    @if (!empty($previo['at'])) · {{ \Carbon\Carbon::parse($previo['at'])->format('d/m/Y H:i') }} @endif
                                </div>
                            @endforeach
                        </td>
                        <td style="padding:4px 8px; border:1px solid #d7deea; width:60px; text-align:center; font-weight:bold; color:{{ ($v['answer'] ?? null) === 'no' ? '#b91c1c' : '#2f5cc4' }};">
                            {{ ($v['answer'] ?? null) ? ($answerLabels[$v['answer']] ?? '—') : '—' }}
                        </td>
                        <td style="padding:4px 8px; border:1px solid #d7deea; width:150px; font-size:9px; color:#4a5568;">
                            @if (($v['answer'] ?? null))
                                {{ $v['by'] ?? '—' }}
                                @if (!empty($v['at'])) <br>{{ \Carbon\Carbon::parse($v['at'])->format('d/m/Y H:i') }} @endif
                            @else
                                —
                            @endif
                        </td>
                    </tr>
                @endforeach
            </table>
        </div>
    @endforeach

    <p style="font-size:9px; color:#8a93a3; margin-top:14px;">Checklist completado: {{ optional($record->completed_at)->format('d/m/Y H:i') ?? '—' }}</p>

    <table style="width:100%; margin-top:40px;"><tr>
        <td style="text-align:center;"><div class="sig-line" style="margin-bottom:6px;"></div><span style="font-size:11px; color:#1b3556;">Cirujano(a)</span></td>
        <td style="text-align:center;"><div class="sig-line" style="margin-bottom:6px;"></div><span style="font-size:11px; color:#1b3556;">Enfermería</span></td>
    </tr></table>
@endsection
