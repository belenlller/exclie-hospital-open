<?php

namespace App\Domain\Signing\Services;

use RuntimeException;

/**
 * Genera un certificado tipo e.firma de DEMOSTRACIÓN con openssl (en memoria, al sembrar o a petición del médico en
 * modo demo). Lo emite una AC propia rotulada «SIN VALIDEZ LEGAL», nunca el SAT, y su sujeto es evidentemente ficticio.
 * Misma forma que la FIEL (sin OU, RFC en x500UniqueIdentifier) para recorrer el flujo real de custodia y firma.
 */
final class DemoCertificateFactory
{
    private const KEY = ['digest_alg' => 'sha256', 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];

    /** @return array{cer:string,key:string,password:string} .cer en DER y .key PKCS#8 cifrada con la contraseña demo */
    public function make(string $rfc, #[\SensitiveParameter] string $password = SigningDemo::PASSWORD): array
    {
        $caKey = openssl_pkey_new(self::KEY);
        $caCsr = openssl_csr_new(['commonName' => SigningDemo::CA_NAME, 'organizationName' => 'HIS - entorno de demostracion',
            'stateOrProvinceName' => 'Demostracion', 'countryName' => 'MX'], $caKey, self::KEY);
        $caCert = $caCsr ? openssl_csr_sign($caCsr, null, $caKey, 1460, self::KEY + ['x509_extensions' => 'v3_ca'], random_int(1, PHP_INT_MAX)) : false;

        $key = openssl_pkey_new(self::KEY);
        $csr = openssl_csr_new([
            'commonName' => SigningDemo::SUBJECT_NAME,
            'name' => SigningDemo::SUBJECT_NAME,
            'organizationName' => SigningDemo::SUBJECT_NAME,
            'stateOrProvinceName' => 'Demostracion',
            'countryName' => 'MX',
            'x500UniqueIdentifier' => strtoupper($rfc).' / ',
        ], $key, self::KEY);
        $cert = ($csr && $caCert) ? openssl_csr_sign($csr, $caCert, $caKey, 1460, self::KEY + ['x509_extensions' => 'usr_cert'], random_int(1, PHP_INT_MAX)) : false;
        if (! $cert || ! openssl_x509_export($cert, $pem) || ! openssl_pkey_export($key, $keyPem, $password, self::KEY)) {
            throw new RuntimeException('No se pudo generar el certificado de demostración: '.openssl_error_string());
        }

        return [
            'cer' => base64_decode(preg_replace('/-----[^-]+-----|\s+/', '', $pem)),
            'key' => $keyPem,
            'password' => $password,
        ];
    }
}
