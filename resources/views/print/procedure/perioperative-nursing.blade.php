{{--
    ATENCIÓN DE ENFERMERÍA EN EL PROCESO QUIRÚRGICO — hoja preoperatoria + transoperatoria
    + cuenta de material e instrumental. Modelada sobre el formato oficial del establecimiento
    (formatos impresos del establecimiento, p. 13).

    Se puebla con lo que el sistema ya tiene: signos vitales y conteo de gasas del registro de
    enfermería (`intraop`), tiempos quirúrgicos y equipo de la cirugía, antecedentes y alergias
    del paciente. Lo demás queda en blanco para marcarse a mano en quirófano.
--}}
@extends('print.layout')
@section('doc_type', 'Enfermería — Proceso Quirúrgico')
@section('doc_folio', '#' . $study->id)
@section('doc_date', 'Fecha: ' . \Carbon\Carbon::parse($study->study_date)->format('d/m/Y'))
@section('extra_styles')
<style>
    .pq { width:100%; border-collapse:collapse; font-size:9.5px; }
    .pq td, .pq th { border:1px solid #d7deea; padding:3px 6px; vertical-align:top; }
    .pq th { background:#eef3fc; color:#1b3556; font-size:8.5px; text-transform:uppercase; letter-spacing:.3px; text-align:left; }
    .pq .sn { width:2.1cm; text-align:center; white-space:nowrap; }
    .band { background:#1d4ed8; color:#fff; font-size:9.5px; font-weight:700; letter-spacing:.5px;
            text-transform:uppercase; padding:4px 9px; margin:12px 0 4px; }
</style>
@endsection
@section('content')
    @include('print.partials.patient-card', ['patient' => $study->patient, 'study' => $study, 'doctor' => $study->doctor])

    <h2 class="doc-title">Atención de Enfermería en el Proceso Quirúrgico</h2>
    <div class="doc-title-underline"></div>

    @php
        $surgery = $study->surgery;
        $intraop = $records->map(fn ($r) => is_array($r->intraop) ? $r->intraop : [])->filter()->first() ?: [];
        $vitals = $records->map(fn ($r) => is_array($r->vitals) ? $r->vitals : [])->filter()->first() ?: [];
        $alergias = $study->patient->allergies;
        // Antecedentes del paciente: si ya están capturados se marca la casilla que corresponde.
        $ant = $study->patient->antecedents->pluck('description', 'type');
        $marca = fn ($hay) => $hay ? 'Sí ☒  No ☐' : 'Sí ☐  No ☐';
        $hora = fn ($v) => $v ? \Carbon\Carbon::parse($v)->format('H:i') : '';
    @endphp

    <div class="band">Atención preoperatoria</div>
    <table class="pq">
        <tr>
            <td style="width:50%;">
                <strong>Fecha:</strong> ____/____/________ &nbsp;&nbsp; <strong>Hora:</strong> ______:______<br>
                <strong>Temp.</strong> {{ $vitals['temp'] ?? '________' }} °C &nbsp;
                <strong>T/A</strong> {{ $vitals['ta'] ?? '______/______' }} mmHg &nbsp;
                <strong>Sat. O₂</strong> {{ $vitals['spo2'] ?? '________' }} %<br>
                <strong>FC</strong> {{ $vitals['fc'] ?? '________' }} x min &nbsp;
                <strong>FR</strong> {{ $vitals['fr'] ?? '________' }} x min &nbsp;
                <strong>Dextrostix</strong> ____________<br>
                <strong>Peso</strong> __________ kg &nbsp; <strong>Talla</strong> __________ cm<br>
                <strong>Ayuno desde las</strong> ______________ horas
            </td>
            <td>
                <strong>Alergias:</strong>
                {{ $alergias->count() ? $alergias->pluck('substance')->join(', ') : 'Sí ☐  No ☐' }}<br>
                <strong>Grupo sanguíneo / RH:</strong> ______________________<br>
                <strong>Medicamentos que toma:</strong><br>
                <span style="display:block; border-bottom:1px solid #d7deea; height:.6cm;"></span>
                <span style="display:block; border-bottom:1px solid #d7deea; height:.6cm;"></span>
            </td>
        </tr>
    </table>

    <table class="pq" style="margin-top:4px;">
        <tr>
            <th colspan="2">Antecedentes</th>
            <th colspan="2">Retiro de</th>
            <th colspan="2">Realización de</th>
        </tr>
        @php
            $antecedentes = ['Hipertensión', 'Diabetes', 'Cardiopatías', 'Crisis convulsivas', 'Neumopatías',
                'Alcoholismo', 'Tabaquismo', 'Uso de drogas', 'Cirugías previas'];
            $retiros = ['Joyas', 'Lentes', 'Prótesis', 'Ropa interior', 'Esmalte de uñas', 'Tricotomía'];
            $realiza = ['Consentimiento informado', 'Enema', 'Baño', 'Sangre cruzada'];
            $filas = max(count($antecedentes), count($retiros), count($realiza));
        @endphp
        @for ($i = 0; $i < $filas; $i++)
            <tr style="page-break-inside:avoid;">
                <td>{{ $antecedentes[$i] ?? '' }}</td>
                <td class="sn">{{ isset($antecedentes[$i]) ? 'Sí ☐  No ☐' : '' }}</td>
                <td>{{ $retiros[$i] ?? '' }}</td>
                <td class="sn">{{ isset($retiros[$i]) ? 'Sí ☐  No ☐' : '' }}</td>
                <td>{{ $realiza[$i] ?? '' }}</td>
                <td class="sn">{{ isset($realiza[$i]) ? 'Sí ☐  No ☐' : '' }}</td>
            </tr>
        @endfor
    </table>

    <table class="pq" style="margin-top:4px;">
        <tr>
            <th style="width:50%;">Valoración preoperatoria</th>
            <th>Laboratorio y gabinete</th>
        </tr>
        <tr>
            <td>
                Anestesiología &nbsp; Sí ☐ No ☐ &nbsp;&nbsp; Cardiología &nbsp; Sí ☐ No ☐<br>
                Otra: ______________________________________
            </td>
            <td>
                @if ($labItems->isNotEmpty())
                    @foreach ($labItems as $li)
                        {{ $li->test_name }}@if(! $loop->last) · @endif
                    @endforeach
                @else
                    E.K.G. Sí ☐ No ☐ &nbsp; Tele Rx de tórax Sí ☐ No ☐ &nbsp; Radiografías Sí ☐ No ☐<br>
                    Hematocrito ________ Hemoglobina ________ T.P. ________ T.P.T. ________
                    Glucosa ________ Creatinina ________ Urea ________
                @endif
            </td>
        </tr>
        <tr>
            <td colspan="2">
                <span class="label">Escala de dolor</span>
                0 ☐ 1 ☐ 2 ☐ 3 ☐ 4 ☐ 5 ☐ 6 ☐ 7 ☐ 8 ☐ 9 ☐ 10 ☐
                <span style="color:#8a93a3; font-size:8.5px;">(0 sin dolor · 1-3 leve · 4-6 moderado · 7-10 intenso)</span>
            </td>
        </tr>
        <tr>
            <td colspan="2" style="height:1.1cm;"><span class="label">Punción / venoclisis y observaciones</span></td>
        </tr>
    </table>

    <div class="band">Atención transoperatoria</div>
    <table class="pq">
        <tr>
            <td style="width:50%;">
                <strong>Hora de ingreso a quirófano:</strong> {{ $hora($surgery?->entry_at) ?: '______:______' }}<br>
                <strong>Quirófano No.:</strong> {{ $surgery?->operatingRoom?->name ?: '______________' }}<br>
                <strong>Anestesia</strong> — inicio: {{ $hora($surgery?->anesthesia_start) ?: '______:______' }}
                &nbsp; termina: {{ $hora($surgery?->anesthesia_end) ?: '______:______' }}<br>
                <strong>Cirugía</strong> — inicio: {{ $hora($surgery?->surgery_start) ?: '______:______' }}
                &nbsp; termina: {{ $hora($surgery?->surgery_end) ?: '______:______' }}<br>
                <strong>Tipo de anestesia:</strong> General ☐ &nbsp; Regional ☐ &nbsp; Local ☐ &nbsp; Sedación ☐
            </td>
            <td>
                <strong>Cirugía programada:</strong> {{ $surgery?->procedure_planned ?: $study->studyTypes->pluck('name')->join(', ') }}<br>
                <strong>Cirugía realizada:</strong> {{ $surgery?->procedure_performed ?: '' }}<br>
                <span style="display:block; border-bottom:1px solid #d7deea; height:.55cm;"></span>
                <strong>Médico:</strong> {{ $surgery?->surgeon?->name ?? $study->doctor?->name }}<br>
                <strong>Anestesiólogo(a):</strong> {{ $surgery?->anesthesiologist?->name }}<br>
                <strong>Ayudantes:</strong> ____________________________________
            </td>
        </tr>
        <tr>
            <td colspan="2">
                <strong>Transfusión</strong> Sí ☐ No ☐ &nbsp; Cantidad __________ ml &nbsp;&nbsp;
                <strong>Placa / electro</strong> Sí ☐ No ☐ &nbsp; Región ______________ &nbsp;&nbsp;
                <strong>Pieza a patología</strong> Sí ☐ No ☐ &nbsp;&nbsp;
                <strong>Isquemia</strong> Sí ☐ No ☐ &nbsp; inicio ______ h &nbsp; término ______ h
            </td>
        </tr>
    </table>

    {{-- Cuenta de material e instrumental: el sistema ya registra el conteo de gasas, compresas
         y cotonoides en el registro de enfermería; se imprime si existe. --}}
    <div class="band">Cuenta de material e instrumental</div>
    <table class="pq">
        <tr>
            <th>Material</th><th style="width:3.2cm;">Inicial</th>
            <th style="width:3.2cm;">Agregado</th><th style="width:3.2cm;">Final</th><th style="width:2.6cm;">Completo</th>
        </tr>
        {{-- La captura guarda la cuenta en `intraop.material_count` (inicio/intermedio/final y el
             total/«cuadra» que calcula el servidor; los registros viejos, pre/1ª/2ª/final). Antes
             esta hoja leía `intraop.conteo`, una llave que nadie escribía, y salía siempre vacía. --}}
        @foreach (['gasas' => 'Gasas', 'compresas' => 'Compresas', 'cotonoides' => 'Cotonoides', 'instrumental' => 'Instrumental', 'agujas' => 'Agujas'] as $mk => $ml)
            @php
                $c = $intraop['material_count'][$mk] ?? ($intraop['conteo'][$mk] ?? null);
                $c = is_array($c) ? $c : [];
                $ok = $c['ok'] ?? null;
            @endphp
            <tr style="page-break-inside:avoid;">
                <td>{{ $ml }}</td>
                <td style="height:.72cm;">{{ $c['inicio'] ?? ($c['inicial'] ?? ($c['pre'] ?? '')) }}</td>
                <td>{{ $c['intermedio'] ?? ($c['agregado'] ?? ($c['primera'] ?? '')) }}</td>
                <td>{{ $c['final'] ?? '' }}</td>
                <td style="text-align:center;">Sí {{ $ok === true ? '☒' : '☐' }} No {{ $ok === false ? '☒' : '☐' }}</td>
            </tr>
        @endforeach
    </table>
    <p style="font-size:8.5px; color:#8a93a3; margin:3px 0 0;">
        El conteo se realiza antes de iniciar, al cerrar cavidad y al terminar el procedimiento
        (lista de verificación de la seguridad de la cirugía, OMS).
    </p>

    <table style="width:100%; margin-top:32px; page-break-inside:avoid;"><tr>
        @foreach (['Enfermera(o) circulante', 'Enfermera(o) instrumentista', 'Cirujano(a)'] as $rol)
            <td style="width:33%; text-align:center; padding:0 8px;">
                <div class="sig-line" style="margin-bottom:6px; width:auto;"></div>
                <span style="font-size:10px; color:#1b3556;">{{ $rol }}</span><br>
                <span style="font-size:8.5px; color:#8a93a3;">Nombre y firma</span>
            </td>
        @endforeach
    </tr></table>
@endsection
