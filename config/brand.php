<?php

/*
|--------------------------------------------------------------------------
| Marca de la instalación (imágenes)
|--------------------------------------------------------------------------
|
| El NOMBRE de la clínica y sus datos de contacto son datos: se capturan en Configuración →
| Datos de la empresa (App\Support\ClinicIdentity). Aquí van solo las IMÁGENES de la marca y el
| nombre del producto, que no cambian por usuario y viven fuera de la base.
|
| Las rutas son relativas a public/ (por ejemplo "brand/logo.png"). Una ruta vacía, o un archivo
| que no existe, deja el logotipo tipográfico: el nombre de la clínica escrito, sin imagen. El
| repositorio no trae imágenes de ninguna clínica.
|
*/

return [

    // Nombre del producto (pestaña del navegador sin clínica capturada, modo demo, FHIR).
    'product' => env('BRAND_PRODUCT') ?: 'Exclie Hospital',

    // Logotipo para fondo claro (login, portal de pacientes).
    'logo' => env('BRAND_LOGO', ''),

    // Logotipo en blanco para la franja de color del encabezado de los impresos.
    'logo_dark' => env('BRAND_LOGO_DARK', ''),

    // Símbolo cuadrado: menú lateral, favicon y pie de los impresos.
    'symbol' => env('BRAND_SYMBOL', ''),

    // Patrón de fondo del panel de bienvenida del login. Vacío = color liso.
    'pattern' => env('BRAND_PATTERN', ''),

    // Línea corta bajo el nombre de la clínica en el menú lateral. Vacío = no se pinta.
    'tagline' => env('BRAND_TAGLINE', ''),

];
