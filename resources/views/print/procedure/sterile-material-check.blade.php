{{--
    HOJA CON INDICADORES PARA COMPROBACIÓN DE MATERIAL ESTÉRIL — por paciente.
    Modelada sobre el formato de la clínica (formatos impresos de la clínica, p. 22). Enfermería marca lo que
    se abrió para el paciente y pega el testigo (indicador) de cada paquete en su renglón.

    Los bultos de ropa, charolas y batas no se registran en el sistema: salen como casillas para
    marcar a mano. Las cargas de CEYE ligadas al procedimiento se listan al pie como referencia.
--}}
@extends('print.layout')
@section('doc_type', 'Comprobación de Material Estéril')
@section('doc_folio', '#' . $study->id)
@section('doc_date', 'Fecha: ' . \Carbon\Carbon::parse($study->surgery?->scheduled_start ?? $study->study_date)->format('d/m/Y'))
@section('extra_styles')
<style>
    .mes td, .mes th { border:1px solid #d7deea; padding:6px 9px; vertical-align:top; font-size:11px; }
    .mes th { background:#f1f7f6; color:#1b3556; text-transform:uppercase; font-size:9.5px; letter-spacing:.4px; }
    .mes .grupo { font-weight:700; color:#1b3556; margin-bottom:4px; display:block; }
    .mes .op { display:block; line-height:1.9; }
    .mes .testigo { height:2.6cm; }
    .fill { display:inline-block; min-width:45%; border-bottom:1px solid #8a93a3; }
</style>
@endsection
@section('content')
    @include('print.partials.patient-card', ['patient' => $study->patient, 'study' => $study, 'doctor' => $study->doctor])

    <h2 class="doc-title">Hoja con indicadores para comprobación de material estéril</h2>
    <div class="doc-title-underline"></div>

    <table class="mes" style="width:100%; border-collapse:collapse; margin-bottom:10px;">
        <tr>
            <td style="width:50%;"><span class="label">Dr.</span><br>{{ $study->attendingPhysician()?->name ?? '' }}&nbsp;</td>
            <td><span class="label">Personal que realiza</span><br>&nbsp;</td>
        </tr>
    </table>

    @php
        $grupos = [
            ['Bulto de ropa / campos extra', ['Mayor', 'Menor', 'Campos C/4', 'Campos C/2']],
            ['Charolas de especialidad', ['Plástica', 'General', 'Ginecología', 'Ortopedia', 'Otros: <span class="fill">&nbsp;</span>']],
            ['Bulto de batas', ['Batas c/3', 'Batas c/1']],
            ['Material externo', ['Proveedor: <span class="fill">&nbsp;</span>']],
            ['Otros', ['<span class="fill">&nbsp;</span>']],
        ];
    @endphp
    <table class="mes" style="width:100%; border-collapse:collapse;">
        <tr><th style="width:40%;">Material</th><th>Indicadores (pegar testigo)</th></tr>
        @foreach ($grupos as [$titulo, $opciones])
            <tr style="page-break-inside:avoid;">
                <td>
                    <span class="grupo">{{ $titulo }}</span>
                    @foreach ($opciones as $op)
                        <span class="op">@if (! str_starts_with($op, '<'))☐ @endif{!! $op !!}</span>
                    @endforeach
                </td>
                <td class="testigo"></td>
            </tr>
        @endforeach
    </table>

    @if ($loads->isNotEmpty())
        <div style="margin-top:14px;">
            <span class="label">Cargas de esterilización (CEYE) ligadas a este procedimiento</span>
            <table class="mes" style="width:100%; border-collapse:collapse; margin-top:4px;">
                <tr><th>Carga</th><th>Fecha</th><th>Esterilizador</th><th>Ciclo</th><th>Químico / Biológico</th><th>Estado</th></tr>
                @foreach ($loads as $load)
                    <tr>
                        <td>#{{ $load->id }}@if($load->warehouse) · {{ $load->warehouse->name }}@endif</td>
                        <td class="tabular-nums">{{ $load->load_date?->format('d/m/Y H:i') }}</td>
                        <td>{{ $load->autoclave ?: '—' }}</td>
                        <td class="tabular-nums">{{ $load->cycle_number ?: '—' }}</td>
                        <td>{{ $load->chemical_indicator === null ? '—' : ($load->chemical_indicator ? 'Pasó' : 'Falló') }} /
                            {{ $load->biological_indicator === null ? '—' : ($load->biological_indicator ? 'Pasó' : 'Falló') }}</td>
                        <td>{{ \App\Models\SterilizationLoad::STATUSES[$load->status] ?? $load->status }}</td>
                    </tr>
                @endforeach
            </table>
        </div>
    @endif

    <table style="width:100%; margin-top:36px; page-break-inside:avoid;"><tr>
        <td style="width:50%; text-align:center; padding:0 10px;">
            <div class="sig-line" style="margin-bottom:6px;"></div>
            <span style="font-size:11px; color:#1b3556;">Nombre y firma de quien realiza</span>
        </td>
        <td style="width:50%; text-align:center; padding:0 10px;">
            <div class="sig-line" style="margin-bottom:6px;"></div>
            <span style="font-size:11px; color:#1b3556;">Nombre y firma de quien verifica (CEYE)</span>
        </td>
    </tr></table>
@endsection
