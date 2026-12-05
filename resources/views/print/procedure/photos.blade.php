@extends('print.layout')
@section('doc_type', 'Fotografías Clínicas')
@section('doc_folio', '#' . $study->id)
@section('doc_date', 'Fecha: ' . \Carbon\Carbon::parse($study->study_date)->format('d/m/Y'))
@section('content')
    @include('print.partials.patient-card', ['patient' => $study->patient, 'study' => $study, 'doctor' => $study->doctor])

    <h2 class="doc-title">Hoja de Fotografías Clínicas</h2>
    <div class="doc-title-underline"></div>

    <p style="font-size:10px; color:#8a93a3; margin:6px 0 12px;">
        Documento clínico. Las fotografías son datos personales sensibles (LFPDPPP); su uso se
        limita al expediente conforme al consentimiento fotográfico de la paciente.
    </p>

    {{-- En blanco: marcos rotulados por categoría para pegar/anotar las impresiones
         fotográficas mientras no estén cargadas al expediente. --}}
    @if ($isBlank ?? false)
        @foreach ($categories as $key => $label)
            <div style="margin-bottom:12px; page-break-inside:avoid;">
                <span class="label">{{ $label }}</span>
                <table style="width:100%; border-collapse:collapse; margin-top:4px;"><tr>
                    @for ($slot = 0; $slot < 3; $slot++)
                        <td style="width:33%; padding:4px; vertical-align:top;">
                            <div style="border:1px dashed #d7deea; height:4.4cm; border-radius:4px;"></div>
                            <div style="border-bottom:1px solid #d7deea; height:.6cm; margin-top:3px;"></div>
                        </td>
                    @endfor
                </tr></table>
            </div>
        @endforeach
    @endif

    @foreach ($categories as $key => $label)
        @php $group = $photos->where('category', $key); @endphp
        @if ($group->count())
            <div style="margin-bottom:14px;">
                <span class="label">{{ $label }}</span>
                <table style="width:100%; border-collapse:collapse; margin-top:4px;">
                    @foreach ($group->chunk(3) as $row)
                        <tr>
                            @foreach ($row as $ph)
                                <td style="width:33%; padding:4px; vertical-align:top; text-align:center;">
                                    @if ($ph->data_uri)
                                        <img src="{{ $ph->data_uri }}" style="width:100%; max-height:190px; object-fit:cover; border:1px solid #d7deea; border-radius:4px;" />
                                    @else
                                        <div style="height:120px; border:1px dashed #d7deea; border-radius:4px; color:#8a93a3; font-size:10px; line-height:120px;">Imagen no disponible</div>
                                    @endif
                                    <div style="font-size:9px; color:#8a93a3; margin-top:2px;">{{ optional($ph->captured_at)->format('d/m/Y') }}{{ $ph->notes ? ' · '.$ph->notes : '' }}</div>
                                </td>
                            @endforeach
                            @for ($i = $row->count(); $i < 3; $i++)<td style="width:33%;"></td>@endfor
                        </tr>
                    @endforeach
                </table>
            </div>
        @endif
    @endforeach
@endsection
