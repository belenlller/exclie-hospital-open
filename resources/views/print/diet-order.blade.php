@extends('print.layout')
@section('doc_type', 'Orden de Dieta')
@section('doc_folio', $order->folio)
@section('doc_date', 'Fecha: ' . $order->starts_at->format('d/m/Y H:i'))
@section('content')
    @include('print.partials.patient-card', ['patient' => $order->patient, 'doctor' => null])

    <h2 class="doc-title">Orden de Dieta del Episodio</h2>
    <div class="doc-title-underline"></div>

    <table style="width:100%; border-collapse:collapse; font-size:11px; margin-bottom:12px;">
        <tr style="background:#f1f7f6;">
            <th style="padding:5px 8px; border:1px solid #d7deea; text-align:left;">Dieta indicada</th>
            <th style="padding:5px 8px; border:1px solid #d7deea; text-align:left; width:150px;">Inicio</th>
            <th style="padding:5px 8px; border:1px solid #d7deea; text-align:left; width:110px;">Estado</th>
        </tr>
        <tr>
            <td style="padding:5px 8px; border:1px solid #d7deea;">
                <strong>{{ $order->dietType->name }}</strong>
                @if ($order->dietType->is_npo)
                    — <strong style="color:#b42318;">AYUNO: no administrar alimentos por vía oral</strong>
                @endif
            </td>
            <td style="padding:5px 8px; border:1px solid #d7deea;">{{ $order->starts_at->format('d/m/Y H:i') }}</td>
            <td style="padding:5px 8px; border:1px solid #d7deea;">{{ $order->status_label }}</td>
        </tr>
    </table>

    @if ($order->patient?->allergies?->isNotEmpty())
        <div style="margin-bottom:12px; border:1px solid #f2c4c4; background:#fdf3f3; padding:6px 8px;">
            <span class="label" style="color:#b42318;">Alergias del paciente</span>
            <div class="section-body">
                <strong>{{ $order->patient->allergies->map(fn ($a) => $a->substance . ($a->severity ? " ({$a->severity})" : ''))->implode(', ') }}</strong>
            </div>
        </div>
    @endif

    @if ($order->restrictions)
        <div style="margin-bottom:12px;">
            <span class="label">Restricciones</span>
            <div class="section-body">{{ $order->restrictions }}</div>
        </div>
    @endif

    @if ($order->indications)
        <div style="margin-bottom:12px;">
            <span class="label">Indicaciones</span>
            <div class="section-body">{!! nl2br(e($order->indications)) !!}</div>
        </div>
    @endif

    @if (! empty($order->meal_plan))
        <table style="width:100%; border-collapse:collapse; font-size:11px; margin-bottom:12px;">
            <tr style="background:#f1f7f6;">
                <th style="padding:5px 8px; border:1px solid #d7deea; text-align:left; width:130px;">Tiempo de comida</th>
                <th style="padding:5px 8px; border:1px solid #d7deea; text-align:left;">Indicación</th>
            </tr>
            @foreach (\App\Models\DietOrder::MEAL_SLOTS as $slot => $slotLabel)
                @if (! empty($order->meal_plan[$slot]))
                    <tr>
                        <td style="padding:5px 8px; border:1px solid #d7deea;"><strong>{{ $slotLabel }}</strong></td>
                        <td style="padding:5px 8px; border:1px solid #d7deea;">{{ $order->meal_plan[$slot] }}</td>
                    </tr>
                @endif
            @endforeach
        </table>
    @endif

    <p style="font-size:9.5px; color:#8a93a3;">
        La orden de dieta forma parte del expediente clínico del episodio; los cambios se registran
        como órdenes nuevas (NOM-004-SSA3-2012). Orientación alimentaria conforme a NOM-043-SSA2-2012.
    </p>

    <table style="width:100%; margin-top:48px;">
        <tr>
            <td style="width:50%; text-align:center;">
                <div style="border-top:1px solid #333; margin:0 30px; padding-top:4px; font-size:10px;">
                    {{ $order->orderedBy?->name ?? 'Médico que indica' }}<br>Indicó
                </div>
            </td>
            <td style="width:50%; text-align:center;">
                <div style="border-top:1px solid #333; margin:0 30px; padding-top:4px; font-size:10px;">
                    Nutrición / Cocina<br>Recibió
                </div>
            </td>
        </tr>
    </table>
@endsection
