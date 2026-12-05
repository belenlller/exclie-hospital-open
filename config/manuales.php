<?php

return [

    /*
    |---------------------------------------------------------------------------
    | Dónde viven los manuales de la zona «Entrenamiento»
    |---------------------------------------------------------------------------
    |
    | El contenido se VERSIONA EN EL REPO (plan del 29-ago-2026 §4): así la regla
    | «el manual se actualiza con cada cambio del sistema» se puede verificar en el
    | diff. Ver `resources/manuales/README.md` para el esquema de cada manual.
    |
    | Es configurable únicamente para que las pruebas puedan apuntar a un juego de
    | manuales de laboratorio sin tocar los del repo. En producción NO se cambia:
    | mover el contenido fuera del repo rompería la regla que lo puso ahí.
    |
    */

    'path' => env('MANUALES_PATH', resource_path('manuales')),

];
