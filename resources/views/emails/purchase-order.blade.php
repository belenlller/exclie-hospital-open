<!DOCTYPE html>
{{-- Orden de compra al proveedor. Sobrio, sin gradientes (DESIGN-SYSTEM). --}}
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Orden de compra {{ $order->folio }}</title>
</head>
<body style="margin: 0; padding: 0; background-color: #f8fafc; font-family: Helvetica, Arial, sans-serif; color: #0f172a;">
    <table width="100%" cellpadding="0" cellspacing="0" style="background-color: #f8fafc; padding: 24px 0;">
        <tr>
            <td align="center">
                <table width="600" cellpadding="0" cellspacing="0" style="background-color: #ffffff; border: 1px solid #e2e8f0; border-radius: 8px;">
                    <tr>
                        <td style="padding: 24px 32px; border-bottom: 2px solid #0d9488;">
                            {{-- Membrete por DATOS: la misma identidad que los impresos. --}}
                            @php $org = \App\Support\ClinicIdentity::current(); @endphp
                            <div style="font-size: 18px; font-weight: bold; color: #0f172a;">{{ $org->name }}</div>
                            @if (count($org->addressLines) || $org->phone)
                                <div style="font-size: 11px; color: #64748b;">{{ $org->contactLine() }}</div>
                            @endif
                        </td>
                    </tr>
                    <tr>
                        <td style="padding: 28px 32px; font-size: 14px; line-height: 1.6;">
                            <p style="margin: 0 0 16px 0;">
                                Estimado(a) <strong>{{ $order->supplier?->name ?? 'proveedor' }}</strong>:
                            </p>
                            <p style="margin: 0 0 16px 0;">
                                Le enviamos la orden de compra <strong>{{ $order->folio }}</strong>,
                                autorizada el
                                {{ $order->authorized_at?->format('d/m/Y') ?? $order->order_date?->format('d/m/Y') }}.
                                @if ($order->expected_date)
                                    Fecha de entrega esperada: <strong>{{ $order->expected_date->format('d/m/Y') }}</strong>.
                                @endif
                            </p>

                            <table width="100%" cellpadding="6" cellspacing="0" style="border-collapse: collapse; font-size: 13px;">
                                <tr style="background-color: #f1f5f9;">
                                    <th align="left" style="border-bottom: 1px solid #e2e8f0;">Insumo</th>
                                    <th align="right" style="border-bottom: 1px solid #e2e8f0;">Cantidad</th>
                                    <th align="right" style="border-bottom: 1px solid #e2e8f0;">Precio unitario</th>
                                    <th align="right" style="border-bottom: 1px solid #e2e8f0;">Importe</th>
                                </tr>
                                @foreach ($items as $item)
                                    <tr>
                                        <td style="border-bottom: 1px solid #f1f5f9;">{{ $item->material?->name ?? '—' }}</td>
                                        <td align="right" style="border-bottom: 1px solid #f1f5f9;">
                                            {{ rtrim(rtrim(number_format((float) $item->quantity, 2, '.', ''), '0'), '.') }}
                                            {{ $item->material?->measure_unit }}
                                        </td>
                                        <td align="right" style="border-bottom: 1px solid #f1f5f9;">${{ number_format((float) $item->unit_cost, 2) }}</td>
                                        <td align="right" style="border-bottom: 1px solid #f1f5f9;">${{ number_format((float) $item->quantity * (float) $item->unit_cost, 2) }}</td>
                                    </tr>
                                @endforeach
                                <tr>
                                    <td colspan="3" align="right" style="font-weight: bold;">Total</td>
                                    <td align="right" style="font-weight: bold;">${{ number_format((float) $order->total, 2) }}</td>
                                </tr>
                            </table>

                            @if ($order->notes)
                                <p style="margin: 16px 0 0 0; font-size: 12px; color: #64748b;">{{ $order->notes }}</p>
                            @endif

                            <p style="margin: 20px 0 0 0; font-size: 12px; color: #64748b;">
                                Favor de facturar a nombre de los datos fiscales registrados y
                                referir el folio {{ $order->folio }} en la factura.
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding: 16px 32px; border-top: 1px solid #e2e8f0; font-size: 11px; color: #94a3b8;">
                            Este correo se generó desde el sistema de almacén de {{ $org->name }}.
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
