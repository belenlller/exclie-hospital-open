<?php

namespace App\Domain\Signing\Actions;

use App\Domain\Signing\Services\CanonicalJson;
use App\Domain\Signing\Services\Snapshotters\PrescriptionSnapshotter;
use App\Models\IssuedDocument;
use App\Models\Prescription;
use App\Models\SigningCertificate;
use App\Models\SigningUnlock;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PhpCfdi\Credentials\Credential;

/**
 * Firma la hoja de indicaciones / receta (incluida la de egreso): un documento por grupo COFEPRIS, cada uno con su
 * folio, snapshot, SHA-256 y sello. Firmar una versión nueva de la hoja cancela con firma TODAS las recetas vigentes
 * de las versiones anteriores y las liga a la nueva.
 */
final class IssuePrescriptionAction
{
    public function __construct(
        private readonly PrescriptionSnapshotter $snapshotter,
        private readonly IssueDocumentAction $issuer,
        private readonly CancelIssuedDocumentAction $cancel,
    ) {}

    /**
     * @param  array{credential:Credential,certificate:SigningCertificate,unlock:?SigningUnlock}  $open
     * @param  ?string  $tokenPrefix  solo el seeder demo: token fijo por grupo (prefijo + grupo, a 32 caracteres)
     * @return array<int, IssuedDocument>
     */
    public function execute(User $doctor, Prescription $rx, array $open, ?string $tokenPrefix = null): array
    {
        $this->issuer->assertIssuerReady($doctor, $open['certificate']);
        $this->snapshotter->authorize($doctor, $rx);
        $drafts = [];
        foreach (array_keys($this->snapshotter->groups($rx)) as $group) {
            $drafts[$group] = $this->snapshotter->forGroup($group)->draft($doctor, $rx, []);
        }
        return DB::transaction(function () use ($doctor, $rx, $drafts, $open, $tokenPrefix) {
            // Revisión 2026-11-25 (H10): bloqueo de las versiones de la receta y lectura adentro de
            // la transacción (dos firmas simultáneas dejaban dos juegos vigentes), y la misma regla
            // de H2 que el resto de los documentos: no se sustituye lo que firmó otro.
            $sources = $this->snapshotter->supersededSources($rx);
            $this->issuer->lockSources($sources);
            $previous = $this->issuer->current('prescription', $sources);
            $this->issuer->assertCanSupersede($doctor, $previous);
            $unchanged = $previous->isNotEmpty() && $previous->every(fn ($d) => (int) $d->source_id === (int) $rx->id)
                && $previous->map(fn ($d) => CanonicalJson::encode($d->snapshotData()['content'] ?? []))->sort()->values()->all()
                    === collect($drafts)->map(fn ($d) => CanonicalJson::encode($d->content))->sort()->values()->all();
            if ($unchanged) {
                throw ValidationException::withMessages(['receta' => 'La receta ya está firmada ('.$previous->pluck('folio_display')->implode(', ').') y no ha cambiado.']);
            }

            $docs = [];
            foreach ($drafts as $group => $draft) {
                $token = $tokenPrefix ? str_pad(substr($tokenPrefix.ucfirst((string) $group), 0, 32), 32, '0') : null;
                $docs[] = $this->issuer->sign($doctor, 'prescription', $this->snapshotter->series(), $draft, $open, patientVisible: true, replaces: $previous->first(), token: $token);
            }
            foreach ($previous as $old) {
                $this->cancel->execute($doctor, $old, 'Sustituida por '.collect($docs)->pluck('folio_display')->implode(', '), $open['credential'], $docs[0], $open['certificate']);
            }

            return $docs;
        }, attempts: 3);
    }
}
