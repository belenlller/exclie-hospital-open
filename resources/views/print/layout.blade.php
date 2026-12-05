<!DOCTYPE html>
{{--
    Hoja membretada CLÍNICA de la institución — base HTML REUTILIZABLE para TODOS los impresos del HIS
    (recibos, notas Qx, anestesia, consentimientos, kárdex, recetas, etc.).
    Se imprime desde el NAVEGADOR (window.print + @media print) → CSS moderno completo.

    En PANTALLA el membrete/pie van en flujo normal (se ven completos bajo la barra de acciones).
    Al IMPRIMIR pasan a `position:fixed` para REPETIRSE en cada hoja (Chrome).

    IDENTIDAD: `App\Support\ClinicIdentity` — la ÚNICA fuente del membrete en todo el sistema
    (Configuración → Datos de la empresa, con el emisor fiscal como respaldo campo a campo).
    Ni un dato de marca escrito aquí: es lo que deja abrir este repo como demo.
    Secciones del documento hijo: @section('doc_type'|'doc_folio'|'doc_date'|'content'|'foot_note').
--}}
@php
    $hideBranding = config('app.demo_hide_branding');
    $org = \App\Support\ClinicIdentity::current();
    // Sin nombre capturado (ni en Configuración ni en el emisor): el neutro, nunca una banda muda.
    $orgName = $org->name ?: \App\Support\Institution::neutralName();
    // Licencia sanitaria COFEPRIS del establecimiento: obligatoria en el pie de todo impreso
    // del establecimiento (así están los formatos oficiales en papel). Dato, no pre-impreso.

    // Folio opaco + QR trazable. Se emite AQUÍ, en el embudo único, para que ningún
    // impreso pueda salir sin él. Las secciones del hijo ya están capturadas cuando se pinta
    // el layout, así que la huella es la del cuerpo tal como sale en esta hoja.
    $trace = app(\App\Services\PrintTraceService::class)->issue(
        $__env->yieldContent('doc_type', 'Documento clínico'),
        $__env->yieldContent('content'),
    );
    $traceUrl = route('prints.verify', $trace->code);
