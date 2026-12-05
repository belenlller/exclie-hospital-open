{{--
    LIBRO DE CONTROL DE MEDICAMENTOS CONTROLADOS (COFEPRIS) — el impreso.

    Fracciones I, II y III del art. 226 de la Ley General de Salud: estupefacientes y
    psicotrópicos. Son las únicas que exigen libro de control, y es lo único que sale aquí.

    FORMATO DE LIBRO, no de reporte: una sección por medicamento, renglones CONSECUTIVOS en
    orden de fecha, columna de SALDO en cada renglón y totales al pie de cada sección. Un
    listado sin saldo corriente no es un libro de control — el saldo es lo que permite que un
    inspector siga el hilo renglón por renglón y lo compare contra la existencia física.

    Membrete: `print.layout`, que resuelve la identidad con `App\Support\ClinicIdentity`
    (fuente única). Ni un dato de marca escrito aquí.

    El controlador deja `AuditLog` de CADA impresión: es un documento que SALE del sistema con
    nombres de pacientes y medicamentos controlados, mismo criterio que el registro de jornada
    del art. 132 LFT.

    ⚠️ HONESTIDAD DE FORMATO. Este impreso lleva lo que el sistema PUEDE sostener: fecha,
    paciente, médico con cédula, medicamento con fracción y presentación, cantidad, folio de
    receta y existencia resultante. El formato oficial en papel de la clínica puede pedir
    columnas adicionales; se rotula al pie como pendiente de confirmar, en vez de inventarlas.
--}}
@extends('print.layout')

@section('doc_type', 'Libro de control de medicamentos controlados')
@section('doc_folio_label', 'Alcance')
@section('doc_folio', $material?->name ?? ($fraction ? 'Fracción ' . $fraction : 'Todas las sustancias controladas'))
@section('doc_date', 'Periodo: ' . $desde . ' — ' . $hasta . ($branch ? ' · ' . $branch->name : ''))

