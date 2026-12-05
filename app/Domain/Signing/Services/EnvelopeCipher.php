<?php

namespace App\Domain\Signing\Services;

use App\Domain\Signing\Contracts\KeyCustodian;
use RuntimeException;

/** Sobre: XChaCha20-Poly1305 con DEK aleatoria; la DEK la envuelve el custodio (KMS). */
final class EnvelopeCipher
{
    public function __construct(private readonly KeyCustodian $custodian) {}

    /** @return array{ciphertext:string,nonce:string,dek_wrapped:string,kek_ref:string} */
    public function seal(#[\SensitiveParameter] string $plaintext, string $aad): array
    {
        $dek = sodium_crypto_aead_xchacha20poly1305_ietf_keygen();
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $ciphertext = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plaintext, $aad, $nonce, $dek);
        [$wrapped, $ref] = $this->custodian->wrap($dek);
        sodium_memzero($dek);

        return ['ciphertext' => $ciphertext, 'nonce' => $nonce, 'dek_wrapped' => $wrapped, 'kek_ref' => $ref];
    }

    public function open(string $ciphertext, string $nonce, string $wrapped, string $kekRef, string $aad): string
    {
        // Se abre con el custodio que la cerró: una llave custodiada en local (demo) no se manda a KMS.
        $custodian = $kekRef === LocalKeyCustodian::REF ? new LocalKeyCustodian : $this->custodian;
        $dek = $custodian->unwrap($wrapped, $kekRef);
        $plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt($ciphertext, $aad, $nonce, $dek);
        sodium_memzero($dek);
        if ($plain === false) {
            throw new RuntimeException('El sobre de la e.firma no se pudo abrir (dato alterado).');
        }

        return $plain;
    }
}
