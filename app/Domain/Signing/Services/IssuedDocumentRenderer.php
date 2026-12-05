<?php

namespace App\Domain\Signing\Services;

use App\Models\IssuedDocument;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;

/**
 * Impreso del documento emitido sobre el membrete del hospital (print.layout, se imprime desde el navegador como
 * el resto de los impresos del HIS). Se pinta SIEMPRE desde el snapshot firmado: lo que sale en papel es
 * exactamente lo que ampara la firma, aunque el registro de origen cambie después.
 */
final class IssuedDocumentRenderer
{
    public function view(IssuedDocument $doc): View
    {
        $s = $doc->snapshotData();
        $tz = (string) config('app.timezone');
        $view = view()->exists('print.signed.'.$doc->type) ? 'print.signed.'.$doc->type : 'print.signed.generic';

        return view($view, [
            'doc' => $doc,
            's' => $s,
            'i' => $s['issuer'] ?? [],
            'e' => $s['establishment'] ?? [],
            'p' => $s['patient'] ?? [],
            'c' => $s['content'] ?? [],
            'ctx' => $s['context'] ?? [],
            'typeLabel' => DocumentTypes::label($doc->type),
            'local' => fn (?string $utc) => $utc ? Carbon::parse($utc)->setTimezone($tz)->format('d/m/Y H:i') : '',
            'qr' => QrRenderer::dataUri($doc->verificationUrl()),
            'isBlank' => false,
        ]);
    }
}
