@extends('print.layout')
@section('doc_type', 'Lista de Cocina')
@section('doc_folio', 'Dietas del día')
@section('doc_date', 'Corte: ' . $printedAt->format('d/m/Y H:i'))
@section('content')
    <h2 class="doc-title">Lista de Cocina — Dietas por Cama</h2>
    <div class="doc-title-underline"></div>

    <table style="width:100%; border-collapse:collapse; font-size:11px; margin-bottom:12px;">
        <tr style="background:#f1f7f6;">
            <th style="padding:5px 8px; border:1px solid #d7deea; text-align:left; width:110px;">Área</th>
            <th style="padding:5px 8px; border:1px solid #d7deea; text-align:left; width:80px;">Cama</th>
            <th style="padding:5px 8px; border:1px solid #d7deea; text-align:left;">Paciente</th>
            <th style="padding:5px 8px; border:1px solid #d7deea; text-align:left;">Dieta</th>
            <th style="padding:5px 8px; border:1px solid #d7deea; text-align:left;">Restricciones</th>
            <th style="padding:5px 8px; border:1px solid #d7deea; text-align:left;">Alergias</th>
        </tr>
        @forelse ($censo as $row)
            <tr>
                <td style="padding:5px 8px; border:1px solid #d7deea;">{{ $row['area'] }}</td>
                <td style="padding:5px 8px; border:1px solid #d7deea;">{{ $row['bed_name'] }}</td>
                <td style="padding:5px 8px; border:1px solid #d7deea;">{{ $row['patient_name'] ?? '—' }}</td>
                <td style="padding:5px 8px; border:1px solid #d7deea;">
                    @if ($row['is_npo'])
                        <strong style="color:#b42318;">AYUNO — no preparar charola</strong>
                    @elseif ($row['diet_type'])
                        <strong>{{ $row['diet_type'] }}</strong>
                    @else
                        <span style="color:#b42318;">SIN DIETA ACTIVA — confirmar con el médico</span>
                    @endif
                </td>
                <td style="padding:5px 8px; border:1px solid #d7deea;">{{ $row['restrictions'] ?? '—' }}</td>
                <td style="padding:5px 8px; border:1px solid #d7deea;">
                    @if (!empty($row['allergies']))
                        <strong style="color:#b42318;">{{ implode(', ', $row['allergies']) }}</strong>
                    @else
                        —
                    @endif
                </td>
            </tr>
        @empty
            <tr>
                <td colspan="6" style="padding:8px; border:1px solid #d7deea; text-align:center; color:#8a93a3;">
                    Sin camas ocupadas en este corte.
                </td>
            </tr>
        @endforelse
    </table>

    <p style="font-size:9.5px; color:#8a93a3;">
        Solo dietas con orden activa. Un cambio posterior al corte llega como orden nueva
        (folio DIE-). Orientación alimentaria conforme a NOM-043-SSA2-2012.
    </p>
@endsection
