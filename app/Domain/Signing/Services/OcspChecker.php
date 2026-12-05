<?php

namespace App\Domain\Signing\Services;

use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Estado de revocación de una e.firma en el OCSP del SAT (openssl ocsp; la extensión PHP no arma peticiones OCSP).
 * Devuelve good | revoked | unknown. "unknown" = sin respuesta: se acepta con gracia limitada (config).
 */
class OcspChecker
{
    public function check(string $certPem, ?string $issuerPem): string
    {
        if (! $issuerPem) {
            return 'unknown';
        }

        $dir = sys_get_temp_dir().'/exclie-ocsp-'.bin2hex(random_bytes(6));
        @mkdir($dir, 0700);
        try {
            file_put_contents("$dir/cert.pem", $certPem);
            file_put_contents("$dir/issuer.pem", $issuerPem);
            $responders = '';
            foreach (glob(rtrim(config('signing.sat_ocsp_dir'), '/').'/*.pem') ?: [] as $f) {
                $responders .= file_get_contents($f);
            }
            file_put_contents("$dir/responders.pem", $responders.$issuerPem);

            $process = new Process([
                'openssl', 'ocsp', '-issuer', "$dir/issuer.pem", '-cert', "$dir/cert.pem",
                '-url', config('signing.ocsp_url'), '-VAfile', "$dir/responders.pem", '-no_nonce',
            ], null, ['OPENSSL_CONF' => resource_path('certs/sat/ocsp-openssl.cnf')]);
            $process->setTimeout((int) config('signing.ocsp_timeout'));
            $process->run();
            $out = $process->getOutput().$process->getErrorOutput();

            return match (true) {
                str_contains($out, 'cert.pem: revoked') => 'revoked',
                str_contains($out, 'cert.pem: good') && str_contains($out, 'Response verify OK') => 'good',
                default => 'unknown',
            };
        } catch (Throwable $e) {
            Log::warning('OCSP SAT sin respuesta', ['error' => $e->getMessage()]);

            return 'unknown';
        } finally {
            array_map('unlink', glob("$dir/*") ?: []);
            @rmdir($dir);
        }
    }
}
