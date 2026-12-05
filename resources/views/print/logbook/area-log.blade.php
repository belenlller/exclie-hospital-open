{{--
    BITÁCORA POR ÁREA Y PERIODO — el documento que se entrega en una verificación sanitaria.

    Membrete: `print.layout`, que resuelve la identidad con `App\Support\ClinicIdentity` (la
    ÚNICA fuente del membrete en todo el sistema: Configuración → Datos de la empresa, con el
    emisor fiscal como respaldo campo a campo). Aquí NO hay un solo dato de marca escrito: es
    lo que deja abrir este repo como demo.

    LAS FIRMAS VAN AL PIE, y son DIGITALES (decisión de producto, 2026-08-29): no se imprimen
    renglones para rubricar a mano. De cada firma se imprime QUIÉN, CUÁNDO y la huella del
    contenido firmado; y si la bitácora se modificó después, se imprime NO VIGENTE — porque el
    valor del documento está en que diga la verdad sobre sí mismo, no en que se vea limpio.

    Los COMPLEMENTOS se imprimen aparte del texto original, con su autor y su hora: lo que
    escribió el turno y lo que agregó la jefatura tienen que poder distinguirse en el papel.
--}}
@extends('print.layout')

@section('doc_type', 'Bitácora por área')
@section('doc_folio_label', 'Alcance')
@section('doc_folio', $area?->name ?? 'Todas las áreas')
@section('doc_date', 'Periodo: ' . $desde . ' — ' . $hasta)

