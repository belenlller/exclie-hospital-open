<!DOCTYPE html>
{{-- Correo de entrega de resultados al paciente. Sobrio, sin gradientes (DESIGN-SYSTEM). --}}
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Resultados de su procedimiento</title>
</head>
<body style="margin: 0; padding: 0; background-color: #f8fafc; font-family: Helvetica, Arial, sans-serif; color: #0f172a;">
    <table width="100%" cellpadding="0" cellspacing="0" style="background-color: #f8fafc; padding: 24px 0;">
        <tr>
            <td align="center">
                <table width="560" cellpadding="0" cellspacing="0" style="background-color: #ffffff; border: 1px solid #e2e8f0; border-radius: 8px;">
                    <tr>
                        <td style="padding: 24px 32px; border-bottom: 2px solid #0d9488;">
                            {{-- Membrete del correo: la MISMA identidad que los impresos. --}}
                            @php $org = \App\Support\ClinicIdentity::current(); @endphp
                            <div style="font-size: 18px; font-weight: bold; color: #0f172a;">{{ $org->name }}</div>
                            @if (count($org->addressLines) || $org->phone)
                                <div style="font-size: 11px; color: #64748b;">{{ $org->contactLine() }}</div>
                            @endif
                        </td>
                    </tr>
                    <tr>
                        <td style="padding: 28px 32px; font-size: 14px; line-height: 1.6;">
                            <p style="margin: 0 0 16px 0;">Estimado(a) <strong>{{ $patientName }}</strong>:</p>
                            <p style="margin: 0 0 16px 0;">
                                Le compartimos los resultados de su procedimiento
                                <strong>{{ $studyTypeName }}</strong>
                                realizado el {{ \Carbon\Carbon::parse($studyDate)->format('d/m/Y') }}.
                                Encontrará el reporte completo en el documento PDF adjunto a este correo.
                            </p>
                            <p style="margin: 0 0 20px 0;">
                                También puede consultarlo en línea de forma segura mediante el siguiente enlace
                                (personal e intransferible, válido por 72 horas):
                            </p>
                            <table cellpadding="0" cellspacing="0" style="margin: 0 auto 20px auto;">
                                <tr>
                                    <td style="background-color: #0d9488; border-radius: 6px;">
                                        <a href="{{ $portalUrl }}" style="display: inline-block; padding: 11px 24px; color: #ffffff; font-size: 14px; font-weight: bold; text-decoration: none;">
                                            Ver mis resultados en línea
                                        </a>
                                    </td>
                                </tr>
                            </table>
                            <p style="margin: 0; font-size: 12px; color: #475569;">
                                Si tiene alguna duda sobre su resultado, acuda con su médico tratante.
                                Por favor no responda a este correo; fue generado automáticamente.
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding: 16px 32px; border-top: 1px solid #e2e8f0; font-size: 11px; color: #94a3b8;">
                            Este mensaje contiene información clínica confidencial dirigida únicamente a su destinatario
                            (LFPDPPP). Si lo recibió por error, elimínelo y notifique al remitente.
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
