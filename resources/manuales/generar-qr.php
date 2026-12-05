<?php

/*
| Genera los códigos QR de los «enlaces» de un manual (p. ej. la guía de la demostración) y los verifica.
|
|   php resources/manuales/generar-qr.php <slug>
|
| Por cada `capitulos[].enlaces[]` con `url` y `qr` escribe resources/manuales/<slug>/capturas/<qr> (PNG, nivel de
| corrección M) y lo DECODIFICA de vuelta para comprobar que el QR lleva exactamente esa URL. Usa la misma biblioteca
| que los impresos (chillerlan/php-qrcode); el generador de PDF solo embebe los PNG ya hechos.
*/

require __DIR__.'/../../vendor/autoload.php';

use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;

$slug = $argv[1] ?? '';
$dir = __DIR__.'/'.basename($slug);
$manual = json_decode((string) @file_get_contents($dir.'/manual.json'), true);
if (! $slug || ! is_array($manual)) {
    fwrite(STDERR, "Uso: php resources/manuales/generar-qr.php <slug>\n");
    exit(1);
}

$opciones = new QROptions(['outputType' => 'png', 'eccLevel' => EccLevel::M, 'scale' => 8, 'outputBase64' => false, 'quietzoneSize' => 2]);
$errores = 0;
foreach ($manual['capitulos'] ?? [] as $cap) {
    foreach ($cap['enlaces'] ?? [] as $enlace) {
        if (empty($enlace['url']) || empty($enlace['qr'])) {
            continue;
        }
        $archivo = $dir.'/capturas/'.basename($enlace['qr']);
        @mkdir(dirname($archivo), 0755, true);
        file_put_contents($archivo, (new QRCode($opciones))->render($enlace['url']));
        $leido = (string) (new QRCode(new QROptions(['readerUseImagickIfAvailable' => false])))->readFromFile($archivo);
        $ok = $leido === $enlace['url'];
        $errores += $ok ? 0 : 1;
        echo ($ok ? '  ✓ ' : '  ✗ ').basename($archivo).' → '.$leido.PHP_EOL;
    }
}
exit($errores ? 1 : 0);
