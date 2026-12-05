{{-- Diagnósticos CIE del procedimiento. Espera: $diagnoses (Collection de StudyDiagnosis). --}}
@if (!empty($diagnoses) && count($diagnoses))
    @php $kindLabels = ['preop' => 'Preoperatorio', 'postop' => 'Postoperatorio', 'principal' => 'Principal']; @endphp
    <div style="margin-bottom:10px;">
        <span class="label">Diagnósticos (CIE-10 / CIE-11)</span>
        <table style="width:100%; border-collapse:collapse; font-size:10.5px; margin-top:3px;">
            @foreach ($diagnoses as $dx)
                <tr>
                    <td style="padding:2px 6px; width:90px;" class="tabular-nums"><strong>{{ $dx->cie_code ?: '—' }}</strong></td>
                    <td style="padding:2px 6px;">{{ $dx->cie_title }}</td>
                    <td style="padding:2px 6px; width:120px; text-align:right; color:#5b6472;">
                        {{ $kindLabels[$dx->kind] ?? '' }}@if($dx->is_primary) · principal @endif
                    </td>
                </tr>
            @endforeach
        </table>
    </div>
@endif
