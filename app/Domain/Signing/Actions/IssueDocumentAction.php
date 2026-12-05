<?php

namespace App\Domain\Signing\Actions;

use App\Domain\Signing\Contracts\DocumentSnapshotter;
use App\Domain\Signing\DTOs\DocumentDraft;
use App\Domain\Signing\Services\CanonicalJson;
use App\Domain\Signing\Services\FolioAllocator;
use App\Domain\Signing\Services\Nom151Stamper;
use App\Domain\Signing\Services\SigningDemo;
use App\Domain\Signing\Services\SnapshotParts;
use App\Jobs\StampIssuedDocumentNom151Job;
use App\Models\AuditLog;
use App\Models\IssuedDocument;
use App\Models\SigningCertificate;
use App\Models\SigningEvent;
use App\Models\SigningUnlock;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PhpCfdi\Credentials\Credential;

/**
 * Emisor genérico de documentos firmados: folio de la serie del tipo, snapshot inmutable (encabezado + médico +
 * establecimiento + paciente + lo propio del tipo), SHA-256 de la cadena canónica y sello RSA-SHA256 con la e.firma
 * del médico. Si el tipo admite una sola versión vigente, la anterior se cancela con firma y queda ligada a la nueva.
 */
final class IssueDocumentAction
{
    public function __construct(
        private readonly FolioAllocator $folios,
        private readonly CancelIssuedDocumentAction $cancel,
    ) {}

    /**
     * @param  array{credential:Credential,certificate:SigningCertificate,unlock:?SigningUnlock}  $open  (unlock null = seeder demo)
     * @param  ?string  $token  token fijo de verificación (solo el seeder demo, para que el QR de ejemplo sea estable)
     */
    public function execute(User $doctor, DocumentSnapshotter $type, Model $source, array $input, array $open, ?string $token = null): IssuedDocument
    {
        $this->assertIssuerReady($doctor, $open['certificate']);
        $type->authorize($doctor, $source);
        $draft = $type->draft($doctor, $source, $input);

        return DB::transaction(function () use ($doctor, $type, $source, $draft, $open, $token) {
            // Revisión 2026-11-25 (H10): las versiones vigentes se leían FUERA de la transacción y
            // dos firmas simultáneas de la misma nota dejaban dos vigentes. Se bloquean las fuentes
            // y se lee adentro: la segunda espera y ve la que firmó la primera.
            $this->lockSources($type->supersededSources($source));
            $previous = $this->current($type->type(), $type->supersededSources($source));
            $this->assertCanSupersede($doctor, $previous);
            if ($previous->count() === 1 && $this->sameContent($previous->first(), $draft)) {
                throw ValidationException::withMessages(['documento' => "Ya está firmado ({$previous->first()->folio_display}) y no ha cambiado desde entonces."]);
            }

            $doc = $this->sign($doctor, $type->type(), $type->series(), $draft, $open, $type->patientVisible(), $previous->first(), $token);
            foreach ($previous as $old) {
                $this->cancel->execute($doctor, $old, "Sustituido por {$doc->folio_display}", $open['credential'], $doc, $open['certificate']);
            }

            return $doc;
        }, attempts: 3);
    }

    /**
     * Revisión 2026-11-25 (H2): firmar una versión nueva CANCELA la vigente con la firma de quien
     * firma ahora. Un médico no cancela ni sustituye lo que firmó otro (NOM-004: cada documento es
     * de su autor). Si cambió, lo vuelve a firmar quien lo firmó.
     */
    public function assertCanSupersede(User $doctor, Collection $previous): void
    {
        if ($ajeno = $previous->first(fn (IssuedDocument $d) => (int) $d->issuer_user_id !== (int) $doctor->id)) {
            throw ValidationException::withMessages(['documento' => "Este documento ya lo firmó otra persona ({$ajeno->folio_display}): solo quien lo firmó emite la versión que lo sustituye."]);
        }
    }

    /** Bloquea (FOR UPDATE) las fuentes de un documento hasta que termine la transacción. */
    public function lockSources(array $sources): void
    {
        foreach (collect($sources)->groupBy(fn (Model $m) => $m::class) as $class => $models) {
            $class::query()->whereKey($models->map->getKey()->all())->lockForUpdate()->get();
        }
    }

    /**
     * RAM art. 64: sin los datos legales del médico ni el domicilio del establecimiento, no se emite. En modo
     * demostración el domicilio (y la CLUES) pueden faltar: el impreso lo rotula «se requiere en la instalación real».
     */
    public function assertIssuerReady(User $doctor, ?SigningCertificate $certificate = null): void
    {
        if ($missing = SnapshotParts::missingIssuerData($doctor)) {
            throw ValidationException::withMessages(['perfil' => 'Para firmar documentos como médico falta: '.implode(', ', $missing).'.']);
        }
        if (! $this->isDemo($certificate) && empty(SnapshotParts::establishment()['domicilio'])) {
            throw ValidationException::withMessages(['perfil' => 'Falta el domicilio del establecimiento (Facturación → Emisor): la ley lo exige en cada documento.']);
        }
    }

