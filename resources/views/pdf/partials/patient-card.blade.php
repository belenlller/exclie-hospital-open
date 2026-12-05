{{--
    Datos del paciente del PDF de diagnóstico. Espera: $patient; $study y/o $doctor.
    Mismo criterio que el parcial de impresión: «tratante» es quien REALIZA.
--}}
@php
    $study = $study ?? null;
    $tratante = $study?->attendingPhysician() ?? ($doctor ?? null);
    $refiere = $study?->referringPhysician();
    // La columna es `gender`, NO `sex`. Esta vista leía `$patient->sex` —que no existe— y por
    // eso imprimía «Femenino» a TODO el mundo. El mismo error ya se había corregido en el
    // parcial de impresión y aquí se quedó.
    $genderLabel = match (strtoupper((string) $patient->gender)) {
        'F', 'FEMENINO' => 'Femenino',
        'M', 'MASCULINO' => 'Masculino',
        '' => 'N/D',
        default => ucfirst((string) $patient->gender),
    };
@endphp
<table class="patient-card">
    <tr>
        <td width="16%"><span class="label">Paciente</span></td>
        <td width="40%"><strong>{{ $patient->paternal_last_name }} {{ $patient->maternal_last_name }} {{ $patient->first_name }}</strong></td>
        <td width="16%"><span class="label">Edad / Sexo</span></td>
        <td width="28%">{{ $patient->age !== null ? $patient->age . ' años' : 'N/D' }} / {{ $genderLabel }}</td>
    </tr>
    <tr>
        <td><span class="label">Médico tratante</span></td>
        <td>{{ $tratante?->name ?? 'A QUIEN CORRESPONDA' }}@if ($refiere)<br><span class="label">Refiere: {{ $refiere->name }}</span>@endif</td>
        <td><span class="label">Fecha de nacimiento</span></td>
        <td>{{ $patient->birth_date ? \Carbon\Carbon::parse($patient->birth_date)->format('d/m/Y') : 'N/D' }}</td>
    </tr>
</table>