@endphp
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('doc_type', 'Documento clínico') · {{ $orgName }}</title>
    <style>
        :root {
            --navy:#1d4ed8; --navy-text:#172a54; --aqua:#8fb0ea; --green:#2f5cc4;
            --muted:#5b6472; --subtle:#8a93a3; --line:#d7deea; --mint:#f1f7f6;
        }
        * { box-sizing:border-box; }
        html, body { margin:0; padding:0; }
        body {
            font-family:'Figtree','Segoe UI',system-ui,-apple-system,Arial,sans-serif;
            color:var(--navy-text); font-size:12px; line-height:1.55;
            background:#e9edf2; -webkit-print-color-adjust:exact; print-color-adjust:exact;
        }

        /* Barra de acciones (solo pantalla) */
        .toolbar {
            position:sticky; top:0; z-index:50; display:flex; gap:10px; justify-content:flex-end;
            padding:12px 18px; background:#ffffff; border-bottom:1px solid var(--line);
        }
        .btn { font:inherit; font-size:13px; font-weight:600; border-radius:9px; padding:9px 16px; cursor:pointer; border:1px solid var(--line); }
        .btn-primary { background:var(--green); color:#fff; border-color:var(--green); }
        .btn-ghost { background:#fff; color:var(--navy-text); }

        /* La hoja */
        .sheet { width:21.59cm; margin:18px auto; background:#fff; box-shadow:0 6px 24px rgba(20,42,74,.12); overflow:hidden; }
        /* Tabla contenedora: thead = membrete, tfoot = pie. Chrome los repite en cada hoja. */
        .doc { width:100%; border-collapse:collapse; }
        .doc > thead > tr > td, .doc > tbody > tr > td, .doc > tfoot > tr > td { padding:0; border:0; }

        /* Membrete (banda navy + logo blanco) */
        .ph { background:var(--navy); padding:0 1.5cm; height:2.7cm; }
        .ph-grid { display:flex; align-items:center; justify-content:space-between; height:100%; }
        .ph img { height:1.6cm; display:block; }
        .ph .ph-org { font-size:17px; font-weight:700; color:#fff; letter-spacing:.3px; max-width:11cm; }
        .ph .doc-type { font-size:14px; font-weight:700; color:#fff; text-transform:uppercase; letter-spacing:.4px; text-align:right; }
        .ph .doc-folio { font-size:11px; font-weight:700; color:var(--aqua); margin-top:3px; text-align:right; }
        .ph .doc-date { font-size:9.5px; color:#aebfd4; margin-top:2px; text-align:right; }

        /* Cuerpo */
        .body-pad { padding:1.1cm 1.5cm 1.2cm; }

        /* Pie */
        .pf { border-top:2px solid var(--aqua); padding:10px 1.5cm 14px; }
        .pf-grid { display:flex; align-items:center; justify-content:space-between; gap:14px; font-size:8.5px; color:var(--muted); }
        .pf .org { color:var(--green); font-weight:700; margin-top:3px; }
        .pf .legal { color:var(--subtle); }
        .pf .license { color:var(--navy-text); font-weight:700; letter-spacing:.2px; margin-top:2px; }
        .pf img { height:0.95cm; }
        .pf .trace { display:flex; align-items:center; gap:8px; text-align:right; font-size:7.5px; color:var(--muted); }
        .pf .trace img { height:1.5cm; width:1.5cm; }
        .pf .trace .code { font-size:9px; font-weight:700; color:var(--navy-text); letter-spacing:.6px; }

        /* Utilidades de contenido compartidas */
        .label { font-weight:700; color:var(--muted); font-size:9px; text-transform:uppercase; letter-spacing:.5px; }
        .section-body { text-align:justify; font-size:12.5px; color:#1e293b; }
        .doc-title { font-size:16px; font-weight:700; color:var(--navy-text); text-transform:uppercase; text-align:center; letter-spacing:.5px; margin:0 0 6px; }
        .doc-title-underline { width:64px; height:3px; background:var(--aqua); margin:0 auto 16px; border-radius:2px; }
        .patient-card { width:100%; border-collapse:collapse; margin-bottom:18px; }
        .patient-card td { padding:7px 11px; border:1px solid var(--line); background:var(--mint); }
        table.grid { width:100%; border-collapse:collapse; }
        table.grid td, table.grid th { border:1px solid var(--line); padding:6px 9px; }
        /* Ancho RELATIVO a su celda. Con 260px fijos, las hojas de TRES firmas en una fila
           (consentimiento, hoja de ingreso) sumaban 780px + rellenos y empujaban la tabla
           fuera de la carta: el encabezado salía cortado y el texto truncado. */
        .sig-line { width:100%; max-width:260px; border-bottom:1px solid var(--muted); margin:24px auto 8px; }
        /* Aviso de formato en blanco (documento sin captura) + renglones para llenar a mano. */
        .blank-banner {
            border:1px dashed var(--muted); border-left:3px solid var(--aqua); border-radius:4px;
            background:var(--mint); padding:7px 11px; margin-bottom:14px; font-size:10px; color:var(--muted);
        }
        .blank-line { border-bottom:1px solid var(--line); height:1.05cm; }
        .blank-line:last-child { border-bottom:1px solid var(--line); }
        .mt-sig { margin-top:46px; text-align:center; }

        @media print {
            body { background:#fff; }
            .no-print { display:none !important; }
            /* Márgenes REALES de página: Chrome los reserva en TODAS las hojas y coloca ahí el
               membrete y el pie fijos. Con `margin:0` + padding en el cuerpo, el espacio solo
               existía en la primera hoja: de la segunda en adelante el contenido se metía debajo
               del membrete y salía cortado (reportado en revisión, 3-ago-2026). */
            @page { size:letter; margin:0; }
            .sheet { width:auto; margin:0; box-shadow:none; overflow:visible; }
            /* thead/tfoot ya ocupan su espacio en cada hoja: el cuerpo solo necesita respiro. */
            .body-pad { padding:.75cm 1.5cm 1cm; }
            .doc > thead { display:table-header-group; }
            .doc > tfoot { display:table-footer-group; }
        }
    </style>
    @yield('extra_styles')
</head>
<body>
    <div class="toolbar no-print">
        <button type="button" class="btn btn-ghost" data-accion="cerrar">Cerrar</button>
        <button type="button" class="btn btn-primary" data-accion="imprimir">Imprimir</button>
    </div>

    {{--
        La hoja es una TABLA con thead/tfoot: es la única forma fiable de que Chrome repita
        membrete y pie en TODAS las páginas al imprimir. Con `position:fixed` el espacio solo
        se reservaba en la primera hoja y de la segunda en adelante el contenido quedaba
        debajo del membrete, cortado.
    --}}
    <div class="sheet">
      <table class="doc">
      <thead><tr><td>
        <!-- Membrete -->
        <div class="ph">
            <div class="ph-grid">
                {{--
                    El logotipo es un archivo del despliegue; el NOMBRE es un dato. Si la
                    instalación no trae logo (demo o white-label), el membrete rotula el
                    nombre en texto: una banda vacía no identifica al establecimiento.
                --}}
                @if ($hideBranding || ! \App\Support\Brand::url('logo_dark'))
                    <div class="ph-org">{{ $orgName }}</div>
                @else
                    <img src="{{ asset(\App\Support\Brand::url('logo_dark')) }}" alt="{{ $orgName }}">
                @endif
                <div>
                    <div class="doc-type">@yield('doc_type', 'Documento clínico')</div>
                    {{-- `doc_folio` lleva el folio del expediente en los documentos de una
                         paciente, y el ALCANCE en los que resumen un periodo (libro de
                         controlados, bitácoras). Decir «Folio interno: Todas las áreas» era
                         una etiqueta que no correspondía al dato; ahora el documento
                         elige su rótulo con `doc_folio_label`. --}}
                    @hasSection('doc_folio')<div class="doc-folio">@yield('doc_folio_label', 'Folio interno'): @yield('doc_folio')</div>@endif
                    @hasSection('doc_date')<div class="doc-date">@yield('doc_date')</div>@endif
                </div>
            </div>
        </div>
      </td></tr></thead>

      <tbody><tr><td>
        <!-- Cuerpo -->
        <div class="body-pad">
            {{--
                Formato en blanco: el procedimiento todavía no tiene capturado este documento.
                Se imprime igual (membrete + campos vacíos) para llenarlo a mano y digitalizarlo
                al expediente; antes esto devolvía un 404 crudo y dejaba a piso sin su formato.
            --}}
            @if ($isBlank ?? false)
                <div class="blank-banner">
                    <strong>Formato en blanco.</strong> Este documento aún no tiene captura en el expediente
                    electrónico. Llénese a mano y digitalícese al expediente del paciente.
                </div>
            @endif
            @yield('content')
        </div>
      </td></tr></tbody>

      <tfoot><tr><td>
        <!-- Pie -->
        <div class="pf">
            <div class="pf-grid">
                <div>
                    @hasSection('foot_note')
                        @yield('foot_note')
                    @else
                        <div class="legal">Documento clínico oficial generado electrónicamente conforme a la NOM-004-SSA3-2012 del Expediente Clínico.</div>
                    @endif
                    {{--
                        El domicilio va en SUS renglones, no aplastado en una línea: así se lee
                        en papel y así lo entregó la clínica (referencia · calle e interior ·
                        colonia/C.P./ciudad). Antes era un `implode(', ')` de todo junto y el
                        interior del domicilio ni siquiera se concatenaba.
                    --}}
                    <div class="org">{{ $orgName }}</div>
                    @foreach ($org->addressLines as $line)
                        <div class="legal">{{ $line }}</div>
                    @endforeach
                    @if ($org->phone || $org->email)
                        <div class="legal">{{ implode(' · ', array_filter([$org->phone ? 'Tel. ' . $org->phone : null, $org->email])) }}</div>
                    @endif
                    @if ($org->license)
                        <div class="license">COFEPRIS Licencia Sanitaria No. {{ $org->license }}</div>
                    @endif
                </div>
                <div class="trace">
                    <div>
                        <div>Verificación</div>
                        <div class="code" data-print-code="{{ $trace->code }}">{{ $trace->displayCode() }}</div>
                        <div>Escanee el código para validar</div>
                    </div>
                    <img src="{{ app(\App\Services\QrCodeService::class)->dataUri($traceUrl, 120) }}" alt="QR de verificación">
                    @if (! $hideBranding && \App\Support\Brand::url('symbol'))
                        <img src="{{ asset(\App\Support\Brand::url('symbol')) }}" alt="" style="height:0.95cm;width:auto">
                    @endif
                </div>
            </div>
        </div>
      </td></tr></tfoot>
      </table>
    </div>

    {{-- Sin onclick en línea: la CSP (B1) solo deja correr scripts con el nonce de la petición. --}}
    <script nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">
        document.querySelectorAll('[data-accion="cerrar"]').forEach((b) => b.addEventListener('click', () => window.close()));
        document.querySelectorAll('[data-accion="imprimir"]').forEach((b) => b.addEventListener('click', () => window.print()));
        @if(request('print'))window.addEventListener('load', () => setTimeout(() => window.print(), 350));@endif
    </script>
</body>
</html>