    /**
     * Firma y guarda UN documento. Llamar dentro de una transacción (el folio se reserva con bloqueo).
     *
     * @param  array{credential:Credential,certificate:SigningCertificate,unlock:SigningUnlock}  $open
     */
    public function sign(User $doctor, string $type, string $series, DocumentDraft $draft, array $open, bool $patientVisible, ?IssuedDocument $replaces = null, ?string $token = null): IssuedDocument
    {
        $cert = $open['certificate'];
        $demo = $this->isDemo($cert);
        $issuedAt = now();
        $ids = [
            'uuid' => (string) Str::uuid(),
            'series' => $series,
            'folio' => $this->folios->next($doctor, $series),
            'issued_at' => $issuedAt,
            'certificate_serial' => $cert->serial_number,
        ];
        // La marca de demostración va DENTRO de lo firmado: no se puede quitar sin romper el sello.
        $snapshot = SnapshotParts::header($type, $ids) + ($demo ? ['demo' => SigningDemo::BAND] : []) + [
            'issuer' => SnapshotParts::issuer($doctor, $cert),
            'establishment' => SnapshotParts::establishment(),
            'patient' => SnapshotParts::patient($draft->patient),
            'context' => $draft->context,
            'content' => $draft->content,
        ];
        $canonical = CanonicalJson::signable($snapshot);

        $doc = IssuedDocument::create([
            'uuid' => $ids['uuid'],
            'verification_token' => $token ?? Str::random(32),
            'emisor_id' => SnapshotParts::emisor()?->id,
            'issuer_user_id' => $doctor->id,
            'patient_id' => $draft->patient->id,
            'study_id' => $draft->study?->id,
            'type' => $type,
            'is_demo' => $demo,
            'source_type' => $draft->source::class,
            'source_id' => $draft->source->getKey(),
            'series' => $series,
            'folio' => $ids['folio'],
            'folio_display' => $series.'-'.str_pad((string) $ids['folio'], 6, '0', STR_PAD_LEFT),
            'schema_version' => 1,
            'snapshot' => CanonicalJson::encode($snapshot),
            'canonical_string' => $canonical,
            'content_sha256' => hash('sha256', $canonical),
            'signature' => base64_encode($open['credential']->sign($canonical, OPENSSL_ALGO_SHA256)),
            'certificate_id' => $cert->id,
            'certificate_serial' => $cert->serial_number,
            'issued_at' => $issuedAt,
            'status' => IssuedDocument::STATUS_ISSUED,
            'patient_visible' => $patientVisible,
            'replaces_id' => $replaces?->id,
        ]);

        SigningEvent::record('signed', $doctor, [
            'certificate_id' => $cert->id, 'unlock_id' => $open['unlock']?->id, 'issued_document_id' => $doc->id,
        ], ['tipo' => $type, 'folio' => $doc->folio_display, 'sha256' => $doc->content_sha256] + ($demo ? ['demo' => true] : []));
        // Firmar es un acto sobre PHI: queda también en la bitácora general del expediente.
        AuditLog::create([
            'user_id' => $doctor->id, 'action' => 'SIGNED_DOCUMENT_ISSUED', 'patient_id' => $doc->patient_id,
            'study_id' => $doc->study_id, 'model_type' => IssuedDocument::class, 'model_id' => $doc->id,
            'ip_address' => request()?->ip(), 'user_agent' => request()?->userAgent(),
        ]);

        // NOM-151 (opcional, apagado por defecto): constancia del PSC fuera de la transacción.
        $nom151 = app(Nom151Stamper::class);
        if ($nom151->enabled()) {
            $doc->update(['nom151_status' => Nom151Stamper::PENDING]);
            // Sin worker de cola en Cloud Run: se pide al PSC después de responder al médico.
            DB::afterCommit(fn () => StampIssuedDocumentNom151Job::dispatchAfterResponse($doc->id));
        }

        return $doc;
    }

    /**
     * Versiones vigentes (no canceladas) de un tipo para un conjunto de fuentes (las versiones de una misma nota).
     *
     * @param  array<int, Model>  $sources
     * @return Collection<int, IssuedDocument>
     */
    public function current(string $type, array $sources): Collection
    {
        if (! $sources) {
            return collect();
        }

        return IssuedDocument::where('type', $type)->where('status', IssuedDocument::STATUS_ISSUED)
            ->where(function ($q) use ($sources) {
                foreach (collect($sources)->groupBy(fn (Model $m) => $m::class) as $class => $models) {
                    $q->orWhere(fn ($w) => $w->where('source_type', $class)->whereIn('source_id', $models->map->getKey()->all()));
                }
            })->orderBy('id')->get();
    }

    /** Documento de demostración: firmado con el certificado demo o emitido mientras la instalación está en modo demo. */
    private function isDemo(?SigningCertificate $certificate): bool
    {
        return (bool) $certificate?->is_demo || SigningDemo::active();
    }

    private function sameContent(IssuedDocument $previous, DocumentDraft $draft): bool
    {
        $s = $previous->snapshotData();

        return $previous->source_type === $draft->source::class && (int) $previous->source_id === (int) $draft->source->getKey()
            && CanonicalJson::encode($s['content'] ?? []) === CanonicalJson::encode($draft->content);
    }
}
