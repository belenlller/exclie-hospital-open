<?php

namespace App\Domain\Signing\Services;

use App\Models\IssuedDocument;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * NOM-151-SCFI-2016: constancia de conservación del documento emitido, por sellado de tiempo RFC 3161 de un PSC
 * acreditado por la Secretaría de Economía. Apagado (driver "none") hasta que se contrate el PSC y se configuren
 * su URL y credenciales. Se sella el "mensaje de datos": la cadena canónica firmada más su sello digital.
 */
class Nom151Stamper
{
    public const PENDING = 'pending';

    public const STAMPED = 'stamped';

    public const FAILED = 'failed';

    public const DEMO_PROVIDER = 'Demostración (no es PSC acreditado)';

    public function enabled(): bool
    {
        return match (config('signing.nom151.driver')) {
            // Revisión 2026-11-25 (H9): sin la CA del PSC no se comprueba su firma (ni al sellar ni al
            // mostrar), y sin https la respuesta se puede alterar en el camino: así no se enciende.
            'rfc3161' => str_starts_with(strtolower((string) config('signing.nom151.tsa_url')), 'https://')
                && is_readable((string) config('signing.nom151.ca_file')),
            'demo' => is_readable($this->demoDir().'/tsa.key') && is_readable($this->demoDir().'/tsa.crt'),
            default => false,
        };
    }

    /** Modo demostración: la instalación sella con su propia TSA. NO es una constancia de PSC acreditado. */
    public function isDemo(?IssuedDocument $doc = null): bool
    {
        return $doc ? $doc->nom151_provider === self::DEMO_PROVIDER : config('signing.nom151.driver') === 'demo';
    }

    public function demoDir(): string
    {
        return (string) config('signing.nom151.demo_dir');
    }

