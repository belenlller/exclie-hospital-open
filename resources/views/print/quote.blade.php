@php
    // Todas las cifras vienen YA calculadas y guardadas por QuoteController: aquí no se recalcula.
    $money = fn ($v) => '$' . number_format((float) $v, 2);
    $efectivo = $quote->estatusEfectivo();
    // Un borrador, una rechazada o una vencida NO pueden salir iguales que una vigente:
    // quien la lea tiene que saber que ese precio no está comprometido.
    $leyenda = [
        'borrador' => 'BORRADOR — sin validez hasta ser enviada',
        'rechazada' => 'RECHAZADA — sin validez',
        'vencida' => 'VENCIDA — precio no vigente',
    ][$efectivo] ?? null;
@endphp
@extends('print.layout')
@section('doc_type', 'Cotización')
@section('doc_folio', '#' . $quote->id)
@section('doc_date', 'Emitida: ' . $quote->created_at->format('d/m/Y'))
@section('foot_note', 'Cotización informativa. No es un comprobante fiscal ni una orden de servicio: los importes pueden variar si durante el procedimiento se requiere material adicional o cambian las condiciones clínicas.')
@section('content')
    @if ($leyenda)
        <div style="border:2px solid #b45309; color:#b45309; text-align:center; font-weight:bold; letter-spacing:1px; padding:6px; margin-bottom:10px; font-size:12px;">{{ $leyenda }}</div>
    @endif

    <table style="width:100%; font-size:11px; margin-bottom:10px;">
        <tr>
            <td><strong style="color:var(--brand-navy, #1b3556);">Cliente:</strong> {{ $quote->client_name }}</td>
            <td style="text-align:right;"><strong style="color:var(--brand-navy, #1b3556);">Vigencia:</strong> {{ optional($quote->valid_until)->format('d/m/Y') ?? 'No especificada' }}</td>
        </tr>
        @unless ($quote->esFormatoAnterior())
            <tr>
                <td><strong style="color:var(--brand-navy, #1b3556);">Procedimiento:</strong> {{ $quote->studyType?->name ?? '—' }}</td>
                <td style="text-align:right;">
                    @if ($quote->surgery?->scheduled_start)
                        <strong style="color:var(--brand-navy, #1b3556);">Fecha programada:</strong> {{ $quote->surgery->scheduled_start->format('d/m/Y H:i') }}
                    @endif
                </td>
            </tr>
        @endunless
    </table>

    <h2 class="doc-title">Presupuesto / Cotización</h2>
    <div class="doc-title-underline"></div>

    @if ($quote->esFormatoAnterior())
        {{-- Cotización capturada antes del cambio a conceptos fijos: se imprime su detalle libre. --}}
        <table class="grid" style="font-size:11px;">
            <tr style="background:#f1f7f6;">
                <th style="text-align:left;">Concepto</th>
                <th style="text-align:center;">Cantidad</th>
                <th style="text-align:right;">Precio unit.</th>
                <th style="text-align:right;">Importe</th>
            </tr>
            @foreach ($quote->items as $it)
                <tr>
                    <td>{{ $it->description }}</td>
                    <td style="text-align:center;" class="tabular-nums">{{ rtrim(rtrim(number_format($it->quantity, 2), '0'), '.') }}</td>
                    <td style="text-align:right;" class="tabular-nums">{{ $money($it->unit_price) }}</td>
                    <td style="text-align:right;" class="tabular-nums">{{ $money($it->line_total) }}</td>
                </tr>
            @endforeach
            <tr><td colspan="3" style="text-align:right;">Subtotal</td><td style="text-align:right;" class="tabular-nums">{{ $money($quote->subtotal) }}</td></tr>
            <tr><td colspan="3" style="text-align:right;">IVA ({{ $iva_pct }}%)</td><td style="text-align:right;" class="tabular-nums">{{ $money($quote->tax) }}</td></tr>
            <tr><td colspan="3" style="text-align:right; font-weight:bold;">Total</td><td style="text-align:right; font-weight:bold;" class="tabular-nums">{{ $money($quote->total) }}</td></tr>
        </table>
    @elseif ($quote->tieneDesgloseF2())
        {{-- F2 · Conceptos a PRECIO AL PACIENTE, SIEMPRE los cinco (aunque valgan cero: quien lee
             ve que sí se consideraron). Medicamentos sin IVA; el IVA se desglosa por tasa.
             🔴 La comisión va SUMADA al renglón de insumos, nunca como renglón aparte. --}}
        <table class="grid" style="font-size:11px;">
            <tr style="background:#f1f7f6;">
                <th style="text-align:left;">Concepto</th>
                <th style="text-align:right;">Importe</th>
            </tr>
            <tr>
                <td>Insumos y material</td>
                <td style="text-align:right;" class="tabular-nums">{{ $money($quote->insumosVisibles()) }}</td>
            </tr>
            <tr>
                <td>Medicamentos <span style="font-size:9px; color:#8a93a3;">(sin IVA)</span></td>
                <td style="text-align:right;" class="tabular-nums">{{ $money($quote->medications_total) }}</td>
            </tr>
            <tr>
                <td>Cargos hospitalarios <div style="font-size:9px; color:#8a93a3;">Uso de quirófano, equipo, monitoreo y recuperación.</div></td>
                <td style="text-align:right;" class="tabular-nums">{{ $money($quote->hospital_charges_total) }}</td>
            </tr>
            <tr>
                <td>Honorarios médicos</td>
                <td style="text-align:right;" class="tabular-nums">{{ $money($quote->doctor_fee) }}</td>
            </tr>
            <tr>
                <td>
                    Honorarios de anestesiología
                    @if ((float) $quote->anesthesia_fee === 0.0)
                        <div style="font-size:9px; color:#8a93a3;">Este procedimiento no requiere anestesiólogo.</div>
                    @endif
                </td>
                <td style="text-align:right;" class="tabular-nums">{{ $money($quote->anesthesia_fee) }}</td>
            </tr>
            <tr><td style="text-align:right;">Subtotal</td><td style="text-align:right;" class="tabular-nums">{{ $money($quote->subtotal) }}</td></tr>
            @forelse ($quote->tax_breakdown as $tb)
                <tr><td style="text-align:right;">IVA {{ \App\Support\Iva::label((float) $tb['rate']) }} <span style="font-size:9px; color:#8a93a3;">sobre {{ $money($tb['base']) }}</span></td><td style="text-align:right;" class="tabular-nums">{{ $money($tb['tax']) }}</td></tr>
            @empty
                <tr><td style="text-align:right;">IVA</td><td style="text-align:right;" class="tabular-nums">{{ $money($quote->tax) }}</td></tr>
            @endforelse
            @if (count($quote->tax_breakdown) > 1)
                <tr><td style="text-align:right;">IVA total</td><td style="text-align:right;" class="tabular-nums">{{ $money($quote->tax) }}</td></tr>
            @endif
            <tr><td style="text-align:right; font-weight:bold;">Total</td><td style="text-align:right; font-weight:bold;" class="tabular-nums">{{ $money($quote->total) }}</td></tr>
        </table>
    @else
        {{-- Formato anterior a F2 (sin medicamentos ni cargos; IVA único): igual que siempre.
             Los tres conceptos, SIEMPRE los tres. Anestesiología se imprime aunque valga cero:
             quien lee ve que sí se consideró. 🔴 La comisión va SUMADA al renglón de insumos,
             nunca como renglón aparte: ni la paciente ni el médico ven ese monto. --}}
        <table class="grid" style="font-size:11px;">
            <tr style="background:#f1f7f6;">
                <th style="text-align:left;">Concepto</th>
                <th style="text-align:right;">Importe</th>
            </tr>
            <tr>
                <td>Insumos y material del procedimiento</td>
                <td style="text-align:right;" class="tabular-nums">{{ $money($quote->insumosVisibles()) }}</td>
            </tr>
            <tr>
                <td>Honorarios médicos</td>
                <td style="text-align:right;" class="tabular-nums">{{ $money($quote->doctor_fee) }}</td>
            </tr>
            <tr>
                <td>
                    Honorarios de anestesiología
                    @if ((float) $quote->anesthesia_fee === 0.0)
                        <div style="font-size:9px; color:#8a93a3;">Este procedimiento no requiere anestesiólogo.</div>
                    @endif
                </td>
                <td style="text-align:right;" class="tabular-nums">{{ $money($quote->anesthesia_fee) }}</td>
            </tr>
            <tr><td style="text-align:right;">Subtotal</td><td style="text-align:right;" class="tabular-nums">{{ $money($quote->subtotal) }}</td></tr>
            <tr><td style="text-align:right;">IVA ({{ $iva_pct }}%)</td><td style="text-align:right;" class="tabular-nums">{{ $money($quote->tax) }}</td></tr>
            <tr><td style="text-align:right; font-weight:bold;">Total</td><td style="text-align:right; font-weight:bold;" class="tabular-nums">{{ $money($quote->total) }}</td></tr>
        </table>
    @endif

    @if ($quote->notes)
        <p style="font-size:10px; color:#5b6472; margin-top:12px;"><strong>Notas:</strong> {{ $quote->notes }}</p>
    @endif
    <p style="font-size:9px; color:#8a93a3; margin-top:10px;">Documento informativo sin valor fiscal. Precios sujetos a cambio una vez vencida la vigencia indicada. No constituye comprobante de pago ni CFDI.</p>

    <div style="margin-top:46px; text-align:center;">
        <div class="sig-line"></div>
        <p style="font-weight:bold; margin:0; font-size:12px;">{{ $quote->creator?->name ?? 'Atención a pacientes' }}</p>
        <p style="margin:0; font-size:10px; color:#5b6472;">Elaboró{{ $quote->branch?->name ? ' · ' . $quote->branch->name : '' }}</p>
    </div>
@endsection
