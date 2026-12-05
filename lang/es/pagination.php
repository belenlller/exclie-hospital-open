<?php

/**
 * El pie de las tablas paginadas mostraba las CLAVES en crudo:
 * «pagination.previous · 1 · pagination.next».
 *
 * El paginador de Laravel arma sus enlaces con `__('pagination.previous')`. Como la aplicación
 * corre en español y este archivo no existía, el traductor no encontraba nada y devolvía la clave
 * tal cual. No era un texto sin traducir: era el nombre interno de la traducción, en pantalla.
 *
 * Las flechas van con `&laquo;`/`&raquo;` porque el paginador imprime estas cadenas como HTML.
 */
return [
    'previous' => '&laquo; Anterior',
    'next' => 'Siguiente &raquo;',
];