    /** Crea la llave y el certificado de la TSA de demostración (una vez, en el servidor; fuera de git). */
    public function createDemoTsa(): void
    {
        $dir = $this->demoDir();
        if (! is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        $this->openssl(['req', '-x509', '-newkey', 'rsa:3072', '-nodes', '-keyout', "$dir/tsa.key", '-out', "$dir/tsa.crt", '-days', '3650',
            '-subj', '/CN=TSA de demostracion (no es PSC acreditado)/O=HIS', '-addext', 'extendedKeyUsage=critical,timeStamping']);
        chmod("$dir/tsa.key", 0600);
        if (! is_file("$dir/serial")) {
            file_put_contents("$dir/serial", "01\n");
        }
    }

    /** SHA-256 del mensaje de datos que ampara la constancia. */
    public function digest(IssuedDocument $doc): string
    {
        return hash('sha256', $doc->canonical_string."\n".$doc->signature);
    }

    public function stamp(IssuedDocument $doc): IssuedDocument
    {
        if (! $this->enabled()) {
            throw new RuntimeException('NOM-151: no hay PSC configurado.');
        }

        $dir = $this->tmpDir();
        try {
            $this->openssl(['ts', '-query', '-digest', $this->digest($doc), '-sha256', '-cert', '-no_nonce', '-out', "$dir/req.tsq"]);

            $demo = $this->isDemo();
            file_put_contents("$dir/resp.tsr", $demo ? $this->demoReply("$dir/req.tsq", $dir) : $this->pscReply("$dir/req.tsq"));

            $text = $this->openssl(['ts', '-reply', '-in', "$dir/resp.tsr", '-text']);
            if (! str_contains($text, 'Status: Granted')) {
                throw new RuntimeException('NOM-151: el PSC no otorgó el sello.');
            }
            if (! preg_match('/Time stamp:\s*(.+)/', $text, $m)) {
                throw new RuntimeException('NOM-151: respuesta sin fecha de sellado.');
            }
            if ($ca = $this->caFile()) {
                $this->openssl(['ts', '-verify', '-digest', $this->digest($doc), '-in', "$dir/resp.tsr", '-CAfile', $ca]);
            }

            $doc->update([
                'nom151_status' => self::STAMPED,
                'nom151_provider' => $demo ? self::DEMO_PROVIDER : (string) config('signing.nom151.provider'),
                'nom151_receipt' => file_get_contents("$dir/resp.tsr"),
                'nom151_at' => Carbon::parse(trim($m[1]))->utc(),
            ]);

            return $doc;
        } finally {
            array_map('unlink', glob("$dir/*") ?: []);
            @rmdir($dir);
        }
    }

    /**
     * Verifica la constancia guardada: que ampare este mensaje de datos y, si está configurada la CA del PSC, que la
     * firma del PSC sea válida.
     */
    public function verify(IssuedDocument $doc): bool
    {
        if ($doc->nom151_status !== self::STAMPED || ! $doc->nom151_receipt) {
            return false;
        }
        $dir = $this->tmpDir();
        try {
            file_put_contents("$dir/resp.tsr", $doc->nom151_receipt);
            if ($ca = $this->caFile($doc)) {
                $this->openssl(['ts', '-verify', '-digest', $this->digest($doc), '-in', "$dir/resp.tsr", '-CAfile', $ca]);

                return true;
            }

            // H9: sin CA no hay forma de saber que la constancia la firmó el PSC; comparar solo la
            // huella la daba por buena aunque la respuesta fuera de cualquiera.
            return false;
        } catch (RuntimeException) {
            return false;
        } finally {
            array_map('unlink', glob("$dir/*") ?: []);
            @rmdir($dir);
        }
    }

    /** Huella (hex) del "Message data" en el volcado de openssl ts -reply -text. */
    private function imprint(string $text): string
    {
        $hex = '';
        $inData = false;
        foreach (preg_split('/\R/', $text) as $line) {
            if (str_starts_with(trim($line), 'Message data:')) {
                $inData = true;

                continue;
            }
            if ($inData) {
                if (! preg_match('/^\s*[0-9a-f]{4} - ((?:[0-9a-f]{2}[ -])*[0-9a-f]{2})/i', $line, $m)) {
                    break;
                }
                $hex .= preg_replace('/[^0-9a-f]/i', '', $m[1]);
            }
        }

        return strtolower($hex);
    }

    private function pscReply(string $queryFile): string
    {
        $request = Http::timeout((int) config('signing.nom151.timeout'))
            ->withBody(file_get_contents($queryFile), 'application/timestamp-query');
        if ($header = config('signing.nom151.auth_header')) {
            [$name, $value] = array_map('trim', explode(':', $header, 2));
            $request = $request->withHeaders([$name => $value]);
        }
        $response = $request->post(config('signing.nom151.tsa_url'));
        if (! $response->successful()) {
            throw new RuntimeException('NOM-151: el PSC respondió HTTP '.$response->status());
        }

        return $response->body();
    }

    private function demoReply(string $queryFile, string $dir): string
    {
        $tsa = $this->demoDir();
        file_put_contents("$dir/tsa.cnf", "[ tsa_config ]\nserial = $tsa/serial\nsigner_cert = $tsa/tsa.crt\nsigner_key = $tsa/tsa.key\n"
            ."signer_digest = sha256\ndefault_policy = 1.3.6.1.4.1.99999.151.1\ndigests = sha256\naccuracy = secs:1\n"
            ."ess_cert_id_chain = no\ness_cert_id_alg = sha256\n");
        $this->openssl(['ts', '-reply', '-queryfile', $queryFile, '-config', "$dir/tsa.cnf", '-section', 'tsa_config', '-out', "$dir/demo.tsr"]);

        return file_get_contents("$dir/demo.tsr");
    }

    private function caFile(?IssuedDocument $doc = null): ?string
    {
        return ($doc ? $this->isDemo($doc) : $this->isDemo()) ? $this->demoDir().'/tsa.crt' : (config('signing.nom151.ca_file') ?: null);
    }

    private function openssl(array $args): string
    {
        $process = new Process(['openssl', ...$args]);
        $process->setTimeout(20);
        $process->run();
        $out = $process->getOutput().$process->getErrorOutput();
        if (! $process->isSuccessful() || str_contains($out, 'Verification: FAILED')) {
            throw new RuntimeException('NOM-151: openssl '.$args[1].' falló: '.trim(mb_substr($out, 0, 300)));
        }

        return $out;
    }

    private function tmpDir(): string
    {
        $dir = sys_get_temp_dir().'/his-nom151-'.bin2hex(random_bytes(6));
        @mkdir($dir, 0700);

        return $dir;
    }
}
