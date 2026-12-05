@extends('print.layout')
@section('doc_type', 'Tarjeta de Implante')
@section('doc_folio', '#' . $study->id)
@section('doc_date', 'Fecha: ' . \Carbon\Carbon::parse($study->study_date)->format('d/m/Y'))
@section('content')
    @include('print.partials.patient-card', ['patient' => $study->patient, 'study' => $study, 'doctor' => $study->doctor])

    {{-- Sin género: se imprimió para un paciente masculino con implante y el documento
         entero le hablaba en femenino. --}}
    <h2 class="doc-title">Tarjeta de Implante</h2>
    <div class="doc-title-underline"></div>

    <p style="font-size:11px; color:#4a5568; margin:8px 0 14px;">
        Conserve esta tarjeta y preséntela en toda atención médica futura, incluidos los estudios
        de imagen. Contiene la identificación única de cada dispositivo implantado
        (trazabilidad/tecnovigilancia).
    </p>

    @foreach ($implants as $implant)
        {{-- Tarjeta tipo cartera: una por dispositivo --}}
        <table style="width:100%; max-width:420px; border:2px solid #1b3556; border-radius:8px; border-collapse:separate; border-spacing:0; margin:0 auto 14px; page-break-inside:avoid; font-size:11px;">
            <tr>
                <td colspan="2" style="background:#1b3556; color:#fff; padding:6px 10px; font-weight:bold; border-radius:6px 6px 0 0;">
                    TARJETA DE IMPLANTE @if ($implant->description) · {{ mb_strtoupper($implant->description) }} @endif
                    @if ($implant->laterality && $implant->laterality !== 'na')
                        · {{ mb_strtoupper($implant->laterality) }}
                    @endif
                </td>
            </tr>
            <tr><td style="padding:4px 10px; color:#8a93a3; width:38%;">Paciente</td><td style="padding:4px 10px; font-weight:bold;">{{ $study->patient->paternal_last_name }} {{ $study->patient->maternal_last_name }} {{ $study->patient->first_name }}</td></tr>
            <tr><td style="padding:4px 10px; color:#8a93a3;">Fabricante / Modelo</td><td style="padding:4px 10px;">{{ $implant->brand ?: '—' }} · {{ $implant->model ?: '—' }}</td></tr>
            <tr><td style="padding:4px 10px; color:#8a93a3;">No. de serie</td><td style="padding:4px 10px; font-family:monospace;">{{ $implant->serial_number ?: '—' }}</td></tr>
            <tr><td style="padding:4px 10px; color:#8a93a3;">Lote</td><td style="padding:4px 10px; font-family:monospace;">{{ $implant->lot_number ?: '—' }}</td></tr>
            <tr><td style="padding:4px 10px; color:#8a93a3;">UDI</td><td style="padding:4px 10px; font-family:monospace; font-size:10px;">{{ $implant->udi ?: '—' }}</td></tr>
            @if ($implant->volume_cc || $implant->surface)
                <tr><td style="padding:4px 10px; color:#8a93a3;">Volumen / Superficie</td><td style="padding:4px 10px;">{{ $implant->volume_cc ? $implant->volume_cc . ' cc' : '—' }} · {{ $implant->surface ? ucfirst($implant->surface) : '—' }}</td></tr>
            @endif
            @if ($implant->plane || $implant->access_route)
                <tr><td style="padding:4px 10px; color:#8a93a3;">Plano / Vía</td><td style="padding:4px 10px;">{{ $implant->plane && $implant->plane !== 'na' ? ucfirst($implant->plane) : '—' }} · {{ $implant->access_route && $implant->access_route !== 'na' ? ucfirst($implant->access_route) : '—' }}</td></tr>
            @endif
            @if ($implant->warranty_ref)
                <tr><td style="padding:4px 10px; color:#8a93a3;">Garantía</td><td style="padding:4px 10px;">{{ $implant->warranty_ref }}</td></tr>
            @endif
            <tr>
                <td style="padding:4px 10px; color:#8a93a3; border-top:1px solid #d7deea;">Fecha de implante</td>
                <td style="padding:4px 10px; border-top:1px solid #d7deea;">{{ \Carbon\Carbon::parse($study->study_date)->format('d/m/Y') }} · {{ $study->doctor?->name ?? '' }}</td>
            </tr>
        </table>
    @endforeach

    <p style="font-size:10px; color:#8a93a3; margin-top:10px;">
        Recomendación: autoexploración mensual; ante inflamación, dolor o cambios tardíos alrededor
        del implante, acuda a valoración (vigilancia BIA-ALCL). Entrega registrada en bitácora del expediente.
    </p>
@endsection
