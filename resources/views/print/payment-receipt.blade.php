
{{-- Nota de venta sobre el membrete de la clínica (print.layout). Datos del emisor: el layout
     los lee de App\Models\Emisor (Config. Facturación). Montos ya calculados server-side. --}}
@extends('print.layout')
@php
    use Carbon\Carbon;
    $money = fn ($v) => '$' . number_format((float) $v, 2, '.', ',');
    $methodLabels = ['efectivo' => 'EFECTIVO', 'debito' => 'TARJETA DE DÉBITO', 'credito' => 'TARJETA DE CRÉDITO', 'cheque' => 'CHEQUE', 'puntos' => 'PUNTOS (CANJE)'];
    $methodLabel = $methodLabels[$payment->payment_method] ?? strtoupper($payment->payment_method);
    $patientName = $patient
        ? trim("{$patient->paternal_last_name} {$patient->maternal_last_name}, {$patient->first_name}")
        : 'PÚBLICO EN GENERAL';
@endphp

@section('doc_type', 'Nota de Venta')
@section('doc_folio', 'No. ' . $payment->receipt_folio)
@section('doc_date', Carbon::parse($payment->created_at)->format('d/m/Y H:i'))

@section('foot_note')
    <div class="legal"><strong>Documento informativo de cobro. No es un comprobante fiscal (CFDI). Para factura solicite su comprobante con RFC y uso CFDI.</strong></div>
@endsection

