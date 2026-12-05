{{--
    FORMATO DE REGISTRO DE INDICADORES DE ESTERILIZACIÓN — por cirugía.
    Modelado sobre el formato de la clínica (formatos impresos de la clínica, p. 23): una tarjeta por carga
    de CEYE ligada al procedimiento (descripción, No. de ciclo, No. de esterilizador) con el
    espacio para pegar el testigo. Se completa con tarjetas en blanco hasta seis para las cargas
    que no se hayan ligado en el sistema.
--}}
@extends('print.layout')
@section('doc_type', 'Indicadores de Esterilización')
@section('doc_folio', '#' . $study->id)
@section('doc_date', 'Fecha: ' . \Carbon\Carbon::parse($study->surgery?->scheduled_start ?? $study->study_date)->format('d/m/Y'))
@section('extra_styles')
<style>
    .ind td { border:1px solid #d7deea; padding:6px 9px; vertical-align:top; font-size:11px; }
    .carga { margin-top:10px; page-break-inside:avoid; }
    .carga .meta { font-size:11px; color:#1b3556; margin-bottom:3px; }
    .carga .meta span.v { display:inline-block; min-width:12%; border-bottom:1px solid #8a93a3; padding:0 4px; }
    .carga .testigo { height:2.1cm; border:1px solid #b9c2d0; background:#f4f6f9; border-radius:3px;
                      font-size:8.5px; color:#8a93a3; text-align:right; padding:3px 6px; }
    .fill { display:inline-block; min-width:50%; border-bottom:1px solid #8a93a3; }
</style>
@endsection
@section('content')
    @include('print.partials.patient-card', ['patient' => $study->patient, 'study' => $study, 'doctor' => $study->doctor])

    <h2 class="doc-title">Formato de registro de indicadores de esterilización</h2>
    <div class="doc-title-underline"></div>

    <table class="ind" style="width:100%; border-collapse:collapse;">
        <tr>
            <td style="width:50%;"><span class="label">Cirujano</span><br>{{ $study->attendingPhysician()?->name ?? '' }}&nbsp;</td>
            <td><span class="label">Cirugía</span><br>{{ $study->surgery?->procedure_planned ?: $study->studyTypes->pluck('name')->join(', ') }}&nbsp;</td>
        </tr>
        <tr>
            <td colspan="2"><span class="label">Nombre y firma del personal que verifica los indicadores</span><br>&nbsp;</td>
        </tr>
        <tr>
            <td colspan="2"><span class="label">Químicos utilizados</span><br>&nbsp;</td>
        </tr>
    </table>

    @foreach ($loads as $load)
        @php
            $piezas = $load->pieces->map(fn ($p) => trim(($p->material?->name ?? '').' '.$p->code))->join(', ');
            $desc = trim(($load->warehouse?->name ?? 'Carga').' #'.$load->id.($piezas ? ' — '.$piezas : ''));
        @endphp
        <div class="carga">
            <div class="meta">
                Descripción: <span class="v">{{ $desc }}</span>
                &nbsp; No. de ciclo: <span class="v tabular-nums">{{ $load->cycle_number }}</span>
                &nbsp; No. de esterilizador: <span class="v">{{ $load->autoclave }}</span>
            </div>
            <div class="testigo">Testigo · {{ $load->load_date?->format('d/m/Y H:i') }} · {{ \App\Models\SterilizationLoad::STATUSES[$load->status] ?? $load->status }}</div>
        </div>
    @endforeach
    @for ($i = $loads->count(); $i < 6; $i++)
        <div class="carga">
            <div class="meta">
                Descripción: <span class="v">&nbsp;</span>
                &nbsp; No. de ciclo: <span class="v">&nbsp;</span>
                &nbsp; No. de esterilizador: <span class="v">&nbsp;</span>
            </div>
            <div class="testigo">Testigo</div>
        </div>
    @endfor
@endsection
