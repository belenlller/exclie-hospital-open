<!DOCTYPE html>
{{-- Reenvío del CFDI. Membrete por datos (ClinicIdentity), como todos los impresos. --}}
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Su factura</title>
</head>
<body style="margin:0; padding:0; background-color:#f8fafc; font-family:Helvetica,Arial,sans-serif; color:#0f172a;">
<table width="100%" cellpadding="0" cellspacing="0" style="background-color:#f8fafc; padding:24px 0;">
    <tr>
        <td align="center">
            <table width="560" cellpadding="0" cellspacing="0" style="background-color:#ffffff; border:1px solid #e2e8f0; border-radius:8px;">
                <tr>
                    <td style="padding:24px 32px; border-bottom:2px solid #2f5cc4;">
                        <div style="font-size:18px; font-weight:bold; color:#0f172a;">{{ $org->name }}</div>
                        @if ($org->contactLine())
                            <div style="font-size:11px; color:#64748b;">{{ $org->contactLine() }}</div>
                        @endif
                    </td>
                </tr>
                <tr>
                    <td style="padding:28px 32px; font-size:14px; line-height:1.6;">
                        <p style="margin:0 0 16px 0;">Estimado(a) <strong>{{ $clientName }}</strong>:</p>
                        <p style="margin:0 0 16px 0;">
                            Le enviamos su Comprobante Fiscal Digital por Internet (CFDI).
                            Adjunto encontrará el <strong>PDF</strong> y el <strong>XML</strong>, que es
                            el documento con validez fiscal ante el SAT.
                        </p>
                        <table cellpadding="0" cellspacing="0" style="font-size:13px; color:#334155;">
                            @if ($invoice->uuid)
                                <tr><td style="padding:2px 12px 2px 0; color:#64748b;">Folio fiscal</td><td>{{ $invoice->uuid }}</td></tr>
                            @endif
                            @if ($invoice->total !== null)
                                <tr><td style="padding:2px 12px 2px 0; color:#64748b;">Total</td><td>$ {{ number_format((float) $invoice->total, 2) }}</td></tr>
                            @endif
                            @if ($invoice->created_at)
                                <tr><td style="padding:2px 12px 2px 0; color:#64748b;">Emitida</td><td>{{ $invoice->created_at->format('d/m/Y') }}</td></tr>
                            @endif
                        </table>
                        <p style="margin:20px 0 0 0; font-size:12px; color:#64748b;">
                            Si detecta algún dato incorrecto, respóndanos este correo antes del cierre del mes
                            para poder cancelar y re-emitir.
                        </p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>
</table>
</body>
</html>
