<!DOCTYPE html>
{{-- Magic-link de acceso al portal de resultados solicitado por el paciente. Sobrio, sin gradientes (DESIGN-SYSTEM). --}}
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Tu enlace de acceso a resultados</title>
</head>
<body style="margin: 0; padding: 0; background-color: #f8fafc; font-family: Helvetica, Arial, sans-serif; color: #0f172a;">
    <table width="100%" cellpadding="0" cellspacing="0" style="background-color: #f8fafc; padding: 24px 0;">
        <tr>
            <td align="center">
                <table width="560" cellpadding="0" cellspacing="0" style="background-color: #ffffff; border: 1px solid #e2e8f0; border-radius: 8px;">
                    <tr>
                        <td style="padding: 24px 32px; border-bottom: 2px solid #0d9488;">
                            {{-- Identidad por datos: el correo sale a nombre de la clínica que lo manda. --}}
                            <div style="font-size: 18px; font-weight: bold; color: #0f172a;">{{ $orgName }}</div>
                            <div style="font-size: 11px; color: #0d9488; text-transform: uppercase; letter-spacing: 1px;">Cirugía Plástica Estética y Reconstructiva</div>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding: 28px 32px; font-size: 14px; line-height: 1.6;">
                            <p style="margin: 0 0 16px 0;">Estimado(a) <strong>{{ $patientName }}</strong>:</p>
                            <p style="margin: 0 0 16px 0;">
                                Recibimos una solicitud para acceder a tus resultados en el portal del
                                {{ $orgName }}. Ingresa de forma segura con el siguiente enlace
                                (personal e intransferible, válido hasta el
                                <strong>{{ $expiresAt->format('d/m/Y') }} a las {{ $expiresAt->format('H:i') }}</strong>):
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
                            <p style="margin: 0 0 16px 0; font-size: 12px; color: #475569;">
                                Si el botón no funciona, copia y pega esta dirección en tu navegador:<br>
                                <a href="{{ $portalUrl }}" style="color: #0d9488; word-break: break-all;">{{ $portalUrl }}</a>
                            </p>
                            <p style="margin: 0; font-size: 12px; color: #475569;">
                                Si tú no solicitaste este enlace, puedes ignorar este correo: nadie puede
                                acceder a tus resultados sin él. Por favor no respondas a este mensaje;
                                fue generado automáticamente.
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding: 16px 32px; border-top: 1px solid #e2e8f0; font-size: 11px; color: #94a3b8;">
                            Este mensaje contiene información confidencial dirigida únicamente a su destinatario
                            (LFPDPPP). Si lo recibiste por error, elimínalo y notifica al remitente.
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
