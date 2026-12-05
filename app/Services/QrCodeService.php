<?php

namespace App\Services;

use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;

/**
 * QR en SVG (bacon-qr-code, PHP puro — sin Imagick ni Chromium) como data URI.
 *
 * Se extrajo de `InterpretationPdfService`, que lo tenía privado, cuando la tarjeta de
 * cliente frecuente necesitó el mismo QR. Copiarlo habría dejado dos generadores
 * que se pueden desincronizar en tamaño y corrección de error.
 */
class QrCodeService
{
    public function dataUri(string $contenido, int $tamano = 220): string
    {
        $renderer = new ImageRenderer(new RendererStyle($tamano, 1), new SvgImageBackEnd());

        return 'data:image/svg+xml;base64,'.base64_encode((new Writer($renderer))->writeString($contenido));
    }
}
