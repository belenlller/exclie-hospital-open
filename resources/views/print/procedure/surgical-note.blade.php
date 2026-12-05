@extends('print.layout')
@section('doc_type', 'Nota Quirúrgica (Postoperatoria)')
@section('doc_folio', '#' . $study->id)
@section('doc_date', 'Fecha: ' . \Carbon\Carbon::parse($study->study_date)->format('d/m/Y'))
@section('content')
    @include('print.partials.patient-card', ['patient' => $study->patient, 'study' => $study, 'doctor' => $study->doctor])

    <h2 class="doc-title">Nota Quirúrgica</h2>
    <div class="doc-title-underline"></div>

    @include('print.partials.diagnoses', ['diagnoses' => $diagnoses ?? collect()])

    @php
        $woundLabels = \App\Models\SurgicalNote::WOUND_CLASSIFICATIONS;
        $payerCategoryLabels = ['particular' => 'Particular', 'convenio' => 'Convenio', 'aseguradora' => 'Aseguradora'];
    @endphp
    <table style="width:100%; border-collapse:collapse; margin-bottom:14px; font-size:11px;">
        <tr>
            <td style="padding:5px 8px; border:1px solid #d7deea; width:50%;"><span class="label">Cirujano</span><br>{{ $record->surgeonRef->name ?? $record->surgeon ?: '—' }}</td>
            <td style="padding:5px 8px; border:1px solid #d7deea;"><span class="label">Anestesiólogo</span><br>{{ $record->anesthesiologistRef->name ?? $record->anesthesiologist ?: '—' }}</td>
        </tr>
        <tr>
            <td style="padding:5px 8px; border:1px solid #d7deea;"><span class="label">1er ayudante</span><br>{{ $record->assistantSurgeon->name ?? $record->assistants ?: '—' }}</td>
            <td style="padding:5px 8px; border:1px solid #d7deea;"><span class="label">2do ayudante</span><br>{{ $record->secondAssistantSurgeon->name ?? '—' }}</td>
        </tr>
        <tr>
            <td style="padding:5px 8px; border:1px solid #d7deea;"><span class="label">Instrumentista</span><br>{{ $record->instrumentista->name ?? '—' }}</td>
            <td style="padding:5px 8px; border:1px solid #d7deea;"><span class="label">Circulante</span><br>{{ $record->circulante->name ?? '—' }}</td>
        </tr>
        <tr>
            <td style="padding:5px 8px; border:1px solid #d7deea;"><span class="label">Tiempo quirúrgico</span><br>{{ $record->surgery_time ? $record->surgery_time . ' min' : '—' }}</td>
            <td style="padding:5px 8px; border:1px solid #d7deea;"><span class="label">Tipo de paciente</span><br>{{ $payerCategoryLabels[$study->payer?->category] ?? '—' }}</td>
        </tr>
        <tr>
            <td style="padding:5px 8px; border:1px solid #d7deea;"><span class="label">Dx preoperatorio</span><br>{{ $record->diagnosis_pre_op ?: '—' }}</td>
            <td style="padding:5px 8px; border:1px solid #d7deea;"><span class="label">Dx postoperatorio</span><br>{{ $record->diagnosis_post_op ?: '—' }}</td>
        </tr>
        <tr>
            <td style="padding:5px 8px; border:1px solid #d7deea;"><span class="label">Operación planeada</span><br>{{ $record->operacion_planeada ?: '—' }}</td>
            <td style="padding:5px 8px; border:1px solid #d7deea;"><span class="label">Operación realizada</span><br>{{ $record->operacion_realizada ?: '—' }}</td>
        </tr>
        <tr>
            <td style="padding:5px 8px; border:1px solid #d7deea;"><span class="label">Clasificación de la herida</span><br>{{ $woundLabels[$record->wound_classification] ?? '—' }}</td>
            <td style="padding:5px 8px; border:1px solid #d7deea;"><span class="label">Factores de riesgo</span><br>
                Tabaquismo: {{ $record->smoking ? 'Sí' : 'No' }} · Alcoholismo: {{ $record->alcoholism ? 'Sí' : 'No' }}
            </td>
        </tr>
        <tr>
            <td style="padding:5px 8px; border:1px solid #d7deea;"><span class="label">Gasas (conteo)</span><br>{{ $record->gauze_count ?? '—' }}</td>
            <td style="padding:5px 8px; border:1px solid #d7deea;"><span class="label">Sangrado</span><br>{{ $record->bleeding_ml !== null ? $record->bleeding_ml . ' ml' : '—' }}</td>
        </tr>
        {{-- Nota postquirúrgica (p. 21): programada/urgencia, conteo de instrumental y estudios
             transoperatorios. Una nota previa sin estos datos imprime «—». --}}
        @php $siNo = fn ($b) => $b === null ? '—' : ($b ? 'Sí' : 'No'); @endphp
        <tr>
            <td style="padding:5px 8px; border:1px solid #d7deea;"><span class="label">Tipo de cirugía</span><br>{{ \App\Models\SurgicalNote::URGENCY[$record->surgery_urgency] ?? '—' }}</td>
            <td style="padding:5px 8px; border:1px solid #d7deea;"><span class="label">Instrumental quirúrgico (conteo completo)</span><br>
                {{ $siNo($record->instrument_count_complete) }}@if ($record->instrument_count_detail) — {{ $record->instrument_count_detail }}@endif</td>
        </tr>
        <tr>
            <td colspan="2" style="padding:5px 8px; border:1px solid #d7deea;"><span class="label">Estudios de servicios auxiliares de diagnóstico y tratamiento transoperatorios</span><br>
                {{ $siNo($record->trans_studies) }}@if ($record->trans_studies_detail) — {{ $record->trans_studies_detail }}@endif</td>
        </tr>
        @php $sv = is_array($record->vitals) ? array_filter($record->vitals) : []; @endphp
        @if (count($sv))
            <tr><td colspan="2" style="padding:5px 8px; border:1px solid #d7deea;"><span class="label">Signos vitales</span><br>
                @foreach (\App\Http\Controllers\ProcedureClinicalController::VITALS_FIELDS as $vk => $vl)@if (!empty($sv[$vk])){{ $vl }} {{ $sv[$vk] }} &nbsp; @endif @endforeach
            </td></tr>
        @endif
        @if ($record->incidents)
            <tr><td colspan="2" style="padding:5px 8px; border:1px solid #d7deea;"><span class="label">Incidentes y accidentes</span><br>{{ $record->incidents }}</td></tr>
        @endif
    </table>

    @foreach ([
        'Hallazgos' => $record->findings,
        'Descripción del procedimiento' => $record->procedure_description,
        'Plan postoperatorio' => $record->plan_postoperatorio,
        'Pronóstico' => $record->pronostico,
    ] as $label => $val)
        @if ($val)
            <div style="margin-bottom:10px;"><span class="label">{{ $label }}</span>
                <div class="section-body">{!! nl2br(e($val)) !!}</div></div>
        @endif
    @endforeach

    <div style="margin-top:46px; text-align:center;">
        @if(!empty($signature))
            <img src="{{ $signature }}" alt="Firma autógrafa" style="height:64px; width:auto; margin-bottom:-14px;">
        @endif
        <div class="sig-line"></div>
        <p style="font-weight:bold; color:#1b3556; margin:0; font-size:12px;">{{ ($signerName ?? null) ?: ($record->surgeon ?: 'Cirujano(a) responsable') }}</p>
        @if(!empty($signerCedula))<p style="font-size:9.5px; color:#5b6472; margin:1px 0 0;">Cédula profesional: {{ $signerCedula }}</p>@endif
        <p style="font-size:9px; color:#8a93a3; margin:2px 0 0;">Finalizada: {{ optional($record->finalized_at)->format('d/m/Y H:i') ?? '—' }}</p>
    </div>
@endsection
