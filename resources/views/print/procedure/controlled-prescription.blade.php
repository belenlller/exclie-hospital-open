{{--
    RECETA DE MEDICAMENTO CONTROLADO — el impreso «para registro» que pidió el responsable del producto el
    29-ago-2026: «se deben de imprimir las recetas controladas para registro».

    Es la MISMA receta del expediente (`prescriptions`, versionada NOM-004 y sellada), impresa
    en el formato que corresponde a un medicamento de fracción I, II o III del art. 226 de la
    Ley General de Salud. No hay un módulo de recetas paralelo y no debe haberlo.

    QUÉ LLEVA Y POR QUÉ:
      · Datos del establecimiento — los pone `print.layout` desde `ClinicIdentity`, con la
        licencia sanitaria COFEPRIS en el pie. Fuente única; ni un dato de marca aquí.
      · Médico con CÉDULA PROFESIONAL — se lee del módulo de médicos credencializados
        (`doctors.professional_id`). No se captura otra vez en la receta.
      · Paciente con domicilio — el domicilio del paciente es dato del formato de controlados.
      · Medicamento con su FRACCIÓN y presentación.
      · Cantidad CON LETRA además de número. No es formalismo: un «2» al que se le agrega un
        cero se vuelve «20»; «dos (2)» no se puede alterar con un trazo.
      · Fecha y firma.

    ⚠️ LO QUE NO SE INVENTA. La fracción I se surte con RECETARIO ESPECIAL con código de
    barras que emite la autoridad, no este sistema. Si la clínica capturó el folio de ese
    talonario, se imprime; si no, el renglón queda EN BLANCO y rotulado como pendiente de
    confirmar. Rellenarlo con un folio plausible sería falsificar el dato que precisamente
    sirve para rastrear el talonario.
--}}
@extends('print.layout')

@section('doc_type', 'Receta de medicamento controlado')
@section('doc_folio', $record->folio ?: ('#' . $study->id))
@section('doc_date', 'Fecha: ' . ($record->finalized_at ? $record->finalized_at->format('d/m/Y') : \Carbon\Carbon::parse($study->study_date)->format('d/m/Y')))

