<?php

namespace App\Http\Controllers\Signing;

use App\Domain\Signing\Services\DocumentTypes;
use App\Domain\Signing\Services\Nom151Stamper;
use App\Http\Controllers\Controller;
use App\Models\IssuedDocument;
use App\Support\Institution;
use Illuminate\Http\Response;

/**
 * Verificación pública del QR (farmacia, laboratorio, otro hospital, aseguradora): sin login, sin diagnóstico ni texto
 * clínico (paciente solo con iniciales), estado vigente/cancelado y comprobación de la firma contra el certificado
 * guardado. Token de 128 bits; 404 uniforme ante cualquier token inválido. La cadena original NO se publica (M5):
 * aquí salen la huella, el sello y el certificado.
 */
class PublicDocumentVerificationController extends Controller
{
    public function show(string $token, Nom151Stamper $nom151): Response
    {
        $doc = $this->find($token);
        $s = $doc->snapshotData();
        $pub = openssl_pkey_get_public($doc->certificate->certificatePem());
        // Revisión 2026-11-25 (H8): la página PINTA el snapshot pero la firma se comprobaba sobre
        // `canonical_string`. Un snapshot editado en la base (otro médico, otra fecha) salía bajo
        // «Documento auténtico» porque la cadena firmada seguía intacta. Ahora además lo que se
        // pinta tiene que ser exactamente lo firmado.
        $signatureOk = $pub && openssl_verify($doc->canonical_string, base64_decode($doc->signature), $pub, OPENSSL_ALGO_SHA256) === 1
            && hash_equals($doc->content_sha256, hash('sha256', $doc->canonical_string))
            && hash_equals($doc->canonical_string, \App\Domain\Signing\Services\CanonicalJson::signable($s));

        return response()->view('public.verify-document', [
            'doc' => $doc,
            's' => $s,
            'signatureOk' => $signatureOk,
            'nom151Ok' => $nom151->verify($doc),
            'initials' => $this->initials($s['patient']['nombre'] ?? ''),
            'typeLabel' => DocumentTypes::label($doc->type),
            'tz' => (string) config('app.timezone'),
            'institution' => $s['establishment']['nombre'] ?? Institution::displayName(),
            // H8: demostración también si lo firmó un certificado de demostración.
            'isDemo' => $doc->is_demo || ! empty($s['demo']) || (bool) $doc->certificate?->is_demo,
            'cancelacionOk' => \App\Domain\Signing\Actions\CancelIssuedDocumentAction::signatureValid($doc),
        ])->header('X-Robots-Tag', 'noindex, nofollow')->header('Cache-Control', 'no-store');
    }

    /**
     * Sello y huella del documento para comprobarlo FUERA de este sistema, sin la cadena original.
     *
     * M5 (revisión de seguridad 2026-11-23): esto entregaba la cadena original completa —nombre
     * del paciente, contexto y contenido clínico— a cualquiera con el enlace del QR, mientras la
     * página de al lado muestra solo iniciales. La verificabilidad no la necesita:
     *  · el sello es RSA PKCS#1 v1.5 sobre el SHA-256 de la cadena, así que con la huella, el sello
     *    y el certificado cualquiera comprueba con OpenSSL que la e.firma firmó ESA huella;
     *  · quien tiene el documento (el papel trae la misma huella y el mismo sello) confirma que es
     *    el suyo, y el sistema ya verificó la firma contra la cadena completa en la página;
     *  · la constancia NOM-151 ampara el SHA-256 de cadena + "\n" + sello, que también se publica.
     * La cadena completa la obtiene el personal con permiso sobre el expediente
     * (`/documentos-firmados/{uuid}/cadena.txt`, con bitácora) y, por ese medio, el titular.
     */
    public function seal(string $token, Nom151Stamper $nom151): Response
    {
        $doc = $this->find($token);
        $estado = $doc->isCancelled() ? 'cancelado' : 'vigente';
        $huella151 = $doc->nom151_status === Nom151Stamper::STAMPED ? "huella_nom151: {$nom151->digest($doc)}\n" : '';

        $texto = "documento: {$doc->folio_display}\n"
            ."tipo: ".DocumentTypes::label($doc->type)."\n"
            ."emitido: {$doc->issued_at?->toIso8601String()}\n"
            ."estado: {$estado}\n"
            ."algoritmo: {$doc->signature_alg}\n"
            ."certificado: {$doc->certificate_serial}\n"
            ."sha256_cadena_original: {$doc->content_sha256}\n"
            .$huella151
            ."sello:\n{$doc->signature}\n\n"
            ."La cadena original contiene datos personales y clínicos del paciente y no se publica aquí.\n"
            ."La entrega el establecimiento al titular o a quien tenga permiso sobre el expediente.\n\n"
            ."Comprobar el sello sin la cadena (OpenSSL):\n"
            ."  1. Descargue el certificado (certificado.cer) de esta misma página.\n"
            ."  2. openssl x509 -inform DER -in certificado.cer -pubkey -noout > llave.pem\n"
            ."  3. Guarde la huella en binario: echo <sha256_cadena_original> | xxd -r -p > huella.bin\n"
            ."  4. Guarde el sello en binario: echo '<sello>' | base64 -d > sello.bin\n"
            ."  5. openssl pkeyutl -verify -pubin -inkey llave.pem -in huella.bin -sigfile sello.bin -pkeyopt digest:sha256\n"
            ."Quien tenga la cadena original comprueba además que su SHA-256 es la huella de arriba.\n";

        return response($texto, 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'X-Robots-Tag' => 'noindex, nofollow',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function certificate(string $token): Response
    {
        $doc = $this->find($token);

        return response($doc->certificate->cer_der, 200, [
            'Content-Type' => 'application/pkix-cert',
            'Content-Disposition' => 'attachment; filename="'.$doc->certificate_serial.'.cer"',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }

    public function nom151(string $token): Response
    {
        $doc = $this->find($token);
        abort_unless($doc->nom151_status === Nom151Stamper::STAMPED && $doc->nom151_receipt, 404);

        return response($doc->nom151_receipt, 200, [
            'Content-Type' => 'application/timestamp-reply',
            'Content-Disposition' => 'attachment; filename="'.$doc->folio_display.'-nom151.tsr"',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }

    private function find(string $token): IssuedDocument
    {
        abort_unless(preg_match('/^[A-Za-z0-9]{32}$/', $token), 404);

        return IssuedDocument::where('verification_token', $token)->with(['certificate', 'replacedBy'])->firstOrFail();
    }

    private function initials(string $name): string
    {
        return collect(preg_split('/\s+/u', trim($name)) ?: [])->filter()->map(fn ($w) => mb_strtoupper(mb_substr($w, 0, 1)).'.')->implode(' ');
    }
}
