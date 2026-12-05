@extends('print.layout')
@section('doc_type', ($noteTypeLabel ?? null) ? $noteTypeLabel : 'Notas Clínicas')
@section('doc_folio', '#' . $study->id)
@section('doc_date', 'Fecha: ' . \Carbon\Carbon::parse($study->study_date)->format('d/m/Y'))
@php
    $noteLabels = ['ingreso' => 'Ingreso', 'pre_operatoria' => 'Preoperatoria', 'post_operatoria' => 'Postoperatoria', 'evolucion' => 'Evolución'];
@endphp
@section('content')
    @include('print.partials.patient-card', ['patient' => $study->patient, 'study' => $study, 'doctor' => $study->doctor])

    @include('print.partials.diagnoses', ['diagnoses' => $diagnoses ?? collect()])

    {{-- Lista evolutiva: el expediente clínico es una secuencia, no un solo registro. --}}
    @unless ($isBlank ?? false)
        <p style="font-size:10px; color:#8a93a3; margin:4px 0 10px;">
            {{ ($noteTypeLabel ?? null) ? $noteTypeLabel . ' — serie completa' : 'Todas las notas del procedimiento' }},
            en orden cronológico · {{ $records->count() }} {{ $records->count() === 1 ? 'registro' : 'registros' }}.
        </p>
    @endunless

    {{-- En blanco: la hoja pautada de la nota médica, para escribirla a mano (NOM-004 §5.10:
         toda nota lleva fecha, hora, nombre completo y firma de quien la elabora). --}}
    @if ($isBlank ?? false)
        <h2 class="doc-title" style="font-size:13px; text-align:left; margin-bottom:2px;">
            {{ ($noteTypeLabel ?? null) ? 'Nota de ' . $noteTypeLabel : 'Nota médica' }}
        </h2>
        <div style="width:50px; height:2px; background:#2f5cc4; margin-bottom:10px;"></div>
        <p style="font-size:10.5px; color:#5b6472; margin:0 0 10px;">
            Fecha: ____/____/________ &nbsp;&nbsp; Hora: __________
        </p>
        <table style="width:100%; border-collapse:collapse;">
            @include('print.partials.blank-rows', ['cols' => 1, 'rows' => 16])
        </table>
    @endif

    @foreach ($records as $note)
        <div style="margin-bottom:16px; page-break-inside:avoid;">
            <h2 class="doc-title" style="font-size:13px; text-align:left; margin-bottom:2px;">Nota de {{ $noteLabels[$note->type] ?? ucfirst(str_replace('_', ' ', $note->type)) }}</h2>
            <div style="width:50px; height:2px; background:#2f5cc4; margin-bottom:8px;"></div>
            <div class="section-body">{!! nl2br(e($note->content)) !!}</div>
            <p style="font-size:9px; color:#8a93a3; margin-top:6px;">
                {{ optional($note->finalized_at)->format('d/m/Y H:i') ?? 'Borrador' }} · Versión {{ $note->version }}
                @if($note->author) · {{ $note->author->name }}@if($note->author->professional_id) · Céd. {{ $note->author->professional_id }}@endif @endif
            </p>
        </div>
    @endforeach

    @php $lastAuthor = $records->last()?->author; @endphp
    {{-- El bloque de firma no se parte, y con margen menor deja de irse solo a una hoja extra. --}}
    <div style="margin-top:26px; text-align:center; page-break-inside:avoid;">
        <div class="sig-line"></div>
        <p style="font-weight:bold; color:#1b3556; margin:0; font-size:12px;">{{ $lastAuthor?->name ?: 'Médico responsable' }}</p>
        @if($lastAuthor?->professional_id)<p style="font-size:9.5px; color:#5b6472; margin:1px 0 0;">Cédula profesional: {{ $lastAuthor->professional_id }}</p>@endif
    </div>
@endsection
