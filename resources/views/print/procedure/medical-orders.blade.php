{{--
    HOJA DE INDICACIONES — formato de la clínica (p. 25).
    Columna «Fecha y hora» + la indicación, con quién la indicó (nombre y cédula al momento de
    firmar) y el seguimiento de enfermería (enterado / aplicado). Una indicación SUSPENDIDA no
    desaparece: sale tachada con quién la suspendió, cuándo y por qué (NOM-004).
--}}
@extends('print.layout')
@section('doc_type', 'Hoja de Indicaciones')
@section('doc_folio', '#' . $study->id)
@section('doc_date', 'Fecha: ' . \Carbon\Carbon::parse($study->study_date)->format('d/m/Y'))
@section('extra_styles')
    @include('print.partials.form-styles')
    <style>
        .ord td { font-size:10px; }
        .ord .sus .body { text-decoration:line-through; color:#9ca3af; }
    </style>
@endsection
@section('content')
    @include('print.partials.patient-card', ['patient' => $study->patient, 'study' => $study, 'doctor' => $study->doctor])

    <h2 class="doc-title">Hoja de Indicaciones</h2>
    <div class="doc-title-underline"></div>

    <table class="fm ord">
        <colgroup><col style="width:15%;"><col style="width:85%;"></colgroup>
        <tr><th class="c">Fecha y hora</th><th class="c">Hoja de indicaciones</th></tr>
        @foreach ($orders as $o)
            <tr @class(['sus' => $o->suspended_at])>
                <td class="num">{{ $o->ordered_at->format('d/m/Y') }}<br>{{ $o->ordered_at->format('H:i') }}</td>
                <td>
                    <div class="body" style="white-space:pre-wrap;">{{ $o->body }}</div>
                    <div class="lbl" style="margin-top:3px;">
                        Indica: {{ $o->doctor_name }}@if ($o->doctor_license) · Céd. {{ $o->doctor_license }}@endif
                        @if ($o->acknowledged_at) · Enterado: {{ $o->acknowledger?->name }} {{ $o->acknowledged_at->format('d/m H:i') }}@endif
                        @if ($o->applied_at) · Aplicado: {{ $o->applier?->name }} {{ $o->applied_at->format('d/m H:i') }}@if ($o->application_note) ({{ $o->application_note }})@endif @endif
                    </div>
                    @if ($o->suspended_at)
                        <div style="margin-top:2px; font-size:9px; color:#b91c1c; font-weight:700;">
                            SUSPENDIDA {{ $o->suspended_at->format('d/m/Y H:i') }} por {{ $o->suspender?->name }} — Motivo: {{ $o->suspension_reason }}
                        </div>
                    @endif
                </td>
            </tr>
        @endforeach
        {{-- Renglones pautados para seguir escribiendo a mano en piso (el papel trae 27). --}}
        @for ($i = 0; $i < max(6, 24 - $orders->count()); $i++)
            <tr><td class="blank"></td><td class="blank"></td></tr>
        @endfor
    </table>
@endsection
