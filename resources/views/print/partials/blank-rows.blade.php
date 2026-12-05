{{--
    Renglones vacíos para llenar a mano, cuando un formato se imprime EN BLANCO
    (el procedimiento todavía no tiene ese documento capturado en el expediente).
    Uso: @include('print.partials.blank-rows', ['cols' => 8, 'rows' => 12])

    `page-break-inside:avoid` en cada renglón: sin él, al saltar de página Chrome parte las
    celdas a la mitad y el impreso sale con renglones cortados (reportado en revisión, 3-ago-2026).
    Por la misma razón el default de renglones es corto (3): más vale que el formato quepa.
--}}
@for ($blankRow = 0; $blankRow < ($rows ?? 3); $blankRow++)
    <tr style="page-break-inside:avoid;">
        @for ($blankCol = 0; $blankCol < ($cols ?? 1); $blankCol++)
            <td style="padding:5px 7px; border:1px solid #d7deea; height:.8cm;">&nbsp;</td>
        @endfor
    </tr>
@endfor
