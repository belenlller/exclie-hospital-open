<?php

namespace App\Domain\Signing\Actions;

use App\Models\IssuedDocument;
use App\Models\SigningCertificate;
use App\Models\SigningEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PhpCfdi\Credentials\Credential;

/** Cancela un documento emitido con motivo, firmando la cancelación. Nunca se edita ni se borra. */
final class CancelIssuedDocumentAction
{
    public function execute(User $doctor, IssuedDocument $doc, string $reason, Credential $credential, ?IssuedDocument $replacedBy = null, ?SigningCertificate $certificate = null): IssuedDocument
    {
        if ($doc->isCancelled()) {
            throw ValidationException::withMessages(['reason' => 'El documento ya estaba cancelado.']);
        }

        return DB::transaction(function () use ($doctor, $doc, $reason, $credential, $replacedBy, $certificate) {
            $at = now()->startOfSecond();
            $chain = self::chain($doc, $reason, $at);
            $doc->update([
                'status' => IssuedDocument::STATUS_CANCELLED,
                'cancelled_at' => $at,
                'cancelled_by' => $doctor->id,
                'cancellation_reason' => $reason,
                'cancellation_signature' => base64_encode($credential->sign($chain, OPENSSL_ALGO_SHA256)),
                'replaced_by_id' => $replacedBy?->id,
                // H13 (2026-11-25): con qué certificado se firmó la cancelación, para poder comprobarla.
                'cancellation_certificate_id' => $certificate?->id,
            ]);
            SigningEvent::record('cancelled', $doctor, ['certificate_id' => $certificate?->id ?? $doc->certificate_id, 'issued_document_id' => $doc->id], ['motivo' => $reason]);

            return $doc->fresh();
        }, attempts: 3);
    }

    /** Cadena que se firma al cancelar (y la que se recalcula para comprobar esa firma). */
    public static function chain(IssuedDocument $doc, string $reason, \Illuminate\Support\Carbon $at): string
    {
        return 'CANCEL|'.$doc->uuid.'|'.$doc->content_sha256.'|'.$reason.'|'.$at->copy()->utc()->format('Y-m-d\TH:i:s\Z');
    }

    /** ¿La firma de la cancelación corresponde al certificado con que se hizo? null = cancelación anterior al dato. */
    public static function signatureValid(IssuedDocument $doc): ?bool
    {
        if (! $doc->isCancelled() || ! $doc->cancellation_certificate_id) {
            return null;
        }
        $cert = SigningCertificate::find($doc->cancellation_certificate_id);
        $pub = $cert ? openssl_pkey_get_public($cert->certificatePem()) : false;

        return $pub && $doc->cancelled_at && openssl_verify(self::chain($doc, (string) $doc->cancellation_reason, $doc->cancelled_at),
            base64_decode((string) $doc->cancellation_signature), $pub, OPENSSL_ALGO_SHA256) === 1;
    }
}
