<?php

namespace App\Domain\Signing\Services;

use App\Domain\Signing\Contracts\KeyCustodian;
use Google\Cloud\Kms\V1\Client\KeyManagementServiceClient;
use Google\Cloud\Kms\V1\DecryptRequest;
use Google\Cloud\Kms\V1\EncryptRequest;
use RuntimeException;

/**
 * KEK en Cloud KMS (SIGNING_KMS_KEY). Solo la cuenta de servicio de Cloud Run debe tener
 * cryptoKeyEncrypterDecrypter sobre esa llave: la DEK envuelta sola no sirve fuera de GCP.
 * Transporte REST (la imagen no trae la extensión grpc); credenciales = ADC del servicio.
 */
final class KmsKeyCustodian implements KeyCustodian
{
    public function wrap(#[\SensitiveParameter] string $dek): array
    {
        $resp = $this->client()->encrypt(EncryptRequest::build($this->keyName(), $dek));

        // name trae la versión de la llave que cifró (rotación).
        return [$resp->getCiphertext(), (string) $resp->getName()];
    }

    public function unwrap(string $wrapped, string $kekRef): string
    {
        return $this->client()->decrypt(DecryptRequest::build($this->keyName(), $wrapped))->getPlaintext();
    }

    private function keyName(): string
    {
        return (string) (config('signing.kms_key') ?: throw new RuntimeException('Falta SIGNING_KMS_KEY para custodiar la e.firma.'));
    }

    private function client(): KeyManagementServiceClient
    {
        return new KeyManagementServiceClient(['transport' => 'rest']);
    }
}