@section('extra_styles')
<style>
    .libro { width:100%; border-collapse:collapse; font-size:9.5px; }
    .libro th, .libro td { border:1px solid var(--line); padding:3px 5px; text-align:left; vertical-align:top; }
    .libro th { background:var(--mint); font-size:8px; text-transform:uppercase; letter-spacing:.4px; color:var(--muted); }
    .libro td.num { text-align:right; font-variant-numeric:tabular-nums; }
    .libro td.saldo { text-align:right; font-variant-numeric:tabular-nums; font-weight:700; background:#f8fafc; }
    .libro tr.totales td { font-weight:700; background:#f1f5f9; }
    .sustancia { page-break-inside:avoid; margin-bottom:18px; }
    .sustancia h3 { font-size:12.5px; color:var(--navy-text); margin:0 0 2px; }
    .sustancia .meta { font-size:9px; color:var(--muted); margin-bottom:5px; }
    .mov-prescripcion { color:#0369a1; font-weight:600; }
    .mov-salida { color:#b42318; font-weight:600; }
    .mov-entrada { color:#2f5cc4; font-weight:600; }
    .nota-legal { margin-top:12px; font-size:8.5px; color:var(--muted); text-align:justify; }
    .pendiente { margin-top:8px; font-size:8.5px; color:var(--muted); border-left:3px solid var(--aqua); padding-left:8px; }
    .cierre { margin-top:26px; display:flex; gap:40px; justify-content:space-around; text-align:center; font-size:9px; color:var(--muted); }
    .cierre .linea { border-top:1px solid var(--muted); padding-top:4px; width:6.5cm; }
</style>
@endsection

@section('content')
    <h2 class="doc-title">Libro de control de estupefacientes y psicotrópicos</h2>
    <div class="doc-title-underline"></div>

    @foreach ($bloques as $bloque)
        <div class="sustancia">
            <h3>{{ $bloque['material'] }}</h3>
            <div class="meta">
                {{ $bloque['fraction'] }}
                @if ($bloque['presentation']) · {{ $bloque['presentation'] }} @endif
            </div>

            <table class="libro">
                <thead>
                    <tr>
                        <th style="width:1.1cm;">Núm.</th>
                        <th style="width:2.1cm;">Fecha</th>
                        <th>Paciente</th>
                        <th>Médico que prescribe</th>
                        <th style="width:2.2cm;">Cédula</th>
                        <th style="width:2.4cm;">Folio receta</th>
                        <th style="width:2.4cm;">Movimiento</th>
                        <th style="width:1.7cm; text-align:right;">Cantidad</th>
                        <th style="width:1.9cm; text-align:right;">Existencia</th>
                    </tr>
                </thead>
                <tbody>
                    {{-- Renglones CONSECUTIVOS: el número de renglón es del libro, no del id
                         de la base de datos, que no significa nada para quien revisa. --}}
                    @foreach ($bloque['rows'] as $i => $row)
                        <tr>
                            <td class="num">{{ $i + 1 }}</td>
                            {{-- Fecha y hora formateadas EN SERVIDOR, zona de la aplicación. --}}
                            <td>{{ $row->occurred_at?->format('d/m/Y') }}<br><span style="color:#8a93a3;">{{ $row->occurred_at?->format('H:i') }}</span></td>
                            <td>{{ $row->patient_name ?: '—' }}</td>
                            <td>{{ $row->prescriber_name ?: '—' }}</td>
                            <td>{{ $row->prescriber_license ?: '—' }}</td>
                            <td>{{ $row->folio ?: '—' }}</td>
                            <td class="mov-{{ $row->movement }}">{{ $row->movementLabel() }}</td>
                            <td class="num">{{ rtrim(rtrim(number_format((float) $row->quantity, 2, '.', ''), '0'), '.') }}</td>
                            <td class="saldo">{{ rtrim(rtrim(number_format((float) $row->balance_after, 2, '.', ''), '0'), '.') }}</td>
                        </tr>
                    @endforeach
                    <tr class="totales">
                        <td colspan="7">Totales del periodo</td>
                        <td class="num">
                            P {{ $bloque['totales']['prescrito'] }} ·
                            S {{ $bloque['totales']['salidas'] }} ·
                            E {{ $bloque['totales']['entradas'] }}
                        </td>
                        <td class="saldo">{{ $bloque['totales']['saldo_final'] ?? '—' }}</td>
                    </tr>
                </tbody>
            </table>
        </div>
    @endforeach

    @if ($sinMovimientos)
        <p style="font-size:11px; color:#5b6472;">
            Sin movimientos de medicamentos controlados en el periodo seleccionado.
        </p>
    @endif

    <p class="nota-legal">
        Libro de control de estupefacientes y psicotrópicos (fracciones I, II y III del artículo 226
        de la Ley General de Salud). Los renglones se generan automáticamente al finalizar una receta
        con medicamento controlado y al registrarse el movimiento de almacén correspondiente; el
        sistema no permite capturar, editar ni eliminar asientos a mano. La columna de existencia es
        la que dejó el movimiento de inventario, no un cálculo aparte.
        Generado el {{ $generado }}.
    </p>

    {{-- Lo que NO se inventa: si la clínica usa un formato oficial con más columnas o con un
         encabezado distinto, se captura cuando lo entregue. Rellenarlo con algo plausible es
         peor que dejarlo señalado. --}}
    <p class="pendiente">
        <strong>Pendiente de confirmar con la clínica:</strong> si la unidad lleva el libro en un
        formato oficial preimpreso con columnas adicionales (p. ej. número de libro, sello de la
        Secretaría de Salud o firma del responsable sanitario por hoja), indíquelo para reproducirlo.
        Este impreso contiene los datos que el sistema puede sostener con su propio registro.
    </p>

    <div class="cierre">
        <div class="linea">Responsable sanitario</div>
        <div class="linea">Responsable del almacén / farmacia</div>
    </div>
@endsection

@section('foot_note')
    <div class="legal">Libro de control de estupefacientes y psicotrópicos · art. 226 de la Ley General de Salud (fracciones I–III).</div>
@endsection
