{{--
    TARJETA CLIENTE FRECUENTE — imprimible, tamaño CR-80 (85.6 × 54 mm).

    NO usa `print/layout.blade.php`: esa es la hoja membretada tamaño carta, con
    membrete y pie que se REPITEN por hoja. Esto es un plástico de 85.6 × 54 mm y su
    `@page` tiene que fijar ESE tamaño, no el de una hoja.

    Se imprime desde el NAVEGADOR (no dompdf) porque la tarjeta sale en una impresora
    de credenciales y solo el diálogo del navegador deja elegirla, con márgenes
    «Ninguno» y escala 100 %.

    IDENTIDAD: el nombre del establecimiento tal como lo declara Config. Facturación
    (`Emisor`), la MISMA fuente que la hoja membretada, en TEXTO. Sin logo a propósito:
    un logo ajeno impreso en plástico no se corrige después.

    ─────────────────────────────────────────────────────────────────────────────
    QR AL PORTAL PÚBLICO (desde el 02-sep-2026), y sólo a su URL pública.

    Un QR con TOKEN no puede ir impreso: la tarjeta vive en una cartera, se fotografía y
    se pierde, y un impreso no caduca. Desde el portal la paciente pide su propio enlace
    con su correo, que sí caduca. Y un QR al acceso del personal no le serviría de nada.
    Hay prueba que amarra que nada de lo impreso lleve un token.

    Si el portal no existiera (este mismo código sirve de base a los sistemas hermanos),
    el QR simplemente no se dibuja y el código de barras recupera la franja completa.

    SIN FECHA DE NACIMIENTO: en el legacy iba rotulada «(Contraseña)» porque el portal
    se abría con expediente + fecha de nacimiento. Portar el diseño no incluye portar
    su debilidad; aquí ese dato no habilita nada y solo pondría PHI en un plástico que
    se pierde. Hay prueba que la busca en tres formatos.
    ─────────────────────────────────────────────────────────────────────────────
--}}
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<title>Tarjeta Cliente Frecuente — expediente {{ $patient->id }}</title>
<meta name="robots" content="noindex,nofollow">
<style>
    @page { size: 85.6mm 54mm; margin: 0; }

    :root {
        --navy:#1d4ed8; --navy-text:#1b3556; --aqua:#8fb0ea; --green:#2f5cc4;
        --muted:#5b6472; --line:#d7deea;
    }
    * { margin: 0; padding: 0; box-sizing: border-box; }
    body {
        background: #e9edf2;
        font-family: 'Figtree', 'Segoe UI', system-ui, -apple-system, Arial, sans-serif;
        color: var(--navy-text);
        -webkit-print-color-adjust: exact;
        print-color-adjust: exact;
    }

    /* ── barra de pantalla (no se imprime) ── */
    .ui { max-width: 132mm; margin: 0 auto; padding: 16px; }
    .ui h1 { font-size: 17px; color: var(--navy); margin-bottom: 4px; }
    .ui p  { font-size: 13px; color: var(--muted); margin-bottom: 12px; }
    .btn {
        border: none; border-radius: 9px; padding: 10px 18px;
        font-size: 14px; font-weight: 700; cursor: pointer; font-family: inherit;
    }
    .btn-print { background: var(--green); color: #fff; }
    .btn-print:hover { background: #0f6d5f; }
    .btn-back { background: #e3e7ea; color: var(--navy-text); text-decoration: none;
                display: inline-block; margin-left: 6px; }
    .nota { font-size: 12px; color: var(--muted); margin-top: 10px; line-height: 1.55; }
    .saldo { display: inline-block; background: #eaf5f3; color: var(--green);
             border-radius: 12px; padding: 3px 12px; font-size: 12px; font-weight: 700; }

    .previewwrap { margin-top: 14px; }
    .previewwrap .card { box-shadow: 0 6px 20px rgba(20,42,74,.22); }

    /* ── LA TARJETA ── */
    .card {
        width: 85.6mm; height: 54mm; position: relative; overflow: hidden;
        background: linear-gradient(135deg, #f7fbfa 0%, #e8f2f0 55%, #dcebe8 100%);
        color: var(--navy-text);
    }
    /* Franja de acento del lado corto (el navy de la casa). */
    .edge { position: absolute; left: 0; top: 0; bottom: 0; width: 1.4mm;
            background: linear-gradient(180deg, var(--aqua), var(--green)); }

    .marca { position: absolute; top: 3.4mm; left: 4.6mm; right: 4mm; }
    .marca .org { font-size: 9.2pt; font-weight: 800; letter-spacing: .1px; line-height: 1.1;
                  color: var(--navy); }
    .marca .sub { font-size: 6.2pt; color: var(--green); font-weight: 700;
                  text-transform: uppercase; letter-spacing: .8px; margin-top: .6mm; }

    .datos { position: absolute; top: 13.2mm; left: 4.6mm; right: 4mm; line-height: 1.34; }
    .datos .n { font-size: 9.2pt; font-weight: 800; letter-spacing: .1px; }
    .datos .l { font-size: 7.6pt; margin-top: .6mm; }
    .datos .l b { font-weight: 700; }
    .datos .exp { font-family: 'Consolas', 'Menlo', monospace; font-size: 11pt;
                  font-weight: 800; letter-spacing: 1.2px; }

    /* Sin QR, el código de barras se lleva la franja central completa: más ancho de
       módulo = lectura más tolerante en ventanilla. */
    .mid { position: absolute; top: 27mm; left: 4.6mm; right: 4mm; height: 17mm;
           display: flex; align-items: center; gap: 3mm; }
    .bcbox { text-align: center; }
    .bcbox img { width: 42mm; height: 11mm; display: block; background: #fff; }
    /* Con QR al lado, el código de barras cede ancho: sigue siendo legible a 34 mm con
       módulo de 2 px, que es lo que pistolea ventanilla. */
    .mid:has(.qrbox) .bcbox img { width: 34mm; }
    .qrbox { text-align: center; }
    .qrbox img { width: 13mm; height: 13mm; display: block; background: #fff; }
    .bcbox .cap { font-size: 5.8pt; font-weight: 700; margin-top: .4mm; letter-spacing: .4px; }
    .legend { flex: 1; font-size: 6.6pt; font-weight: 700; line-height: 1.3;
              color: var(--green); text-transform: uppercase; letter-spacing: .4px; }

    .foot { position: absolute; bottom: 2mm; left: 4.6mm; right: 4mm;
            display: flex; align-items: flex-end; justify-content: space-between; }
    .foot .t { font-size: 7.2pt; font-weight: 800; }
    .foot .s { font-size: 5.6pt; color: var(--muted); text-align: right; line-height: 1.35; }

    @media print {
        body { background: #fff; }
        .ui { display: none !important; }
        .previewwrap { margin: 0; }
        /* SIN salto de página forzado. El diseño de origen era de DOS caras y arrastraba
           un «page-break-after always» que, con una sola cara, produce una segunda página
           EN BLANCO; si la credencialera quedó en dúplex, esa página en blanco se convierte
           en el FRENTE del plástico (defecto reportado en CR el 26-ago-2026). La nota de
           pantalla lo advierte y hay prueba que busca la DECLARACIÓN —propiedad + dos
           puntos— para que no vuelva; por eso aquí se nombra SIN los dos puntos: escribirla
           completa, aunque sea en un comentario, dejaría ciega a esa prueba. */
        .previewwrap .card { box-shadow: none; border-radius: 0; page-break-inside: avoid; }
    }
</style>
</head>
<body>

<div class="ui">
    <h1>Tarjeta Cliente Frecuente</h1>
    <p>
        {{ $patient->full_name }}
        &nbsp;·&nbsp; Expediente <strong>{{ $patient->id }}</strong>
        &nbsp;·&nbsp; <span class="saldo">{{ number_format($balance, 2) }} pts</span>
    </p>
    <button type="button" class="btn btn-print" data-accion="imprimir">Imprimir tarjeta</button>
    <a class="btn btn-back" href="{{ url('/patients/'.$patient->id.'/expediente') }}">Volver al expediente</a>
    <div class="nota">
        En el diálogo de impresión elige la impresora de credenciales, márgenes
        <strong>Ninguno</strong> y escala <strong>100 %</strong>. Sale <strong>una cara</strong>
        (el diseño no tiene reverso). Verifica con una regla que mida
        <strong>85.6 × 54 mm</strong>.<br>
        <strong>La impresora debe estar en modo UNA CARA:</strong> si el driver quedó en dos
        caras (dúplex), la tarjeta sale con el frente en blanco — desactiva
        «Print on both sides / Dual side» en las preferencias de impresión.
    </div>
</div>

<div class="previewwrap">
    <div class="card">
        <div class="edge"></div>

        <div class="marca">
            <div class="org">{{ $orgName }}</div>
            <div class="sub">Programa Cliente Frecuente</div>
        </div>

        <div class="datos">
            <div class="n">{{ $patient->full_name }}</div>
            <div class="l"><b>No. de expediente</b></div>
            <div class="exp">{{ $patient->id }}</div>
            {{-- A PROPÓSITO no se imprime la fecha de nacimiento (ver cabecera). --}}
        </div>

        <div class="mid">
            <div class="bcbox">
                <img src="{{ $barcode }}" alt="Código de barras del expediente">
                <div class="cap">NO. DE EXPEDIENTE</div>
            </div>
            @if (! empty($portalQr))
                <div class="qrbox">
                    <img src="{{ $portalQr }}" alt="Código QR del portal de resultados">
                    <div class="cap">MIS RESULTADOS</div>
                </div>
            @endif
            <div class="legend">
                Presenta esta tarjeta<br>en recepción para<br>acumular y canjear
            </div>
        </div>

        <div class="foot">
            <div class="t">Tarjeta Cliente Frecuente</div>
            <div class="s">
                1 punto = $1.00
                @if ($orgPhone)<br>Tel. {{ $orgPhone }}@endif
            </div>
        </div>
    </div>
</div>

{{-- Sin onclick en línea: la CSP (B1) solo deja correr scripts con el nonce de la petición. --}}
<script nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">
    document.querySelectorAll('[data-accion="imprimir"]').forEach((b) => b.addEventListener('click', () => window.print()));
</script>
</body>
</html>
