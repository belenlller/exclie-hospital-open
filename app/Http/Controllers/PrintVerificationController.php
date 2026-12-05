<?php

namespace App\Http\Controllers;

use App\Models\PrintedDocument;
use App\Services\PrintTraceService;
use App\Support\ClinicIdentity;

/**
 * Página PÚBLICA a la que lleva el QR del pie de cada impreso.
 *
 * La lee quien recibe el papel (aseguradora, farmacia, otro hospital), así que NO muestra
 * PHI: ni nombre de la paciente, ni diagnóstico, ni quién lo imprimió. Solo confirma que el
 * folio existe, qué tipo de documento es, cuándo se emitió y la huella del contenido.
 */
class PrintVerificationController extends Controller
{
    public function show(string $code)
    {
        $doc = PrintedDocument::where('code', PrintTraceService::normalize($code))->first();

        return response()
            ->view('public.print-verify', [
                'doc' => $doc,
                'org' => ClinicIdentity::current(),
            ], $doc ? 200 : 404);
    }
}
