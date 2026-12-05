@extends('print.layout')
@section('doc_type', 'Insumos Consumidos')
@section('doc_folio', '#' . $study->id)
@section('doc_date', 'Fecha: ' . \Carbon\Carbon::parse($study->study_date)->format('d/m/Y'))
@section('content')
    @include('print.partials.patient-card', ['patient' => $study->patient, 'study' => $study, 'doctor' => $study->doctor])

    <h2 class="doc-title">Hoja de Insumos / Gasto Quirúrgico</h2>
    <div class="doc-title-underline"></div>

    @php $total = 0; @endphp
    <table class="grid" style="font-size:11px;">
        <tr style="background:#f1f7f6;">
            <th style="text-align:left;">Insumo</th>
            <th style="text-align:left;">Presentación</th>
            <th style="text-align:center;">Cantidad</th>
            <th style="text-align:right;">Costo unit.</th>
            <th style="text-align:right;">Importe</th>
        </tr>
        @forelse ($records as $c)
            @php
                $cost = (float) ($c->material->cost ?? 0);
                $importe = $cost * (float) $c->quantity;
                $total += $importe;
            @endphp
            <tr>
                <td>{{ $c->material->name ?? 'Insumo' }}</td>
                <td>{{ $c->material->presentation ?? ($c->material->measure_unit ?? '—') }}</td>
                <td style="text-align:center;">{{ $c->quantity }}</td>
                <td style="text-align:right;" class="tabular-nums">${{ number_format($cost, 2) }}</td>
                <td style="text-align:right;" class="tabular-nums">${{ number_format($importe, 2) }}</td>
            </tr>
        @empty
            @if ($isBlank ?? false)
                @include('print.partials.blank-rows', ['cols' => 5, 'rows' => 14])
            @else
                <tr><td colspan="5" style="text-align:center; color:#8a93a3;">Sin insumos registrados.</td></tr>
            @endif
        @endforelse
        <tr>
            <td colspan="4" style="text-align:right; font-weight:bold;">Total estimado</td>
            <td style="text-align:right; font-weight:bold; color:#2f5cc4;" class="tabular-nums">${{ number_format($total, 2) }}</td>
        </tr>
    </table>
    <p style="font-size:9px; color:#8a93a3; margin-top:8px;">Costo de referencia del catálogo de inventario; no es un comprobante de cobro.</p>

    <table style="width:100%; margin-top:46px;"><tr>
        <td style="text-align:center;"><div class="sig-line" style="margin-bottom:6px;"></div><span style="font-size:11px; color:#1b3556;">Enfermería (registró)</span></td>
        <td style="text-align:center;"><div class="sig-line" style="margin-bottom:6px;"></div><span style="font-size:11px; color:#1b3556;">CEYE / Almacén</span></td>
    </tr></table>
@endsection