@section('extra_styles')
<style>
    .ctrl-alerta { border:1px solid var(--aqua); border-left:4px solid var(--green); background:var(--mint);
        padding:7px 11px; margin-bottom:14px; font-size:10px; color:var(--navy-text); }
    .ctrl-med { border:1px solid var(--line); border-radius:4px; padding:9px 11px; margin-bottom:10px; page-break-inside:avoid; }
    .ctrl-med .nombre { font-size:13px; font-weight:700; color:var(--navy-text); }
    .ctrl-med .fraccion { font-size:9px; text-transform:uppercase; letter-spacing:.4px; color:var(--green); font-weight:700; }
    .ctrl-med .campos { margin-top:5px; font-size:11px; color:#1e293b; }
    .ctrl-cantidad { margin-top:6px; padding:5px 8px; background:#f8fafc; border:1px dashed var(--muted); font-size:11.5px; }
    .ctrl-cantidad b { font-size:12.5px; }
    .ctrl-pendiente { margin-top:10px; font-size:8.5px; color:var(--muted); border-left:3px solid var(--aqua); padding-left:8px; }
    .ctrl-recetario { margin:10px 0 4px; font-size:10px; }
    .ctrl-recetario .hueco { display:inline-block; min-width:5cm; border-bottom:1px solid var(--muted); }
</style>
@endsection

@section('content')
    @include('print.partials.patient-card', ['patient' => $study->patient, 'study' => $study, 'doctor' => $study->doctor])

    <h2 class="doc-title">Receta de medicamento controlado</h2>
    <div class="doc-title-underline"></div>

    <div class="ctrl-alerta">
        Receta sujeta a control sanitario (artículo 226 de la Ley General de Salud, fracciones I–III).
        Los medicamentos de este documento quedan asentados en el <strong>libro de control</strong> del
        establecimiento con la fecha, el paciente, el médico prescriptor y la existencia resultante.
    </div>

    {{-- Domicilio del paciente: el formato de controlados lo pide y la ficha superior no lo
         trae. Si no está capturado, se deja el renglón para llenarlo a mano. --}}
    <div style="margin-bottom:10px; font-size:11px;">
        <span class="label">Domicilio del paciente</span>
        <div class="section-body">{{ $study->patient?->address ?: '________________________________________________' }}</div>
    </div>

    @if ($record->diagnosis)
        <div style="margin-bottom:10px;"><span class="label">Diagnóstico</span>
            <div class="section-body">{{ $record->diagnosis }}</div></div>
    @endif

    <span class="label">Medicamentos controlados prescritos</span>
    @forelse ($controlados as $it)
        <div class="ctrl-med">
            <div class="nombre">{{ $it['medication'] }}</div>
            <div class="fraccion">Fracción {{ $it['fraction_label'] }}</div>
            <div class="campos">
                {{ implode(' · ', array_filter([
                    $it['presentation'] ? 'Presentación: ' . $it['presentation'] : null,
                    $it['dose'] ? 'Dosis: ' . $it['dose'] : null,
                    $it['route'] ? 'Vía: ' . $it['route'] : null,
                    $it['frequency'] ? 'Frecuencia: ' . $it['frequency'] : null,
                    $it['duration'] ? 'Duración: ' . $it['duration'] : null,
                ])) }}
            </div>
            {{-- CANTIDAD CON LETRA además de número (ver cabecera). El texto lo arma el
                 servidor con `App\Support\CantidadEnLetra`; el impreso no calcula nada. --}}
            <div class="ctrl-cantidad">
                Cantidad: <b>{{ $it['quantity_letra'] }}</b> ({{ $it['quantity_num'] }})
                @if ($it['unit']) {{ $it['unit'] }} @endif
            </div>
            @if (!empty($it['instructions']))
                <div style="margin-top:4px; font-size:10.5px; color:#5b6472;">↳ {{ $it['instructions'] }}</div>
            @endif
        </div>
    @empty
        <p style="font-size:11px; color:#8a93a3;">
            Esta receta no contiene medicamentos de fracción I–III. Use el impreso de receta médica normal.
        </p>
    @endforelse

    @if ($record->indications)
        <div style="margin-top:10px;"><span class="label">Indicaciones generales</span>
            <div class="section-body">{!! nl2br(e($record->indications)) !!}</div></div>
    @endif

    {{-- Recetario especial COFEPRIS: se imprime si la clínica lo capturó; si no, va el hueco.
         El sistema NO emite ese talonario y no va a inventar su folio. --}}
    <div class="ctrl-recetario">
        <span class="label">Folio del recetario especial (COFEPRIS)</span>
        @if ($record->special_recipe_folio)
            <strong>{{ $record->special_recipe_folio }}</strong>
        @else
            <span class="hueco">&nbsp;</span>
        @endif
    </div>

    <div style="margin-top:44px; text-align:center;">
        @if(!empty($signature))
            <img src="{{ $signature }}" alt="Firma autógrafa" style="height:64px; width:auto; margin-bottom:-14px;">
        @endif
        <div class="sig-line"></div>
        <p style="font-weight:bold; color:#1b3556; margin:0; font-size:12px;">{{ $signerName ?: 'Médico prescriptor' }}</p>
        <p style="font-size:10px; color:#5b6472; margin:1px 0 0;">
            Cédula profesional: {{ $signerCedula ?: '____________________' }}
        </p>
        @if ($signerSpecialtyLicense)
            <p style="font-size:10px; color:#5b6472; margin:1px 0 0;">Cédula de especialidad: {{ $signerSpecialtyLicense }}</p>
        @endif
    </div>

    <p class="ctrl-pendiente">
        <strong>Pendiente de confirmar con la clínica:</strong> los medicamentos de fracción I se surten
        con recetario especial con código de barras emitido por la autoridad sanitaria. Este sistema no
        emite ese talonario: el folio se captura en la receta y aquí se reproduce. Si el establecimiento
        usa un formato preimpreso con campos adicionales, indíquelo para reproducirlos en vez de suponerlos.
    </p>
@endsection

@section('foot_note')
    <div class="legal">Receta de medicamento controlado · art. 226 de la Ley General de Salud (fracciones I–III). Asentada en el libro de control del establecimiento.</div>
@endsection
