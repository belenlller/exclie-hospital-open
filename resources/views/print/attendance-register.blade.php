{{--
    REGISTRO DE JORNADA LABORAL — el documento que la autoridad puede pedir.

    El art. 132 de la LFT reformado (DOF 3-mar-2026) obliga a llevar registro
    ELECTRÓNICO de la jornada —hora de inicio y de fin— y a entregarlo cuando la
    autoridad lo requiera. Esta hoja ES esa entrega: membretada con la papelería de
    la casa (print.layout, mismo membrete que recibos y notas), por periodo, un
    empleado por bloque con sus días y sus totales.

    Se imprime desde el NAVEGADOR (diálogo → PDF): no pasa por dompdf, aunque el
    repo lo traiga para otros impresos.

    El controlador RECALCULA el rango completo desde los eventos antes de armarla, y
    deja AuditLog de cada impresión: es un documento que SALE del sistema.
--}}
@extends('print.layout')

@section('doc_type', 'Registro de jornada laboral')
@section('doc_folio', $branch?->name ?? 'Todas las unidades')
@section('doc_date', 'Periodo: ' . $desde . ' — ' . $hasta)

@section('extra_styles')
<style>
    .jornada { width:100%; border-collapse:collapse; font-size:10px; }
    .jornada th, .jornada td { border:1px solid var(--line); padding:3px 6px; text-align:left; }
    .jornada th { background:var(--mint); font-size:8.5px; text-transform:uppercase; letter-spacing:.4px; color:var(--muted); }
    .jornada td.num { text-align:right; font-variant-numeric:tabular-nums; }
    .jornada tr.totales td { font-weight:700; background:#f8fafc; }
    .empleado-bloque { page-break-inside:avoid; margin-bottom:16px; }
    .empleado-bloque h3 { font-size:12.5px; color:var(--navy-text); margin:0 0 2px; }
    .empleado-meta { font-size:9px; color:var(--muted); margin-bottom:5px; }
    .st-falta { color:#b42318; font-weight:600; }
    .st-retardo { color:#b25e09; font-weight:600; }
    .st-incompleto { color:#0369a1; font-weight:600; }
    .nota-legal { margin-top:12px; font-size:8.5px; color:var(--muted); text-align:justify; }
</style>
@endsection

@section('content')
    <h2 class="doc-title">Registro de jornada laboral (art. 132 LFT)</h2>
    <div class="doc-title-underline"></div>

    @foreach ($bloques as $bloque)
        <div class="empleado-bloque">
            <h3>{{ $bloque['empleado']->nombre }}</h3>
            <div class="empleado-meta">
                {{ $bloque['empleado']->puesto }}
                · {{ $bloque['empleado']->branch?->name }}
                {{-- NSS: dato personal. Va SOLO en el impreso que se entrega a la
                     autoridad, que es justo quien lo necesita para identificar al
                     trabajador ante el IMSS. Nunca en logs ni en pantalla de lista. --}}
                @if ($bloque['empleado']->nss) · NSS {{ $bloque['empleado']->nss }} @endif
            </div>

            <table class="jornada">
                <thead>
                    <tr>
                        <th>Fecha</th>
                        <th>Entrada</th>
                        <th>Salida</th>
                        <th style="text-align:right;">Horas</th>
                        <th style="text-align:right;">Extra</th>
                        <th style="text-align:right;">Retardo</th>
                        <th>Estado</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($bloque['dias'] as $dia)
                        <tr>
                            <td>{{ $dia->fecha->format('Y-m-d') }} ({{ ['dom','lun','mar','mié','jue','vie','sáb'][$dia->fecha->dayOfWeek] }})</td>
                            {{-- Horas formateadas EN SERVIDOR, en la zona de la aplicación. --}}
                            <td>{{ $dia->entrada?->format('H:i') ?? '—' }}</td>
                            <td>{{ $dia->salida?->format('H:i') ?? '—' }}</td>
                            <td class="num">{{ $dia->minutos_trabajados ? sprintf('%d:%02d', intdiv($dia->minutos_trabajados, 60), $dia->minutos_trabajados % 60) : '—' }}</td>
                            <td class="num">{{ $dia->minutos_extra ? sprintf('%d:%02d', intdiv($dia->minutos_extra, 60), $dia->minutos_extra % 60) : '—' }}</td>
                            <td class="num">{{ $dia->retardo_min ? $dia->retardo_min . ' min' : '—' }}</td>
                            <td class="st-{{ $dia->status }}">{{ $etiquetas[$dia->status] ?? $dia->status }}</td>
                        </tr>
                    @endforeach
                    <tr class="totales">
                        <td colspan="3">Total del periodo</td>
                        <td class="num">{{ sprintf('%d:%02d', intdiv($bloque['total_min'], 60), $bloque['total_min'] % 60) }}</td>
                        <td class="num">{{ $bloque['extra_min'] ? sprintf('%d:%02d', intdiv($bloque['extra_min'], 60), $bloque['extra_min'] % 60) : '—' }}</td>
                        <td class="num" colspan="2">{{ $bloque['faltas'] }} falta(s)</td>
                    </tr>
                </tbody>
            </table>
        </div>
    @endforeach

    @if ($bloques->isEmpty())
        <p style="font-size:11px; color:#5b6472;">Sin personal registrado en el periodo.</p>
    @endif

    <p class="nota-legal">
        Registro electrónico de jornada conforme al artículo 132 de la Ley Federal del Trabajo
        (reforma DOF 3-mar-2026). Las horas provienen de las checadas registradas en el sistema;
        las correcciones manuales constan en la bitácora con usuario, fecha y motivo, y los
        eventos originales nunca se modifican. Generado el {{ now()->format('Y-m-d H:i') }}.
    </p>
@endsection

@section('foot_note')
    <div class="legal">Registro electrónico de jornada laboral · art. 132 LFT (reforma DOF 3-mar-2026).</div>
@endsection