@section('extra_styles')
<style>
    .bit-area-desc { font-size:10px; color:var(--muted); text-align:center; margin:-8px 0 14px; }
    .bit { border:1px solid var(--line); border-radius:4px; margin-bottom:12px; page-break-inside:avoid; }
    .bit-head { display:flex; justify-content:space-between; gap:10px; background:var(--mint); padding:5px 9px; border-bottom:1px solid var(--line); }
    .bit-head .when { font-weight:700; font-size:11px; color:var(--navy-text); font-variant-numeric:tabular-nums; }
    .bit-head .who { font-size:9px; color:var(--muted); text-align:right; }
    .bit-body { padding:7px 9px; }
    .bit-title { font-weight:700; font-size:11.5px; color:var(--navy-text); margin-bottom:2px; }
    .bit-text { font-size:11px; white-space:pre-line; text-align:justify; }
    .bit-sub { margin-top:6px; padding-top:5px; border-top:1px dashed var(--line); font-size:9.5px; }
    .bit-sub .tag { font-weight:700; text-transform:uppercase; letter-spacing:.4px; font-size:8px; color:var(--muted); }
    .bit-sub .tag.post { color:#b25e09; }
    .bit-sub .meta { color:var(--muted); font-size:8.5px; }
    .bit-sign { font-size:9px; color:var(--muted); margin-top:5px; }
    .ok { color:var(--green); font-weight:700; }
    .stale { color:#b42318; font-weight:700; }
    .firmas { margin-top:20px; border-top:2px solid var(--aqua); padding-top:10px; page-break-inside:avoid; }
    .firmas h3 { font-size:11px; text-transform:uppercase; letter-spacing:.5px; color:var(--navy-text); margin:0 0 8px; }
    .firmas-grid { display:flex; gap:14px; }
    .firma-caja { flex:1; border:1px solid var(--line); border-radius:4px; padding:8px 10px; }
    .firma-caja .rol { font-size:8.5px; text-transform:uppercase; letter-spacing:.5px; color:var(--muted); font-weight:700; }
    .firma-caja .nombre { font-size:11.5px; font-weight:700; color:var(--navy-text); margin-top:3px; }
    .firma-caja .detalle { font-size:8.5px; color:var(--muted); margin-top:2px; font-variant-numeric:tabular-nums; }
    .firma-caja .vacio { font-size:10px; color:var(--subtle); margin-top:3px; }
    .nota-legal { margin-top:12px; font-size:8.5px; color:var(--muted); text-align:justify; }
    .vacio-periodo { border:1px dashed var(--muted); border-radius:4px; padding:14px; text-align:center; font-size:10.5px; color:var(--muted); }
</style>
@endsection

@section('content')
    <h2 class="doc-title">{{ $area?->name ?? 'Bitácoras de todas las áreas' }}</h2>
    <div class="doc-title-underline"></div>

    {{-- Por qué existe esta bitácora. La descripción es del catálogo, editable por la clínica. --}}
    @if ($area?->description)
        <div class="bit-area-desc">{{ $area->description }}</div>
    @endif
    @if ($area?->provisional)
        <div class="blank-banner">
            <strong>Área provisional.</strong> Esta clasificación la supuso el sistema y todavía no la
            confirman enfermería y biomédica. Se captura y se corrige desde la pantalla de Bitácoras.
        </div>
    @endif

    @forelse ($entries as $e)
        <div class="bit">
            <div class="bit-head">
                <div>
                    {{-- Fecha y hora formateadas EN EL SERVIDOR, en la zona de la aplicación. --}}
                    <div class="when">{{ $e->logged_at?->format('d/m/Y H:i') }}
                        @if ($e->shift) · {{ $e->shift }} @endif
                    </div>
                    @unless ($area)
                        <div class="meta" style="font-size:8.5px;color:var(--muted);">Área: {{ $e->area?->name ?? '—' }}</div>
                    @endunless
                </div>
                <div class="who">
                    Responsable: <strong>{{ $e->responsibleLabel() }}</strong><br>
                    Capturó: {{ $e->author?->name ?? '—' }}
                    @if ($e->reviewed_at)
                        <br>Revisó (jefatura): {{ $e->reviewer?->name ?? '—' }} · {{ $e->reviewed_at->format('d/m/Y H:i') }}
                    @endif
                </div>
            </div>
            <div class="bit-body">
                @if ($e->title)<div class="bit-title">{{ $e->title }}</div>@endif
                <div class="bit-text">{{ $e->content }}</div>

                {{-- COMPLEMENTOS: nunca mezclados con el texto del capturista. --}}
                @foreach ($e->notes as $n)
                    <div class="bit-sub">
                        <span class="tag {{ $n->isAclaracion() ? 'post' : '' }}">
                            {{ $n->isAclaracion() ? 'Nota posterior a la firma' : 'Complemento de la jefatura' }}
                        </span>
                        <span class="meta">· {{ $n->authorLabel() }} · {{ $n->created_at?->format('d/m/Y H:i') }}</span>
                        <div class="bit-text">{{ $n->body }}</div>
                    </div>
                @endforeach

                @if ($e->attachments->isNotEmpty())
                    <div class="bit-sub">
                        <span class="tag">Adjuntos</span>
                        <span class="meta">· {{ $e->attachments->pluck('original_name')->filter()->implode(' · ') }}</span>
                    </div>
                @endif

                {{-- Firma de ESTE registro. La verdad sobre sí mismo: vigente o no. --}}
                @foreach ($e->signatures as $s)
                    <div class="bit-sign">
                        Firma {{ $s->roleLabel() }}: <strong>{{ $s->signer_name }}</strong>
                        · {{ $s->signed_at?->format('d/m/Y H:i') }}
                        · huella {{ $s->shortHash() }}
                        @if ($s->isCurrent($e))
                            <span class="ok">VIGENTE</span>
                        @else
                            <span class="stale">NO VIGENTE — la bitácora se modificó después de firmarse</span>
                        @endif
                    </div>
                @endforeach
                @if ($e->signatures->isEmpty())
                    <div class="bit-sign">Sin firma registrada.</div>
                @endif
            </div>
        </div>
    @empty
        <div class="vacio-periodo">
            No hay bitácoras capturadas en este periodo para el área seleccionada.
            La captura es a criterio de quien lleva la bitácora: la ausencia de registros no
            supone por sí sola un incumplimiento.
        </div>
    @endforelse

    {{--
        LAS FIRMAS AL PIE. Se resume la ÚLTIMA firma de cada rol en el periodo. No hay renglón
        para rubricar a mano: la firma de este documento es digital y ya está adentro.
    --}}
    @php
        // Sólo cuentan las firmas VIGENTES: una firma cuyo texto se modificó después queda
        // marcada «NO VIGENTE» en el cuerpo, y este cuadro la presentaba igual como buena
        // —«1 bitácora(s) firmada(s) en el periodo»— contradiciendo a la página de arriba.
        // El propio impreso explica que la huella SHA-256 ata la firma al texto:
        // si el texto cambió, esa firma ya no dice nada.
        $todas = $entries->flatMap(fn ($e) => $e->signatures->filter(fn ($s) => $s->isCurrent($e)));
        $invalidadas = $entries->flatMap(fn ($e) => $e->signatures->reject(fn ($s) => $s->isCurrent($e)));
        $ultima = fn (string $rol) => $todas->where('role', $rol)->sortByDesc('signed_at')->first();
        $roles = \App\Models\LogEntrySignature::ROLE_LABELS;
    @endphp
    <div class="firmas">
        <h3>Firmas del periodo</h3>
        <div class="firmas-grid">
            @foreach ($roles as $rol => $etiqueta)
                @php $f = $ultima($rol); @endphp
                <div class="firma-caja">
                    <div class="rol">{{ $etiqueta }}</div>
                    @if ($f)
                        <div class="nombre">{{ $f->signer_name }}</div>
                        <div class="detalle">
                            Firmado el {{ $f->signed_at?->format('d/m/Y H:i') }} · huella {{ $f->shortHash() }}
                        </div>
                        <div class="detalle">
                            {{ $todas->where('role', $rol)->count() }} bitácora(s) firmada(s) en el periodo.
                        </div>
                    @else
                        @php $caidas = $invalidadas->where('role', $rol)->count(); @endphp
                        <div class="vacio">
                            @if ($caidas)
                                Sin firma vigente: {{ $caidas }} quedó/quedaron NO VIGENTES porque la bitácora se modificó después de firmarse.
                            @else
                                Sin firma registrada en el periodo.
                            @endif
                        </div>
                    @endif
                </div>
            @endforeach
        </div>
        <div class="nota-legal">
            Firma electrónica interna. Cada firma queda ligada al contenido exacto de la bitácora
            mediante su huella SHA-256: si el registro se modifica después de firmarse, la firma
            se imprime como NO VIGENTE. Las firmas no se eliminan; una corrección posterior se
            documenta agregando una nota, que aparece fechada y atribuida junto al registro
            original — mismo criterio de inmutabilidad de la NOM-004-SSA3-2012.
        </div>
    </div>
@endsection

@section('foot_note')
    <div class="legal">
        Bitácora de área generada electrónicamente. La captura de bitácoras es a criterio del
        personal responsable de cada área; este impreso reproduce lo registrado en el periodo.
    </div>
@endsection
