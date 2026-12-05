<?php

namespace App\Domain\Signing\Services;

use App\Models\User;
use Illuminate\Validation\ValidationException;
use PhpCfdi\Credentials\Certificate;
use PhpCfdi\Credentials\Credential;
use Throwable;

/**
 * Valida una e.firma (FIEL) del SAT antes de aceptarla en custodia: que sea FIEL (no CSD), emitida por una AC del SAT
 * de confianza (resources/certs/sat/ac), vigente, del RFC del médico y que la .key corresponda y abra con su contraseña.
 */
final class CertificateInspector
{
    /** @return array{credential:Credential,certificate:Certificate,issuer_pem:?string,demo:bool} */
    public function inspect(string $cerBytes, #[\SensitiveParameter] string $keyBytes, #[\SensitiveParameter] string $password, User $user): array
    {
        try {
            $certificate = new Certificate($cerBytes);
        } catch (Throwable) {
            $this->fail('cer', 'El archivo .cer no es un certificado válido.');
        }

        if (! $certificate->satType()->isFiel()) {
            $this->fail('cer', 'Ese certificado es un Certificado de Sello Digital (CSD, para facturar). Necesitamos tu e.firma (FIEL).');
        }

        // Certificado de DEMOSTRACIÓN: solo en modo demo, y sin cadena del SAT (no la tiene).
        $demo = SigningDemo::isDemoCertificate($certificate);
        if ($demo && ! SigningDemo::active()) {
            $this->fail('cer', 'Ese es un certificado de DEMOSTRACIÓN, sin validez legal: en la instalación real se requiere la e.firma vigente del SAT.');
        }
        // Revisión 2026-11-25 (H3): en demostración la custodia es LOCAL (sin servicio de llaves) y
        // las cuentas se comparten entre visitantes. Una e.firma REAL subida aquí quedaba guardada
        // así y seguía firmando como auténtica al pasar a datos reales. En la demo solo se usa el
        // certificado de demostración.
        if (! $demo && SigningDemo::active()) {
            $this->fail('cer', 'En la demostración no se sube una e.firma real: use el certificado de demostración. La e.firma del SAT se carga en la instalación real.');
        }

        $issuerPem = $demo ? null : $this->issuerPem($certificate);
        // Revisión 2026-11-25 (H15): `SIGNING_VERIFY_CHAIN=false` apagaba la cadena del SAT sin
        // ninguna guarda. Con datos reales o en producción la cadena se exige siempre.
        $exigeCadena = config('signing.verify_chain') || \App\Support\ClinicMode::esReal() || app()->environment('production');
        if (! $demo && $exigeCadena && ! $issuerPem) {
            $this->fail('cer', 'El certificado no fue emitido por una autoridad certificadora del SAT reconocida.');
        }

        if (! now()->between($certificate->validFromDateTime(), $certificate->validToDateTime())) {
            $this->fail('cer', 'Tu e.firma no está vigente (válida del '.$certificate->validFromDateTime()->format('d/m/Y')
                .' al '.$certificate->validToDateTime()->format('d/m/Y').'). Renuévala en el SAT.');
        }

        $userRfc = strtoupper(preg_replace('/\s+/', '', (string) $user->rfc));
        if ($userRfc === '') {
            $this->fail('cer', 'Captura tu RFC en tus datos profesionales antes de subir la e.firma.');
        }
        if ($userRfc !== strtoupper($certificate->rfc())) {
            $this->fail('cer', 'La e.firma es del RFC '.$certificate->rfc().' y tus datos profesionales dicen '.$userRfc.'. Deben coincidir.');
        }

        try {
            $credential = Credential::create($cerBytes, $keyBytes, $password);
        } catch (Throwable $e) {
            $msg = str_contains(strtolower($e->getMessage()), 'belong')
                ? 'La llave (.key) no corresponde a este certificado (.cer).'
                : 'No se pudo abrir la llave (.key): revisa la contraseña de tu e.firma.';
            $this->fail('key', $msg);
        }

        $probe = 'his-probe|'.bin2hex(random_bytes(8));
        if (! $certificate->publicKey()->verify($probe, $credential->sign($probe, OPENSSL_ALGO_SHA256), OPENSSL_ALGO_SHA256)) {
            $this->fail('key', 'La llave (.key) no corresponde a este certificado (.cer).');
        }

        return ['credential' => $credential, 'certificate' => $certificate, 'issuer_pem' => $issuerPem, 'demo' => $demo];
    }

    /** PEM de la AC del SAT que firmó el certificado, o null. */
    public function issuerPem(Certificate $certificate): ?string
    {
        foreach (glob(rtrim(config('signing.sat_ca_dir'), '/').'/*.pem') ?: [] as $file) {
            $ca = (string) file_get_contents($file);
            $pub = openssl_pkey_get_public($ca);
            if ($pub && openssl_x509_verify($certificate->pem(), $pub) === 1) {
                return $ca;
            }
        }

        return null;
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
