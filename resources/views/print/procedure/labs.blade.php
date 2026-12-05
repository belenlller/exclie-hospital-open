@extends('print.layout')
@section('doc_type', 'Laboratorios y Estudios Preoperatorios')
@section('doc_folio', '#' . $study->id)
@section('doc_date', 'Fecha: ' . \Carbon\Carbon::parse($study->study_date)->format('d/m/Y'))
@section('content')
    @include('print.partials.patient-card', ['patient' => $study->patient, 'study' => $study, 'doctor' => $study->doctor])

    <h2 class="doc-title">Laboratorios y Estudios Preoperatorios</h2>
    <div class="doc-title-underline"></div>

    {{-- Semáforo preoperatorio (NOM-026): qué falta antes de pasar a quirófano. --}}
    <span class="label">Checklist preoperatorio (NOM-026)</span>
    <table style="width:100%; border-collapse:collapse; font-size:11px; margin:4px 0 14px;">
        <tr>
            @foreach ($checklist as $i => $c)
                <td style="padding:4px 8px; border:1px solid #d7deea; width:{{ round(100 / max(1, count($checklist))) }}%;">
                    <span style="color:{{ $c['ok'] ? '#0e7c66' : '#b45309' }}; font-weight:600;">{{ $c['ok'] ? '✓' : '⚠' }}</span>
                    {{ $c['label'] }}
                </td>
                @if (($i + 1) % 3 === 0 && ! $loop->last)</tr><tr>@endif
            @endforeach
        </tr>
    </table>

    {{-- Lista evolutiva: todas las solicitudes del procedimiento con sus resultados. --}}
    @foreach ($orders as $order)
        <div style="margin-bottom:14px;">
            <table style="width:100%; border-collapse:collapse; font-size:11px; background:#f1f7f6;">
                <tr>
                    <td style="padding:5px 8px; border:1px solid #d7deea;">
                        <span class="label">Solicitud</span> <span style="font-family:monospace;">LAB-{{ $order->id }}</span>
                    </td>
                    <td style="padding:5px 8px; border:1px solid #d7deea;">
                        <span class="label">Solicitó</span> {{ $order->orderer->name ?? '—' }}
                    </td>
                    <td style="padding:5px 8px; border:1px solid #d7deea;">
                        <span class="label">Fecha</span> {{ \Carbon\Carbon::parse($order->created_at)->format('d/m/Y H:i') }}
                    </td>
                    <td style="padding:5px 8px; border:1px solid #d7deea;">
                        <span class="label">Estado</span> {{ ucfirst($order->status) }}
                    </td>
                </tr>
            </table>

            <table class="grid" style="font-size:11px; margin-top:4px;">
                <tr style="background:#f8fafc;">
                    <th style="text-align:left; width:34%;">Estudio</th>
                    <th style="text-align:left; width:14%;">Estado</th>
                    <th style="text-align:left;">Resultados</th>
                </tr>
                @foreach ($order->items as $item)
                    <tr>
                        <td>
                            {{ $item->test_name }}
                            @if ($item->loinc)<br><span style="font-family:monospace; font-size:9px; color:#8a93a3;">LOINC {{ $item->loinc }}</span>@endif
                        </td>
                        <td>
                            {{ $item->status === 'cargado' ? 'Resultado cargado' : 'Pendiente' }}
                            @if ($item->resulted_at)<br><span style="font-size:9px; color:#8a93a3;">{{ \Carbon\Carbon::parse($item->resulted_at)->format('d/m/Y') }}</span>@endif
                        </td>
                        <td>
                            @if (! empty($item->values))
                                @foreach ($item->values as $v)
                                    <span style="display:inline-block; margin-right:10px; {{ ($v['abnormal'] ?? false) ? 'color:#b91c1c; font-weight:600;' : '' }}">
                                        {{ $v['label'] ?? '' }}: <span style="font-family:monospace;">{{ $v['value'] ?? '' }}</span> {{ $v['unit'] ?? '' }}
                                        @if (isset($v['ref_low']) || isset($v['ref_high']))
                                            <span style="font-size:9px; color:#8a93a3;">(ref {{ $v['ref_low'] ?? '' }}–{{ $v['ref_high'] ?? '' }})</span>
                                        @endif
                                    </span>
                                @endforeach
                                @if ($item->has_abnormal)
                                    <br><span style="font-size:9px; color:#b91c1c; font-weight:600;">⚠ Valores fuera de rango de referencia</span>
                                @endif
                            @else
                                <span style="color:#8a93a3;">—</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </table>

            @if ($order->notes)
                <div style="font-size:10px; color:#4b5563; margin-top:3px;">
                    <span class="label">Indicaciones</span> {{ $order->notes }}
                </div>
            @endif
        </div>
    @endforeach

    {{-- En blanco el checklist preoperatorio de arriba ya sirve como guía; aquí van los
         renglones para anotar a mano estudios solicitados y sus resultados. --}}
    @if ($isBlank ?? false)
        <p style="font-size:10.5px; color:#5b6472; margin:0 0 4px;">
            Solicitud &nbsp; Fecha: ____/____/________ &nbsp;&nbsp; Solicitó: ______________________________
        </p>
        <table class="grid" style="font-size:11px;">
            <tr style="background:#f8fafc;">
                <th style="text-align:left; width:34%;">Estudio</th>
                <th style="text-align:left; width:14%;">Estado</th>
                <th style="text-align:left;">Resultados</th>
            </tr>
            @include('print.partials.blank-rows', ['cols' => 3, 'rows' => 12])
        </table>
    @endif

    <table style="width:100%; margin-top:40px;"><tr>
        <td style="text-align:center;"><div class="sig-line" style="margin-bottom:6px;"></div><span style="font-size:11px; color:#1b3556;">Recibió / integró al expediente</span></td>
        <td style="text-align:center;"><div class="sig-line" style="margin-bottom:6px;"></div><span style="font-size:11px; color:#1b3556;">Médico responsable</span></td>
    </tr></table>
@endsection
