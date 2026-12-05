<?php

namespace App\Domain\Signing\Actions;

use App\Domain\Signing\Services\CertificateInspector;
use App\Domain\Signing\Services\OcspChecker;
use App\Domain\Signing\Services\UnlockVault;
use App\Models\SigningCertificate;
use App\Models\SigningEvent;
use App\Notifications\SigningCertificateAlertNotification as Alert;
use Illuminate\Support\Facades\DB;
use PhpCfdi\Credentials\Certificate;
use Throwable;

/**
 * Re-chequeo diario de las e.firma en custodia (Cumplimiento 2026, Fase 2 incremento 6):
 * - OCSP "revoked" → se revoca en Exclie, se cierran las ventanas abiertas y se avisa al médico.
 * - OCSP "unknown" por más de signing.ocsp_unknown_grace_hours → se bloquea y se avisa; vuelve sola con "good".
 * - Vencimiento a 30 y 7 días → aviso, una vez por umbral (queda en signing_events).
 *
 * @return array<string,int> conteos
 */
final class RecheckSigningCertificatesAction
{
    public const EXPIRY_NOTICE_DAYS = [30, 7];

    public function __construct(
        private readonly OcspChecker $ocsp,
        private readonly CertificateInspector $inspector,
        private readonly UnlockVault $vault,
    ) {}

    public function execute(bool $dryRun = false): array
    {
        $counts = ['revisados' => 0, 'ocsp_good' => 0, 'ocsp_unknown' => 0, 'ocsp_revoked' => 0, 'revocados' => 0, 'bloqueados' => 0, 'rehabilitados' => 0, 'avisos_vencimiento' => 0];
        $certs = SigningCertificate::with('user')
            ->whereIn('status', [SigningCertificate::STATUS_ACTIVE, SigningCertificate::STATUS_BLOCKED])
            ->where('is_demo', false) // el de demostración no tiene OCSP del SAT
            ->where('valid_to', '>', now())->get();

        foreach ($certs as $cert) {
            $counts['revisados']++;
            $result = $this->check($cert);
            $counts['ocsp_'.$result]++;
            if (! $dryRun) {
                $outcome = $this->apply($cert, $result);
                if ($outcome) {
                    $counts[$outcome]++;
                }
                $counts['avisos_vencimiento'] += $this->expiryNotice($cert);
            }
        }

        return $counts;
    }

    private function check(SigningCertificate $cert): string
    {
        try {
            $pem = $cert->certificatePem();

            return $this->ocsp->check($pem, $this->inspector->issuerPem(new Certificate($pem)));
        } catch (Throwable $e) {
            report($e);

            return 'unknown';
        }
    }

    /** @return string|null clave del contador del cambio de estado */
    private function apply(SigningCertificate $cert, string $result): ?string
    {
        $user = $cert->user;
        $previous = $cert->revocation_status;

        return DB::transaction(function () use ($cert, $result, $user, $previous) {
            $attrs = ['revocation_status' => $result, 'revocation_checked_at' => now()];
            $outcome = null;

            if ($result === 'revoked') {
                $attrs += ['status' => SigningCertificate::STATUS_REVOKED, 'revocation_unknown_since' => null];
                $outcome = 'revocados';
            } elseif ($result === 'good') {
                $attrs['revocation_unknown_since'] = null;
                if ($cert->status === SigningCertificate::STATUS_BLOCKED) {
                    $attrs['status'] = SigningCertificate::STATUS_ACTIVE;
                    $outcome = 'rehabilitados';
                }
            } else {
                // Sin respuesta: la gracia corre desde la primera vez que no hubo respuesta (o desde la subida).
                $since = $cert->revocation_unknown_since
                    ?? ($previous === 'unknown' ? ($cert->revocation_checked_at ?? $cert->created_at) : now());
                $attrs['revocation_unknown_since'] = $since;
                if ($cert->status === SigningCertificate::STATUS_ACTIVE && $since->lte(now()->subHours((int) config('signing.ocsp_unknown_grace_hours')))) {
                    $attrs['status'] = SigningCertificate::STATUS_BLOCKED;
                    $outcome = 'bloqueados';
                }
            }

            $cert->update($attrs);
            SigningEvent::record('ocsp_checked', $user, ['certificate_id' => $cert->id], ['resultado' => $result] + ($outcome ? ['cambio' => $outcome] : []));

            if (in_array($outcome, ['revocados', 'bloqueados'], true) && $user) {
                $this->vault->lock($user, $outcome === 'revocados' ? 'revocada (OCSP SAT)' : 'OCSP sin respuesta');
            }
            if ($outcome && $user) {
                $kind = ['revocados' => Alert::REVOKED, 'bloqueados' => Alert::BLOCKED_UNKNOWN, 'rehabilitados' => Alert::RESTORED][$outcome];
                DB::afterCommit(fn () => rescue(fn () => $user->notify(new Alert($kind, $cert->serial_number, $cert->valid_to->toDateString())), report: true));
            }

            return $outcome;
        }, attempts: 3);
    }

    private function expiryNotice(SigningCertificate $cert): int
    {
        if (! $cert->user || $cert->status === SigningCertificate::STATUS_REVOKED) {
            return 0;
        }
        $daysLeft = (int) ceil(now()->diffInHours($cert->valid_to, false) / 24);
        $threshold = collect(self::EXPIRY_NOTICE_DAYS)->sort()->first(fn ($d) => $daysLeft <= $d);
        if ($threshold === null) {
            return 0;
        }
        $already = SigningEvent::where('certificate_id', $cert->id)->where('event', 'expiry_notice')->get()
            ->contains(fn ($e) => (int) ($e->meta['umbral'] ?? 0) === $threshold);
        if ($already) {
            return 0;
        }

        SigningEvent::record('expiry_notice', $cert->user, ['certificate_id' => $cert->id], ['umbral' => $threshold, 'dias' => $daysLeft]);
        rescue(fn () => $cert->user->notify(new Alert(Alert::EXPIRING, $cert->serial_number, $cert->valid_to->toDateString(), $daysLeft)), report: true);

        return 1;
    }
}
