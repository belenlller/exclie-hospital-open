<?php

namespace App\Domain\Signing\Services;

use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;

/** QR PNG como data-URI (DomPDF lo pinta de forma confiable; SVG no). */
final class QrRenderer
{
    public static function dataUri(string $payload, int $scale = 5): string
    {
        return (new QRCode(new QROptions([
            'outputType' => 'png',
            'eccLevel' => EccLevel::M,
            'scale' => $scale,
            'outputBase64' => true,
        ])))->render($payload);
    }
}
