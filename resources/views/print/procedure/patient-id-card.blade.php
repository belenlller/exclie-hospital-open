{{--
    FICHA DE IDENTIFICACIÓN DEL PACIENTE — carátula del expediente físico.
    Modelada sobre el formato oficial del establecimiento (formatos impresos del establecimiento, p. 17 y 23-24).

    Se llena con lo que ya tiene el expediente electrónico; lo que falta queda en blanco con
    renglón para escribir a mano, porque esta hoja se usa en el mostrador de admisión.
--}}
@extends('print.layout')
@section('doc_type', 'Ficha de Identificación')
@section('doc_folio', '#' . $study->id)
@section('doc_date', 'Fecha: ' . \Carbon\Carbon::parse($study->study_date)->format('d/m/Y'))
@section('extra_styles')
<style>
    .fi td { border:1px solid #d7deea; padding:6px 9px; vertical-align:top; }
    .fi .v { font-size:12.5px; color:#1b3556; min-height:.72cm; display:block; padding-top:2px; }
    .fi .cap { font-size:8px; color:#8a93a3; text-transform:uppercase; letter-spacing:.4px; text-align:center; display:block; margin-top:2px; }
    .fi-sec { background:#1d4ed8; color:#fff; font-size:9.5px; font-weight:700; letter-spacing:.5px;
              text-transform:uppercase; padding:4px 9px; margin:14px 0 0; }
</style>
@endsection
@section('content')
    <h2 class="doc-title">Ficha de Identificación del Paciente</h2>
    <div class="doc-title-underline"></div>

    @php
        $p = $study->patient;
        $sexo = strtolower((string) $p->gender);
        $esHombre = str_starts_with($sexo, 'm') && ! str_starts_with($sexo, 'muj');
        $esMujer = str_starts_with($sexo, 'f') || str_starts_with($sexo, 'muj');
        $nac = $p->birth_date ? \Carbon\Carbon::parse($p->birth_date) : null;
        $alergias = $p->allergies->map(fn ($a) => $a->substance . ($a->severity ? " ({$a->severity})" : ''))->join(' · ');
    @endphp

    <div class="fi-sec">Nombre</div>
    <table class="fi" style="width:100%; border-collapse:collapse;">
        <tr>
            <td style="width:34%;"><span class="v">{{ $p->paternal_last_name }}</span><span class="cap">Apellido paterno</span></td>
            <td style="width:33%;"><span class="v">{{ $p->maternal_last_name }}</span><span class="cap">Apellido materno</span></td>
            <td><span class="v">{{ $p->first_name }}</span><span class="cap">Nombre(s)</span></td>
        </tr>
    </table>

    <div class="fi-sec">Datos personales</div>
    <table class="fi" style="width:100%; border-collapse:collapse;">
        <tr>
            <td style="width:12%;"><span class="v">{{ $nac?->format('d') }}</span><span class="cap">Día</span></td>
            <td style="width:12%;"><span class="v">{{ $nac?->format('m') }}</span><span class="cap">Mes</span></td>
            <td style="width:14%;"><span class="v">{{ $nac?->format('Y') }}</span><span class="cap">Año</span></td>
            <td style="width:31%;"><span class="v">{{ $esHombre ? 'Hombre ☒' : 'Hombre ☐' }} &nbsp;&nbsp; {{ $esMujer ? 'Mujer ☒' : 'Mujer ☐' }}</span><span class="cap">Sexo</span></td>
            <td><span class="v" style="font-family:monospace;">{{ $p->curp }}</span><span class="cap">CURP</span></td>
        </tr>
        <tr>
            <td colspan="2"><span class="v">{{ $p->civil_status }}</span><span class="cap">Estado civil</span></td>
            <td colspan="2"><span class="v">{{ $p->occupation }}</span><span class="cap">Ocupación</span></td>
            <td><span class="v">{{ $p->email }}</span><span class="cap">Correo electrónico</span></td>
        </tr>
        <tr>
            <td colspan="2"><span class="v">{{ $p->blood_type }}</span><span class="cap">Tipo de sangre / RH</span></td>
            <td colspan="3"><span class="v">{{ $alergias }}</span><span class="cap">Alergias</span></td>
        </tr>
    </table>

    <div class="fi-sec">Domicilio del paciente</div>
    <table class="fi" style="width:100%; border-collapse:collapse;">
        <tr>
            <td colspan="3"><span class="v">{{ $p->address }}</span><span class="cap">Calle, número y colonia</span></td>
        </tr>
        <tr>
            <td style="width:34%;"><span class="v">{{ $p->municipality }}</span><span class="cap">Ciudad</span></td>
            <td style="width:33%;"><span class="v">{{ $p->state }}</span><span class="cap">Estado</span></td>
            <td><span class="v">{{ $p->phone_primary }}@if($p->phone_secondary) · {{ $p->phone_secondary }}@endif</span><span class="cap">Teléfono</span></td>
        </tr>
    </table>

    {{-- El responsable familiar se toma de la Hoja de Ingreso cuando ya se capturó. --}}
    <div class="fi-sec">Responsable familiar</div>
    <table class="fi" style="width:100%; border-collapse:collapse;">
        <tr>
            <td style="width:50%;"><span class="v">{{ $admission?->responsible_name }}</span><span class="cap">Nombre completo</span></td>
            <td style="width:25%;"><span class="v">{{ $admission?->responsible_relationship }}</span><span class="cap">Parentesco</span></td>
            <td><span class="v">{{ $admission?->responsible_phone }}</span><span class="cap">Teléfono</span></td>
        </tr>
        <tr>
            <td colspan="3"><span class="v">{{ $admission?->responsible_address }}</span><span class="cap">Domicilio (calle, número, colonia, ciudad y estado)</span></td>
        </tr>
    </table>

    <div class="fi-sec">Contacto de emergencia</div>
    <table class="fi" style="width:100%; border-collapse:collapse;">
        <tr>
            <td style="width:60%;"><span class="v">{{ $admission?->emergency_contact_name }}</span><span class="cap">Nombre completo</span></td>
            <td><span class="v">{{ $admission?->emergency_contact_phone }}</span><span class="cap">Teléfono</span></td>
        </tr>
    </table>

    <table style="width:100%; margin-top:40px; page-break-inside:avoid;"><tr>
        <td style="width:50%; text-align:center; padding:0 10px;">
            <div class="sig-line" style="margin-bottom:6px;"></div>
            <span style="font-size:11px; color:#1b3556; font-weight:bold;">Firma del paciente o responsable</span>
        </td>
        <td style="width:50%; text-align:center; padding:0 10px;">
            <div class="sig-line" style="margin-bottom:6px;"></div>
            <span style="font-size:11px; color:#1b3556;">Admisión — nombre y firma</span>
        </td>
    </tr></table>
    <p style="font-size:9px; color:#8a93a3; margin-top:8px; text-align:center;">
        Expediente {{ $p->file_number ?? sprintf('EXP-%06d', $p->id) }} · Los datos son proporcionados por el paciente
        y protegidos conforme a la LFPDPPP; ver Aviso de Privacidad.
    </p>
@endsection
