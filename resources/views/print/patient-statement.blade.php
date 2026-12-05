@extends('print.layout')
@section('doc_type', 'Estado de Cuenta')
@section('doc_folio', 'Paciente #' . $patient->id)
@section('doc_date', 'Emitido: ' . now()->format('d/m/Y H:i'))
@section('foot_note', 'Estado de cuenta informativo. No es un comprobante fiscal: el cobro se respalda con los recibos de pago y, en su caso, con el CFDI correspondiente.')
@section('content')
    @include('print.partials.patient-card', ['patient' => $patient, 'doctor' => null])

    <h2 class="doc-title">Estado de Cuenta</h2>
    <div class="doc-title-underline"></div>

    <table class="grid" style="font-size:11px;">
        <tr style="background:#f1f7f6;">
            <th style="text-align:left;">Fecha</th>
            <th style="text-align:left;">Folio</th>
            <th style="text-align:left;">Concepto</th>
            <th style="text-align:right;">Precio de lista</th>
            <th style="text-align:right;">Descuento</th>
            <th style="text-align:right;">Cargo</th>
            <th style="text-align:right;">Pagado</th>
            <th style="text-align:right;">Saldo</th>
        </tr>
        @forelse ($rows as $r)
            <tr>
                <td class="tabular-nums">{{ \Carbon\Carbon::parse($r['date'])->format('d/m/Y') }}</td>
                <td class="tabular-nums">#{{ $r['folio'] }}</td>
                <td>{{ $r['concept'] }}</td>
                <td style="text-align:right;" class="tabular-nums">${{ number_format($r['list_price'], 2) }}</td>
                <td style="text-align:right;" class="tabular-nums">{{ $r['discount'] > 0 ? '−$'.number_format($r['discount'], 2) : '—' }}</td>
                <td style="text-align:right;" class="tabular-nums">${{ number_format($r['charge'], 2) }}</td>
                <td style="text-align:right;" class="tabular-nums">${{ number_format($r['paid'], 2) }}</td>
                <td style="text-align:right; color:{{ $r['balance'] > 0 ? '#b91c1c' : '#1b3556' }};" class="tabular-nums">${{ number_format($r['balance'], 2) }}</td>
            </tr>
        @empty
            <tr><td colspan="8" style="text-align:center; color:#8a93a3;">Sin procedimientos registrados.</td></tr>
        @endforelse
        <tr>
            <td colspan="3" style="text-align:right; font-weight:bold;">Totales</td>
            <td style="text-align:right; font-weight:bold;" class="tabular-nums">${{ number_format($totals['list_price'], 2) }}</td>
            <td style="text-align:right; font-weight:bold;" class="tabular-nums">{{ $totals['discount'] > 0 ? '−$'.number_format($totals['discount'], 2) : '—' }}</td>
            <td style="text-align:right; font-weight:bold;" class="tabular-nums">${{ number_format($totals['charge'], 2) }}</td>
            <td style="text-align:right; font-weight:bold;" class="tabular-nums">${{ number_format($totals['paid'], 2) }}</td>
            <td style="text-align:right; font-weight:bold; color:{{ $totals['balance'] > 0 ? '#b91c1c' : '#2f5cc4' }};" class="tabular-nums">${{ number_format($totals['balance'], 2) }}</td>
        </tr>
    </table>

    <p style="font-size:10px; color:#5b6472; margin-top:14px;">
        Saldo pendiente: <strong style="color:{{ $totals['balance'] > 0 ? '#b91c1c' : '#2f5cc4' }};">${{ number_format(max(0, $totals['balance']), 2) }}</strong>
    </p>
    <p style="font-size:9px; color:#8a93a3; margin-top:4px;">Importes con IVA. Documento informativo: el cobro válido se respalda con los recibos de pago y, en su caso, el CFDI correspondiente.</p>
@endsection
