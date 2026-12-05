{{--
    Estilos de los formatos tipo «papel de la clínica» (F3c: historia clínica, registro de
    enfermería, trans-operatorio, corta estancia, indicaciones). Rejilla con bordes finos,
    franja navy por sección y casillas ☐/☒. Sin anchos fijos en px (la hoja carta los
    desborda: ver ProcedureDocumentPrintTest::test_ningun_impreso_suma_anchos_fijos…).
--}}
<style>
    .fm { width:100%; border-collapse:collapse; font-size:9.5px; table-layout:fixed; }
    .fm td, .fm th { border:1px solid #c9d2e0; padding:3px 5px; vertical-align:top; word-wrap:break-word; }
    .fm th { background:#f1f7f6; color:#1b3556; font-size:8.5px; text-transform:uppercase; letter-spacing:.3px; text-align:left; }
    .fm .c { text-align:center; }
    .fm .r { text-align:right; font-variant-numeric:tabular-nums; }
    .fm .num { font-variant-numeric:tabular-nums; text-align:center; }
    .fm .lbl { color:#5b6472; font-size:8.5px; }
    .fm .blank { height:.55cm; }
    .fm tr { page-break-inside:avoid; }
    .fm .void td { color:#9ca3af; text-decoration:line-through; }
    .band { background:#1d4ed8; color:#fff; font-size:9.5px; font-weight:700; letter-spacing:.5px;
            text-transform:uppercase; padding:4px 9px; margin:10px 0 3px; }
    .muted-note { font-size:8.5px; color:#8a93a3; margin:2px 0 0; }
    .sheet-break { page-break-before:always; }
    .chk { font-family:'DejaVu Sans', sans-serif; }
</style>
