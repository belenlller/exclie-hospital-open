<?php

namespace App\Domain\Signing\Services;

use App\Domain\Signing\Contracts\KeyCustodian;
use RuntimeException;

/** Solo dev/tests: KEK derivada de APP_KEY. En PROD se usa KmsKeyCustodian. */
final class LocalKeyCustodian implements KeyCustodian
{
    public const REF = 'local:v1';

    public function wrap(#[\SensitiveParameter] string $dek): array
    {
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);

        return [$nonce.sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($dek, self::REF, $nonce, $this->kek()), self::REF];
    }

    public function unwrap(string $wrapped, string $kekRef): string
    {
        $n = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
        $dek = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($wrapped, $n), $kekRef, substr($wrapped, 0, $n), $this->kek());
        if ($dek === false) {
            throw new RuntimeException('No se pudo abrir la llave de la e.firma.');
        }

        return $dek;
    }

    private function kek(): string
    {
        return hash('sha256', 'his-signing-kek|'.config('app.key'), true);
    }
}
