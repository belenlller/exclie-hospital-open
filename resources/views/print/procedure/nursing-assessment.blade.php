{{--
    VALORACIÓN DE ENFERMERÍA POR NECESIDADES HUMANAS — formato por turnos (M/V/N).
    Modelado sobre el formato oficial del establecimiento (formatos impresos del establecimiento, p. 8):
    14 necesidades con sus conceptos a evaluar, más el proceso de enfermería
    (valoración · diagnóstico · planeación · ejecución · evaluación) por turno.

    Es un formato de marcar y escribir a mano en piso; el sistema lo emite con la ficha del
    paciente y las escalas ya capturadas, si las hay.
--}}
@extends('print.layout')
@section('doc_type', 'Valoración de Enfermería')
@section('doc_folio', '#' . $study->id)
@section('doc_date', 'Fecha: ' . \Carbon\Carbon::parse($study->study_date)->format('d/m/Y'))
@section('extra_styles')
<style>
    .nec { width:100%; border-collapse:collapse; font-size:9px; }
    .nec td, .nec th { border:1px solid #d7deea; padding:2px 5px; }
    .nec th { background:#1d4ed8; color:#fff; font-size:8.5px; text-transform:uppercase; letter-spacing:.3px; }
    .nec .grp { background:#eef3fc; font-weight:700; color:#1b3556; font-size:8.5px; text-transform:uppercase; }
    .nec .turno { width:1.05cm; text-align:center; }
    .proc { width:100%; border-collapse:collapse; font-size:9.5px; margin-top:4px; }
    .proc td, .proc th { border:1px solid #d7deea; padding:3px 6px; }
    .proc th { background:#eef3fc; color:#1b3556; font-size:8.5px; text-transform:uppercase; letter-spacing:.3px; }
    .proc .hora { width:1.5cm; }
</style>
@endsection
@section('content')
    @include('print.partials.patient-card', ['patient' => $study->patient, 'study' => $study, 'doctor' => $study->doctor])

    <h2 class="doc-title">Valoración de Enfermería por Necesidades Humanas</h2>
    <div class="doc-title-underline"></div>

    <p style="font-size:10px; color:#5b6472; margin:0 0 8px;">
        Fecha: ____/____/________ &nbsp;·&nbsp; Servicio: ______________________ &nbsp;·&nbsp;
        Cama: __________ &nbsp;·&nbsp; M = matutino · V = vespertino · N = nocturno
    </p>

    @php
        // Las 14 necesidades del formato del establecimiento, más el estado de consciencia.
        $necesidades = [
            '1. Respiración' => ['Aleteo nasal', 'Tiraje', 'Retracción xifoidea', 'Quejido', 'Cianosis'],
            '2. Nutrición e hidratación' => ['Peso', 'Talla', 'Dieta', 'Fórmula', 'Hidratado', 'Seco', 'Vómito'],
            '3. Eliminación' => ['Micción', 'Evacuación', 'Sudor', 'Ostomía'],
            '4. Movilización y postura' => ['Deambulación', 'Cambios posturales'],
            '5. Sueño y descanso' => ['Fisiológico', 'Nocturno', 'Diurno', 'Insomnio'],
            '6. Vestido' => ['Capacidad', 'Dificultad'],
            '7. Termorregulación' => ['Normotermia', 'Hipertermia', 'Control térmico'],
            '8. Higiene y cuidados de la piel' => ['Baño', 'Cuidados de piel', 'Integridad cutánea', 'Lavado de manos'],
            '9. Medidas de seguridad' => ['Identificación', 'Alergias', 'Riesgo de caída', 'Riesgo de infección', 'Cama', 'Barandales'],
            '10. Comunicación' => ['Oral', 'Escrita', 'Gestual', 'Mímica'],
            '11. Religión' => ['Ayuda religiosa'],
            '12. Aceptación de su rol' => ['Sentirse útil'],
            '13. Recreación' => ['Lectura', 'Música', 'Televisión'],
            '14. Autocuidado' => ['Necesidades de educación', 'Barreras para aprender', 'Disposición de aprender'],
            'Estado de consciencia' => ['Consciente', 'Inconsciente', 'Orientado', 'Desorientado'],
        ];
    @endphp

    <table class="nec">
        <tr>
            <th style="width:4.6cm;">Necesidades humanas</th>
            <th>Conceptos a evaluar</th>
            <th class="turno">M</th><th class="turno">V</th><th class="turno">N</th>
            <th style="width:4.4cm;">Observaciones</th>
        </tr>
        @foreach ($necesidades as $grupo => $conceptos)
            @foreach ($conceptos as $i => $concepto)
                <tr style="page-break-inside:avoid;">
                    @if ($i === 0)
                        <td class="grp" rowspan="{{ count($conceptos) }}">{{ $grupo }}</td>
                    @endif
                    <td>{{ $concepto }}</td>
                    <td class="turno">&nbsp;</td><td class="turno">&nbsp;</td><td class="turno">&nbsp;</td>
                    <td>&nbsp;</td>
                </tr>
            @endforeach
        @endforeach
    </table>

    {{-- Escalas ya capturadas en el sistema (riesgo de caída, dolor, etc.): se imprimen para
         que enfermería no las transcriba a mano. --}}
    @php
        $escalas = $records->flatMap(fn ($r) => is_array($r->scales) ? array_filter($r->scales) : [])->all();
    @endphp
    @if (count($escalas))
        <div style="margin-top:10px; page-break-inside:avoid;"><span class="label">Escalas de valoración registradas en el expediente</span>
            <div class="section-body" style="font-size:10.5px;">
                @foreach ($escalas as $k => $v)
                    {{ ucfirst(str_replace('_', ' ', $k)) }}:
                    <strong>{{ is_array($v) ? implode(' / ', array_map(fn ($x) => is_scalar($x) ? $x : '', $v)) : $v }}</strong>@if(! $loop->last) · @endif
                @endforeach
            </div>
        </div>
    @endif

    {{-- Proceso de enfermería (PAE) por turno, como en el formato de referencia. --}}
    @foreach (['Valoración', 'Diagnóstico de enfermería', 'Planeación', 'Ejecución', 'Evaluación'] as $etapa)
        <div style="margin-top:10px; page-break-inside:avoid;">
            <span class="label">{{ $etapa }}</span>
            <table class="proc">
                <tr>
                    <th class="hora">Hora</th><th>Matutino</th>
                    <th class="hora">Hora</th><th>Vespertino</th>
                    <th class="hora">Hora</th><th>Nocturno</th>
                </tr>
                @include('print.partials.blank-rows', ['cols' => 6, 'rows' => 2])
            </table>
        </div>
    @endforeach

    <table style="width:100%; margin-top:34px; page-break-inside:avoid;"><tr>
        @foreach (['Enfermería turno matutino', 'Turno vespertino', 'Turno nocturno'] as $t)
            <td style="width:33%; text-align:center; padding:0 8px;">
                <div class="sig-line" style="margin-bottom:6px; width:auto;"></div>
                <span style="font-size:10px; color:#1b3556;">{{ $t }}</span><br>
                <span style="font-size:8.5px; color:#8a93a3;">Nombre, firma y cédula</span>
            </td>
        @endforeach
    </tr></table>
@endsection
