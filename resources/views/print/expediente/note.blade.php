@extends('print.layout')
@section('doc_type', $typeLabel)
@section('doc_folio', 'EXP-' . str_pad((string) $patient->id, 6, '0', STR_PAD_LEFT))
@section('doc_date', 'Fecha: ' . $note->created_at->format('d/m/Y'))
@section('content')
    @include('print.partials.patient-card', ['patient' => $patient, 'doctor' => $note->study?->doctor ?? $note->author])

    <h2 class="doc-title">{{ $typeLabel }}</h2>
    <div class="doc-title-underline"></div>

    <div class="section-body" style="margin-bottom:24px; white-space:pre-wrap;">{{ $note->content }}</div>

    <div style="margin-top:46px; text-align:center;">
        <div class="sig-line"></div>
        <p style="font-weight:bold; color:#1b3556; margin:0; font-size:12px;">{{ $note->author?->name ?? 'Médico responsable' }}</p>
        <p style="font-size:9px; color:#8a93a3; margin:2px 0 0;">
            Versión {{ $note->version }} ·
            @if ($note->finalized_at) Finalizada: {{ $note->finalized_at->format('d/m/Y H:i') }} @else BORRADOR @endif
        </p>
    </div>
@endsection
