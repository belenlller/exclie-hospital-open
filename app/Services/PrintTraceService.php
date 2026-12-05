<?php

namespace App\Services;

use App\Models\PrintedDocument;

/**
 * Folio opaco + QR trazable para TODA hoja membretada.
 *
 * Lo invoca `print/layout.blade.php`, que es el embudo único de los impresos carta: así ningún
 * impreso nuevo puede salir sin folio por olvido de su controlador. El folio interno de cada
 * documento (`#id`, `EXP-000123`, número de recibo) se conserva; éste es el que se verifica.
 */
class PrintTraceService
{
    /** Sin 0/O, 1/I/L: se dicta y se teclea desde el papel. 31^12 ≈ 7.9·10^17 combinaciones. */
    private const ALPHABET = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';

    private const LENGTH = 12;

    public function issue(string $documentType, string $content): PrintedDocument
    {
        $type = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($documentType))));

        return PrintedDocument::create([
            'code' => $this->uniqueCode(),
            'document_type' => mb_substr($type !== '' ? $type : 'Documento clínico', 0, 120),
            'route_name' => request()->route()?->getName(),
            'path' => mb_substr('/'.ltrim(request()->path(), '/'), 0, 255),
            'content_hash' => hash('sha256', $content),
            'issued_by' => auth()->id(),
            'issued_at' => now(),
        ]);
    }

    /** Acepta el código como se lee en papel: con guiones, espacios o minúsculas. */
    public static function normalize(string $code): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code));
    }

    private function uniqueCode(): string
    {
        do {
            $code = '';
            for ($i = 0; $i < self::LENGTH; $i++) {
                $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
            }
        } while (PrintedDocument::where('code', $code)->exists());

        return $code;
    }
}