@section('extra_styles')
<style>
    .rc-datos { width:100%; border-collapse:collapse; margin-bottom:14px; }
    .rc-datos td { border:1px solid var(--line); padding:7px 11px; width:50%; }
    .items { width:100%; border-collapse:collapse; margin-bottom:12px; font-size:12px; }
    .items thead th { background:var(--navy); color:#fff; text-align:left; padding:7px 10px; font-size:10px; letter-spacing:.5px; }
    .items thead th.r { text-align:right; } .items thead th.c { text-align:center; }
    .items tbody td { padding:7px 10px; border-bottom:1px solid #eef0f4; }
    .items tbody td.r { text-align:right; } .items tbody td.c { text-align:center; }
    .pie { display:flex; justify-content:space-between; align-items:flex-end; gap:20px; }
    .tot { min-width:260px; }
    .tot .row { display:flex; justify-content:space-between; padding:4px; font-size:12.5px; color:var(--muted); }
    .tot .row.grand { border-top:2px solid var(--green); margin-top:6px; padding-top:7px; font-size:15px; font-weight:800; color:var(--navy-text); }
    .num { font-variant-numeric: tabular-nums; }
    .items tr.grp td { background:#f1f7f6; font-weight:700; font-size:10.5px; text-transform:uppercase; letter-spacing:.4px; color:var(--navy-text); }
    .items tr.grp-sub td { font-size:11px; color:var(--muted); text-align:right; }
    /* M6 · Tarjeta Cliente Frecuente (solo si el cobro movió puntos) */
    .puntos { margin-top:12px; border:1px solid var(--line); border-radius:6px; padding:8px 10px; }
    .puntos .lbl { font-size:8.5px; text-transform:uppercase; letter-spacing:.6px; font-weight:800; margin-bottom:3px; }
    .puntos .filas { max-width:320px; }
    .puntos .row { display:flex; justify-content:space-between; font-size:11.5px; color:var(--muted); padding:2px 0; }
    .puntos .row.saldo { border-top:1px solid var(--line); margin-top:3px; padding-top:4px; font-weight:800; color:var(--navy-text); }
</style>
@endsection

@section('content')
    <!-- Datos del paciente / atención -->
    <table class="rc-datos">
        <tr>
            <td><span class="label">Paciente</span><br><strong>{{ $patientName }}</strong></td>
            <td><span class="label">Teléfono</span><br>{{ trim(($patient?->phone_primary ?? '') . ' ' . ($patient?->phone_secondary ?? '')) ?: '—' }}</td>
        </tr>
        <tr>
            <td><span class="label">Médico tratante</span><br>{{ $referringDoctor?->name ?? '—' }}</td>
            <td><span class="label">Atendió</span><br>{{ $payment->collectedBy?->name ?? '—' }}</td>
        </tr>
        <tr>
            <td><span class="label">Sucursal</span><br>{{ $payment->branch?->name ?? '—' }}</td>
            <td><span class="label">Forma de pago</span><br>
                @if($payment->tenders && $payment->tenders->count() > 1)
                    @foreach($payment->tenders as $tn)
                        {{ $methodLabels[$tn->method] ?? strtoupper($tn->method) }}: {{ $money($tn->amount) }}@if($tn->card_last4) ••••{{ $tn->card_last4 }}@endif<br>
                    @endforeach
                @else {{ $methodLabel }} @endif
            </td>
        </tr>
    </table>

    <!-- Conceptos -->
    @if($groups)
        {{-- F2 · Cuenta con detalle: por grupo, con cantidad y precio unitario s/IVA ANTES del
             descuento (la suma de importes es el subtotal). La tasa de cada renglón a la derecha. --}}
        <table class="items">
            <thead><tr><th>Concepto</th><th class="c">Cant.</th><th class="r">P. Unit.</th><th class="c">IVA</th><th class="r">Importe</th></tr></thead>
            <tbody>
                @foreach($groups as $g)
                    <tr class="grp"><td colspan="5">{{ $g['label'] }}@if($g['label'] === 'Medicamentos') (sin IVA)@endif</td></tr>
                    @foreach($g['rows'] as $line)
                        <tr>
                            <td>{{ $line['concept'] }}</td>
                            <td class="c num">{{ rtrim(rtrim(number_format($line['quantity'], 2), '0'), '.') }}</td>
                            <td class="r num">{{ $money($line['unit_price']) }}</td>
                            <td class="c num">{{ $line['iva_label'] }}</td>
                            <td class="r num">{{ $money($line['amount']) }}</td>
                        </tr>
                    @endforeach
                    <tr class="grp-sub"><td colspan="4">Subtotal {{ mb_strtolower($g['label']) }}</td><td class="r num">{{ $money($g['subtotal']) }}</td></tr>
                @endforeach
            </tbody>
        </table>
    @else
    <table class="items">
        <thead><tr><th>Concepto</th><th class="c">Cant.</th><th class="r">P. Unit.</th><th class="r">Importe</th></tr></thead>
        <tbody>
            @forelse($lines as $line)
                <tr>
                    <td>{{ $line['concept'] }}</td>
                    <td class="c num">{{ $line['quantity'] }}</td>
                    <td class="r num">{{ $money($line['unit_price']) }}</td>
                    <td class="r num">{{ $money($line['amount']) }}</td>
                </tr>
            @empty
                <tr><td colspan="4" style="text-align:center;color:#8a93a3;">Sin servicios registrados.</td></tr>
            @endforelse
        </tbody>
    </table>
    @endif

    <!-- Totales -->
    <div class="pie">
        <div></div>
        <div class="tot">
            <div class="row"><span>Subtotal</span><span class="num">{{ $money($grossSubtotal) }}</span></div>
            @if($discount > 0)<div class="row"><span>Descuento</span><span class="num">-{{ $money($discount) }}</span></div>@endif
            @if(is_array($taxBreakdown) && count($taxBreakdown) === 1)
                <div class="row"><span>IVA ({{ str_replace(' ', '', \App\Support\Iva::label((float) $taxBreakdown[0]['rate'])) }})</span><span class="num">{{ $money($tax) }}</span></div>
            @elseif(is_array($taxBreakdown) && count($taxBreakdown) > 1)
                {{-- F2 · IVA por tasa, tal como se cobró (base ya descontada). --}}
                @foreach($taxBreakdown as $tb)
                    <div class="row"><span>IVA {{ \App\Support\Iva::label((float) $tb['rate']) }} <small>(base {{ $money($tb['base']) }})</small></span><span class="num">{{ $money($tb['tax']) }}</span></div>
                @endforeach
                <div class="row"><span>IVA total</span><span class="num">{{ $money($tax) }}</span></div>
            @else
                <div class="row"><span>IVA (16%)</span><span class="num">{{ $money($tax) }}</span></div>
            @endif
            <div class="row grand"><span>TOTAL</span><span class="num">{{ $money($total) }}</span></div>
            @if($payment->amount_tendered !== null)
                <div class="row"><span>Recibí</span><span class="num">{{ $money($payment->amount_tendered) }}</span></div>
                <div class="row"><span>Cambio</span><span class="num">{{ $money($payment->change_given ?? 0) }}</span></div>
            @endif
        </div>
    </div>

    {{-- M6 · Tarjeta Cliente Frecuente: solo aparece si ESTE cobro movió puntos.
         1 punto = $1. El canje ya viene desglosado arriba como forma de pago — aquí se
         explica en el idioma del cliente: pagado / ganado / saldo. --}}
    @if(($loyalty['has'] ?? false))
        <div class="puntos">
            <div class="lbl">Tarjeta Cliente Frecuente</div>
            <div class="filas">
                @if($loyalty['redeemed'] > 0)
                    <div class="row"><span>Pagado con puntos</span><span class="num">{{ number_format($loyalty['redeemed'], 2) }} pts ({{ $money($loyalty['redeemed']) }})</span></div>
                @endif
                @if($loyalty['earned'] > 0)
                    <div class="row"><span>Puntos ganados</span><span class="num">{{ number_format($loyalty['earned'], 2) }} pts</span></div>
                @endif
                <div class="row saldo"><span>Saldo de puntos</span><span class="num">{{ number_format($loyalty['balance'], 2) }} pts</span></div>
            </div>
        </div>
    @endif

    @if($payment->notes)
        <div style="margin-top:12px; font-size:11px; color:var(--muted);"><strong>Observaciones:</strong> {{ $payment->notes }}</div>
    @endif
@endsection
