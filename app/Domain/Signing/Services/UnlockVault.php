<?php

namespace App\Domain\Signing\Services;

use App\Models\SigningCertificate;
use App\Models\SigningEvent;
use App\Models\SigningUnlock;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Validation\ValidationException;
use PhpCfdi\Credentials\Credential;
use Throwable;

/**
 * Ventana de firma por jornada. Al desbloquear, la contraseña de la e.firma se sella con una llave aleatoria (Ks) que
 * vive SOLO en una cookie httpOnly del navegador del médico; la BD guarda lo sellado. Ni la BD ni la cookie solas
 * permiten firmar. Cada firma abre la .key (sobre + KMS) con esa contraseña, en memoria.
 */
final class UnlockVault
{
    public function __construct(private readonly EnvelopeCipher $envelope) {}

    /** Abre la ventana. Devuelve la cookie a adjuntar a la respuesta. */
    public function unlock(User $user, #[\SensitiveParameter] string $password, Request $request): \Symfony\Component\HttpFoundation\Cookie
    {
        $cert = SigningCertificate::activeFor($user);
        if (! $cert) {
            throw ValidationException::withMessages(['password' => 'Primero sube tu e.firma.']);
        }

        // Revisión 2026-11-25 (H10): contar y probar no eran un solo paso; una ráfaga en paralelo
        // leía el mismo conteo y probaba más de 5 contraseñas por hora. Ahora los intentos de una
        // cuenta van de uno en uno.
        try {
            \Illuminate\Support\Facades\Cache::lock('efirma-desbloqueo:'.$user->id, 30)->block(15, fn () => $this->probar($user, $cert, $password));
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException) {
            throw ValidationException::withMessages(['password' => 'Hay otro intento de desbloqueo en curso. Intenta de nuevo en unos segundos.']);
        }
        // H12: las ventanas vencidas ya no guardan la contraseña sellada.
        $this->purgeExpired();

        $this->lock($user, 'relock');

        $ks = sodium_crypto_aead_xchacha20poly1305_ietf_keygen();
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $unlock = new SigningUnlock([
            'user_id' => $user->id,
            'certificate_id' => $cert->id,
            'session_hash' => $this->sessionHash($request),
            'nonce' => $nonce,
            'sealed_key' => '',
            'expires_at' => now()->addHours((int) config('signing.unlock_hours')),
            'ip' => $request->ip(),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 255),
        ]);
        $unlock->id = (string) \Illuminate\Support\Str::uuid();
        $unlock->sealed_key = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($password, $this->aad($unlock), $nonce, $ks);
        $unlock->save();

        SigningEvent::record('unlocked', $user, ['certificate_id' => $cert->id, 'unlock_id' => $unlock->id], ['expires_at' => $unlock->expires_at->toIso8601String()]);

        $tz = (string) config('app.timezone');
        rescue(fn () => $user->notify(new \App\Notifications\SigningUnlockedNotification(
            now()->setTimezone($tz)->format('d/m/Y H:i'),
            $unlock->expires_at->copy()->setTimezone($tz)->format('H:i'),
            $request->ip(),
            mb_substr((string) $request->userAgent(), 0, 120),
        )), report: true);

        $value = $unlock->id.'.'.sodium_bin2base64($ks, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        sodium_memzero($ks);

        // Un nombre __Host- exige Secure, path=/ y sin dominio; detrás del balanceador de Cloud Run isSecure()
        // puede ser falso aunque el navegador vea HTTPS, así que se fuerza.
        $name = (string) config('signing.unlock_cookie');
        $secure = str_starts_with($name, '__Host-') || $request->isSecure();

        return Cookie::make($name, $value, (int) config('signing.unlock_hours') * 60, '/', null, $secure, true, false, 'strict');
    }

    private function probar(User $user, SigningCertificate $cert, #[\SensitiveParameter] string $password): void
    {
        $failures = SigningEvent::where('user_id', $user->id)->where('event', 'unlock_failed')
            ->where('created_at', '>=', now()->subHour())->count();
        if ($failures >= (int) config('signing.unlock_max_failures_per_hour')) {
            throw ValidationException::withMessages(['password' => 'Demasiados intentos. Espera una hora e intenta de nuevo.']);
        }

        try {
            $this->credential($cert, $password);
        } catch (Throwable) {
            SigningEvent::record('unlock_failed', $user, ['certificate_id' => $cert->id]);
            throw ValidationException::withMessages(['password' => 'Contraseña de la e.firma incorrecta.']);
        }
    }

    /**
     * Revisión 2026-11-25 (H12): solo `lock()` vaciaba `sealed_key`; una ventana que vencía sola
     * guardaba para siempre la contraseña de la e.firma (cifrada con una llave que vive en la
     * cookie del navegador). Al vencer ya no sirve: se vacía. Corre al desbloquear y al firmar.
     */
    public function purgeExpired(?User $user = null): int
    {
        return SigningUnlock::where('expires_at', '<', now())->where('sealed_key', '!=', '')
            ->when($user, fn ($q) => $q->where('user_id', $user->id))
            ->update(['sealed_key' => '']);
    }

    /** Credencial lista para firmar si la ventana está abierta en ESTE navegador y sesión; si no, null. */
    public function current(User $user, Request $request): ?array
    {
        $this->purgeExpired($user);
        [$unlock, $ks] = $this->openUnlock($user, $request);
        if (! $unlock) {
            return null;
        }
        $password = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt($unlock->sealed_key, $this->aad($unlock), $unlock->nonce, $ks);
        sodium_memzero($ks);
        if ($password === false) {
            return null;
        }
        $cert = SigningCertificate::find($unlock->certificate_id);
        if (! $cert || ! $cert->isUsable()) {
            return null;
        }

        return ['credential' => $this->credential($cert, $password), 'certificate' => $cert, 'unlock' => $unlock];
    }

    public function isOpen(User $user, Request $request): ?SigningUnlock
    {
        return $this->openUnlock($user, $request)[0];
    }

    public function lock(User $user, string $reason = 'manual'): void
    {
        $open = SigningUnlock::where('user_id', $user->id)->whereNull('revoked_at')->get();
        foreach ($open as $u) {
            $u->forceFill(['revoked_at' => now(), 'sealed_key' => ''])->save();
            SigningEvent::record('locked', $user, ['certificate_id' => $u->certificate_id, 'unlock_id' => $u->id], ['motivo' => $reason]);
        }
    }

    public function credential(SigningCertificate $cert, #[\SensitiveParameter] string $password): Credential
    {
        $key = $this->envelope->open($cert->key_ciphertext, $cert->key_nonce, $cert->dek_wrapped, $cert->kek_ref, self::keyAad($cert->user_id, $cert->cer_sha256));

        return Credential::create($cert->cer_der, $key, $password);
    }

    public static function keyAad(int $userId, string $cerSha256): string
    {
        return "his-efirma|user:{$userId}|cer:{$cerSha256}";
    }

    /** @return array{0:?SigningUnlock,1:?string} */
    private function openUnlock(User $user, Request $request): array
    {
        $raw = (string) $request->cookie(config('signing.unlock_cookie'));
        if (! str_contains($raw, '.')) {
            return [null, null];
        }
        [$id, $b64] = explode('.', $raw, 2);
        $unlock = SigningUnlock::where('id', $id)->where('user_id', $user->id)->whereNull('revoked_at')
            ->where('expires_at', '>', now())->first();
        if (! $unlock || (config('signing.bind_session') && ! hash_equals($unlock->session_hash, $this->sessionHash($request)))) {
            return [null, null];
        }
        try {
            $ks = sodium_base642bin($b64, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        } catch (Throwable) {
            return [null, null];
        }

        return [$unlock, $ks];
    }

    private function aad(SigningUnlock $u): string
    {
        return "his-unlock|{$u->id}|user:{$u->user_id}|cert:{$u->certificate_id}|{$u->session_hash}";
    }

    private function sessionHash(Request $request): string
    {
        return hash('sha256', 'esign|'.($request->hasSession() ? $request->session()->getId() : ''));
    }
}
