<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Plantillas de informes para aseguradoras
    |--------------------------------------------------------------------------
    |
    | Carpeta con el formato en blanco de cada aseguradora (`<CLAVE>.pdf`) y su mapa de campos
    | (`<CLAVE>_fields.json`: lista de campos AcroForm, o un objeto con la posición de cada campo
    | para escribir encima). El repositorio NO trae formatos de aseguradoras: son documentos de
    | terceros y cada instalación pone los suyos (ver README). Sin plantillas, la pantalla de
    | informes dice que no hay ninguna.
    |
    */

    'templates_path' => env('INSURANCE_TEMPLATES_PATH') ?: resource_path('insurance-templates'),

];
