{{--
    Hoja de Diagnóstico — ahora sobre el membrete institucional compartido (pdf.clinical-layout).
    NOM-004: siempre desde la versión vigente (is_current). dompdf: layout con tablas (sin flex).
    Variables (del InterpretationPdfService): $study, $patient, $doctor, $interpretation,
    $qrDataUri, $tokenExpiresAt, $signaturePath, $radiologist, $sealHash.
--}}
@extends('pdf.clinical-layout')

@section('doc_type', 'Hoja de Diagnóstico')
@section('doc_folio', '#' . $study->id)
@section('doc_date', 'Fecha del estudio: ' . \Carbon\Carbon::parse($study->study_date)->format('d/m/Y'))

@section('foot_note')
    {{--
        El bloque del portal SOLO se imprime si el portal existe. Antes esta línea llamaba
        `route('results.portal')` sin guardar y reventaba el PDF entero con un 500 — los 62
        de la clínica. El servicio ya trae `$portalUrl` resuelto: null = no hay portal.
    --}}
    @if (!empty($portalUrl))
        <table width="100%" style="border-collapse:collapse;">
            <tr>
                <td style="vertical-align:middle; padding-right:12px;">
                    <div style="font-weight:bold; color:#1b3556; font-size:9.5px; margin-bottom:2px;">PORTAL DE RESULTADOS PARA PACIENTES</div>
                    <div>Escanee el código QR para consultar y descargar este resultado en línea de forma segura. El enlace es personal y vence el {{ $tokenExpiresAt->format('d/m/Y H:i') }} (72 horas).</div>
                    <div style="margin-top:3px; color:#2f5cc4; font-weight:bold;">{{ $portalUrl }}</div>
                    <div style="margin-top:3px; color:#8a93a3;">Documento clínico oficial conforme a la NOM-004-SSA3-2012. Folio #{{ $study->id }} &bull; Versión {{ $interpretation->version }} del reporte.</div>
                </td>
                <td style="width:80px; text-align:right; vertical-align:middle;">
                    <img src="{{ $qrDataUri }}" width="76" height="76" alt="QR de acceso a resultados">
                </td>
            </tr>
        </table>
    @else
        <div style="font-weight:bold; color:#1b3556; font-size:9.5px; margin-bottom:2px;">ENTREGA DE ESTE RESULTADO</div>
        <div>Este documento se entrega impreso y sellado en la recepción de la clínica. Consérvelo: contiene el folio con el que se identifica su estudio.</div>
        <div style="margin-top:3px; color:#8a93a3;">Documento clínico oficial conforme a la NOM-004-SSA3-2012. Folio #{{ $study->id }} &bull; Versión {{ $interpretation->version }} del reporte.</div>
    @endif
@endsection

@section('content')
    @include('pdf.partials.patient-card')

    <h2 class="doc-title">{{ $interpretation->studyType->name }}</h2>
    <div class="doc-title-underline"></div>

    @if (!empty($interpretation->tecnica))
        <div style="margin-bottom:10px;">
            <span class="label">Técnica / Procedimiento</span>
            <div class="section-body">{!! nl2br(e($interpretation->tecnica)) !!}</div>
        </div>
    @endif

    <div style="margin-bottom:10px;">
        <span class="label">Hallazgos</span>
        {{-- El texto de los hallazgos lo escribe una persona: si parece HTML, ReportHtml lo vuelve a
             armar con una lista cerrada de etiquetas de formato y sin atributos (nada de script, estilos,
             imágenes ni enlaces). Si es texto plano, sale escapado con sus saltos de línea. --}}
        <div class="section-body report-content">{!! \App\Support\ReportHtml::paraPdf($interpretation->text) !!}</div>
    </div>

    @if (!empty($interpretation->impresion))
        <div style="margin-bottom:10px;">
            <span class="label">Impresión diagnóstica</span>
            <div class="section-body">{!! nl2br(e($interpretation->impresion)) !!}</div>
        </div>
    @endif

    @php $dxList = is_array($interpretation->diagnoses) ? $interpretation->diagnoses : []; @endphp
    @if (count($dxList))
        <div style="margin-bottom:10px;">
            <span class="label">Diagnósticos (CIE-10 / CIE-11)</span>
            <div class="section-body" style="font-size:11.5px;">
                @foreach ($dxList as $dx)
                    <div>
                        <strong>{{ $dx['code'] ?? '' }}</strong> — {{ $dx['description'] ?? '' }}
                        @if (!empty($dx['is_primary'])) <em>(principal)</em> @endif
                    </div>
                @endforeach
            </div>
        </div>
    @endif

    @php
        $statusLabel = match ((int) $interpretation->status) { 11 => 'Aprobado', 9 => 'En revisión', default => 'Borrador' };
    @endphp
    <table style="width:100%; border-collapse:collapse; margin-top:18px; font-size:9.5px;">
        <tr>
            <td style="padding:5px 8px; border:1px solid #d7deea;"><span class="label">Reportado por</span><br>{{ $interpretation->user?->name ?? '—' }}</td>
            <td style="padding:5px 8px; border:1px solid #d7deea;"><span class="label">Fecha reporte</span><br>{{ optional($interpretation->created_at)->format('d/m/Y H:i') ?? '—' }}</td>
        </tr>
        <tr>
            <td style="padding:5px 8px; border:1px solid #d7deea;"><span class="label">Verificado por</span><br>{{ $interpretation->reviewer?->name ?? '—' }}</td>
            <td style="padding:5px 8px; border:1px solid #d7deea;"><span class="label">Estatus del reporte</span><br>{{ $statusLabel }}</td>
        </tr>
        <tr>
            <td style="padding:5px 8px; border:1px solid #d7deea;"><span class="label">Aprobado por</span><br>{{ $interpretation->approver?->name ?? '—' }}</td>
            <td style="padding:5px 8px; border:1px solid #d7deea;"><span class="label">Fecha aprobación</span><br>{{ optional($interpretation->approved_at)->format('d/m/Y H:i') ?? '—' }}</td>
        </tr>
    </table>

    <div style="margin-top:40px; text-align:center; page-break-inside:avoid;">
        @if ($signaturePath)
            <img src="{{ $signaturePath }}" style="height: 90px; margin-bottom: 4px;" alt="Firma del médico">
        @else
            <div style="height: 50px;"></div>
        @endif
        <div class="sig-line"></div>
        <p style="font-weight:bold; color:#1b3556; margin:0; font-size:12.5px;">{{ $radiologist?->name ?? 'Médico interpretante' }}</p>
        <p style="font-size:10px; color:#5b6472; margin:1px 0 0 0;">Médico Especialista en Radiología e Imagen</p>
        @if ($radiologist?->professional_id)
            <p style="font-size:10px; color:#5b6472; margin:1px 0 0 0;">Cédula profesional: {{ $radiologist->professional_id }}</p>
        @endif
        @if (!empty($sealHash))
            <p style="font-size:7px; color:#8a93a3; margin:1px 0 0 0;">Folio de integridad: {{ strtoupper(substr($sealHash, 0, 16)) }}</p>
        @endif
        @if ($interpretation->approved_at)
            <p style="font-size:10px; color:#5b6472; margin:1px 0 0 0;">Aprobado el {{ $interpretation->approved_at->format('d/m/Y H:i') }}</p>
        @endif
    </div>
@endsection
