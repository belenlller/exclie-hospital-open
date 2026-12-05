{{--
    Datos del paciente — parcial reutilizable.
    Espera: $patient; y $study (preferido) o $doctor suelto para los impresos sin estudio.
    «Médico tratante» = quien REALIZA el procedimiento (el cirujano de la agenda cuando hay
    cirugía); el que refiere se muestra aparte y sólo si es otra persona.
    Con estudio, lleva además Cama / Servicio / Diagnóstico, como el encabezado de todas las
    hojas de la clínica (formatos impresos de la clínica): la cama vigente (o la última) del estudio, los
    servicios del procedimiento y el diagnóstico CIE principal.
--}}
@php
    $study = $study ?? null;
    $tratante = $study?->attendingPhysician() ?? ($doctor ?? null);
    $refiere = $study?->referringPhysician();
    if ($study) {
        $cama = $study->bedAssignments()->with('bed')
            ->orderByRaw('released_at IS NULL DESC')->latest('assigned_at')->first()?->bed?->name;
        $servicio = $study->studyTypes->pluck('name')->join(', ')
            ?: ($study->surgery?->procedure_planned ?: '');
        $dx = $study->diagnoses()
            ->orderByDesc('is_primary')
            ->orderByRaw("CASE kind WHEN 'principal' THEN 0 WHEN 'preoperatorio' THEN 1 ELSE 2 END")
            ->orderBy('id')->first();
        $diagnostico = $dx ? trim(($dx->cie_code ? $dx->cie_code.' · ' : '').$dx->cie_title) : '';
    }
@endphp
<table class="patient-card">
    <tr>
        <td width="16%"><span class="label">Paciente</span></td>
        <td width="40%"><strong>{{ $patient->paternal_last_name }} {{ $patient->maternal_last_name }} {{ $patient->first_name }}</strong></td>
        @php
            $g = $patient->gender;
            $genderLabel = match (strtoupper((string) $g)) {
                'F', 'FEMENINO' => 'Femenino',
                'M', 'MASCULINO' => 'Masculino',
                '' => 'N/D',
                default => ucfirst((string) $g),
            };
        @endphp
        <td width="16%"><span class="label">Edad / Sexo</span></td>
        <td width="28%">{{ $patient->age !== null ? $patient->age . ' años' : 'N/D' }} / {{ $genderLabel }}</td>
    </tr>
    <tr>
        <td><span class="label">Médico tratante</span></td>
        <td>{{ $tratante?->name ?? '—' }}@if ($refiere)<br><span class="label">Refiere: {{ $refiere->name }}</span>@endif</td>
        <td><span class="label">Fecha de nacimiento</span></td>
        <td>{{ $patient->birth_date ? \Carbon\Carbon::parse($patient->birth_date)->format('d/m/Y') : 'N/D' }}</td>
    </tr>
    <tr>
        <td><span class="label">CURP</span></td>
        <td class="tabular-nums">{{ $patient->curp ?: 'N/D' }}</td>
        <td><span class="label">Expediente</span></td>
        <td class="tabular-nums">EXP-{{ str_pad((string) $patient->id, 6, '0', STR_PAD_LEFT) }}</td>
    </tr>
    @if ($study)
        <tr>
            <td><span class="label">Servicio</span></td>
            <td>{{ $servicio ?: '—' }}</td>
            <td><span class="label">Cama</span></td>
            <td>{{ $cama ?: '—' }}</td>
        </tr>
        <tr>
            <td><span class="label">Diagnóstico</span></td>
            <td colspan="3">{{ $diagnostico ?: '—' }}</td>
        </tr>
    @endif
</table>
