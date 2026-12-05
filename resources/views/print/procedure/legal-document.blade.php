{{--
    Documento legal (Aviso de Privacidad LFPDPPP, Carta de Derechos Generales de las y los
    Pacientes, Términos y Condiciones, Liberación de Responsabilidad) sobre hoja membretada,
    con los datos del paciente y acuse de recibo firmado.

    El texto es DATO editable en Doc. Legales, nunca pre-impreso aquí (white label).
    Se imprime la VERSIÓN inmutable ($version) con su huella SHA-256 al pie, para cotejar
    el papel firmado contra lo guardado en legal_document_versions.
--}}
@extends('print.layout')
@section('doc_type', $version->title)
@section('doc_folio', '#' . $study->id)
@section('doc_date', 'Fecha: ' . \Carbon\Carbon::parse($study->study_date)->format('d/m/Y'))
@section('content')
    @include('print.partials.patient-card', ['patient' => $study->patient, 'study' => $study, 'doctor' => $study->doctor])

    <h2 class="doc-title">{{ $version->title }}</h2>
    <div class="doc-title-underline"></div>

    <div class="section-body" style="margin-bottom:22px;">{!! nl2br(e($version->content)) !!}</div>

    <p style="font-size:10.5px; color:#5b6472; margin-bottom:4px;">
        El (la) paciente y/o su representante legal manifiesta que recibió, leyó y comprendió
        el presente documento, y que le fueron resueltas sus dudas.
    </p>

    <table style="width:100%; margin-top:44px; page-break-inside:avoid;"><tr>
        <td style="width:50%; text-align:center; padding:0 10px;">
            <div class="sig-line" style="margin-bottom:6px;"></div>
            <span style="font-size:11px; color:#1b3556; font-weight:bold;">Nombre completo y firma del paciente</span><br>
            <span style="font-size:9.5px; color:#5b6472;">{{ $study->patient->full_name ?? trim($study->patient->first_name . ' ' . $study->patient->paternal_last_name) }}</span>
        </td>
        <td style="width:50%; text-align:center; padding:0 10px;">
            <div class="sig-line" style="margin-bottom:6px;"></div>
            <span style="font-size:11px; color:#1b3556;">Nombre completo, <u>parentesco</u> y firma del representante legal</span><br>
            <span style="font-size:9px; color:#8a93a3;">(solo si el paciente no firma por sí mismo)</span>
        </td>
    </tr></table>

    <p style="font-size:9px; color:#8a93a3; margin-top:10px; text-align:center;">
        Versión {{ $version->version }} · Huella {{ $version->fingerprint() }} · Entregado el ____ / ____ / ________ &nbsp;&nbsp; Recibió: ______________________________
    </p>
@endsection
