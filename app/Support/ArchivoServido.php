<?php

namespace App\Support;

use Illuminate\Contracts\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Cómo se sirve un archivo que SUBIÓ alguien (revisión de seguridad 2026-11-25, A1).
 *
 * El portal del paciente guardaba el tipo de archivo que declaraba el navegador y luego lo
 * servía tal cual y `inline`. Un desconocido creaba su cuenta, subía un archivo que empieza
 * como PDF (pasa `mimes:pdf`) declarado `text/html`, y cuando Admisión lo abría el servidor
 * respondía `text/html; inline`: su script corría en la sesión del personal. Lo mismo con un
 * WebP políglota declarado `text/javascript`.
 *
 * Aquí el tipo NO sale del navegador ni de la base: se detecta del contenido en disco. Solo los
 * tipos que el navegador pinta sin ejecutar nada (PDF e imágenes rasterizadas) se muestran en
 * línea; cualquier otro se entrega como descarga `application/octet-stream`.
 */
final class ArchivoServido
{
    /** Tipos que se pueden abrir en el navegador. SVG queda fuera a propósito: lleva scripts. */
    public const EN_LINEA = ['application/pdf', 'image/png', 'image/jpeg', 'image/webp', 'image/gif'];

    /** Tipo detectado del contenido (no del nombre ni del navegador). */
    public static function tipoReal(Filesystem $disk, string $path): string
    {
        try {
            $tipo = strtolower(trim((string) $disk->mimeType($path)));
        } catch (\Throwable) {
            $tipo = '';
        }

        return $tipo !== '' ? $tipo : 'application/octet-stream';
    }

    /** Respuesta por partes: en línea si es un tipo seguro, si no como descarga opaca. */
    public static function responder(Filesystem $disk, string $path, string $nombre, array $cabeceras = []): StreamedResponse
    {
        $tipo = self::tipoReal($disk, $path);
        $seguro = in_array($tipo, self::EN_LINEA, true);
        $cabeceras = ['X-Content-Type-Options' => 'nosniff'] + $cabeceras;

        return $seguro
            ? $disk->response($path, $nombre, ['Content-Type' => $tipo] + $cabeceras, 'inline')
            : $disk->download($path, $nombre, ['Content-Type' => 'application/octet-stream'] + $cabeceras);
    }
}
