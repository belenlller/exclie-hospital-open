<!DOCTYPE html>
{{--
    Hoja membretada CLÍNICA de la institución — base reutilizable para TODOS los impresos del HIS.
    Renderizado con dompdf (layout con tablas, sin flex). Membrete + pie fijos en cada página.
    Marca: banda NAVY a todo lo ancho con el logo BLANCO de la instalación (config/brand.php) o,
    sin él, el nombre de la clínica en texto, + acentos AQUA.

    IDENTIDAD: `App\Support\ClinicIdentity` — LA MISMA fuente que `print/layout.blade.php`.
    Antes cada plantilla repetía la expresión a mano y ya habían derivado: esta hoja NO
    imprimía la licencia sanitaria COFEPRIS que la otra sí ponía, así que el mismo
    establecimiento decía dos cosas distintas según qué documento se imprimiera.

    Secciones del documento hijo: @section('doc_type'|'doc_folio'|'doc_date'|'content'|'foot_note')
--}}
@php
    $hideBranding = config('app.demo_hide_branding');
    $org = \App\Support\ClinicIdentity::current();
    $orgName = $org->name ?: \App\Support\Institution::neutralName();
    $logoWhite = \App\Support\Brand::path('logo_dark');
    $symbol = \App\Support\Brand::path('symbol');
    $hasLogo = ! $hideBranding && $logoWhite !== null;
@endphp
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>@yield('doc_type', 'Documento clínico') · {{ $orgName }}</title>
    <style>
        {{-- El pie creció: ahora el domicilio va en renglones y se imprime la licencia
             sanitaria. El margen inferior de página tiene que reservar ESE alto, o dompdf
             mete el contenido encima del pie fijo. --}}
        @page { margin: 168px 50px 128px 50px; }
        body { font-family:'Helvetica',Arial,sans-serif; color:#172a54; font-size:12px; line-height:1.55; margin:0; }

        /* Membrete: banda NAVY a todo lo ancho (full-bleed via posición negativa) */
        #membrete { position:fixed; top:-168px; left:-50px; right:-50px; height:128px; background:#1d4ed8; }
        .mb-inner { padding:30px 50px 0 50px; }
        .doc-type { font-size:14px; font-weight:bold; color:#ffffff; text-transform:uppercase; letter-spacing:.4px; }
        .doc-folio { font-size:11px; color:#8fb0ea; font-weight:bold; margin-top:4px; }
        .doc-date { font-size:9.5px; color:#aebfd4; margin-top:2px; }

        /* Pie fijo con acento aqua */
        #pie { position:fixed; bottom:-116px; left:0; right:0; height:98px; border-top:2px solid #8fb0ea; padding-top:8px; font-size:8.5px; color:#5b6472; }

        .label { font-weight:bold; color:#5b6472; font-size:9px; text-transform:uppercase; letter-spacing:.5px; }
        .patient-card { width:100%; border-collapse:collapse; margin-bottom:18px; }
        .patient-card td { padding:7px 11px; border:1px solid #d7deea; background-color:#f1f7f6; }
        .doc-title { font-size:16px; font-weight:bold; color:#172a54; text-transform:uppercase; text-align:center; margin:0 0 6px 0; letter-spacing:.5px; }
        .doc-title-underline { width:64px; height:3px; background:#8fb0ea; margin:0 auto 16px; }
        .section-body { text-align:justify; font-size:12.5px; color:#1e293b; }
        /* Ancho RELATIVO a su celda. Con 260px fijos, las hojas de TRES firmas en una fila
           (consentimiento, hoja de ingreso) sumaban 780px + rellenos y empujaban la tabla
           fuera de la carta: el encabezado salía cortado y el texto truncado. */
        .sig-line { width:100%; max-width:260px; border-bottom:1px solid #5b6472; margin:24px auto 8px auto; }
    </style>
    @yield('extra_styles')
</head>
<body>

    <!-- Membrete — banda navy + logo blanco grande (fijo) -->
    <div id="membrete">
        <div class="mb-inner">
            <table width="100%" style="border-collapse: collapse;">
                <tr>
                    <td style="vertical-align: middle;">
                        @if ($hasLogo)
                            <img src="{{ $logoWhite }}" style="height:60px;" alt="{{ $orgName }}">
                        @else
                            <div style="font-size:17px; font-weight:bold; color:#ffffff;">{{ $orgName }}</div>
                        @endif
                    </td>
                    <td style="vertical-align: middle; text-align: right;">
                        <div class="doc-type">@yield('doc_type', 'Documento clínico')</div>
                        @hasSection('doc_folio')<div class="doc-folio">Folio interno: @yield('doc_folio')</div>@endif
                        @hasSection('doc_date')<div class="doc-date">@yield('doc_date')</div>@endif
                    </td>
                </tr>
            </table>
        </div>
    </div>

    <!-- Pie (fijo) -->
    <div id="pie">
        <table width="100%" style="border-collapse: collapse;">
            <tr>
                <td style="vertical-align: middle;">
                    @hasSection('foot_note')
                        @yield('foot_note')
                    @else
                        <div style="color:#8a93a3;">Documento clínico oficial generado electrónicamente conforme a la NOM-004-SSA3-2012 del Expediente Clínico.</div>
                    @endif
                    <div style="margin-top:4px; color:#2f5cc4; font-weight:bold;">{{ $orgName }}</div>
                    @foreach ($org->addressLines as $line)
                        <div style="color:#8a93a3;">{{ $line }}</div>
                    @endforeach
                    @if ($org->phone || $org->email)
                        <div style="color:#8a93a3;">{{ implode(' · ', array_filter([$org->phone ? 'Tel. ' . $org->phone : null, $org->email])) }}</div>
                    @endif
                    @if ($org->license)
                        <div style="color:#172a54; font-weight:bold;">COFEPRIS Licencia Sanitaria No. {{ $org->license }}</div>
                    @endif
                </td>
                <td style="width:42px; text-align:right; vertical-align:middle;">
                    @if (! $hideBranding && $symbol !== null)
                        <img src="{{ $symbol }}" style="height:34px;" alt="">
                    @endif
                </td>
            </tr>
        </table>
    </div>

    @yield('content')

</body>
</html>
