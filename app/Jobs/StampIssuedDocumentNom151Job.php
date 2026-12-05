<?php

namespace App\Jobs;

use App\Domain\Signing\Services\Nom151Stamper;
use App\Models\IssuedDocument;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Pide al PSC la constancia NOM-151 de un documento emitido; reintenta con espera creciente. */
class StampIssuedDocumentNom151Job implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    public array $backoff = [60, 300, 900, 3600];

    public function __construct(public int $issuedDocumentId) {}

    public function handle(Nom151Stamper $stamper): void
    {
        $doc = IssuedDocument::find($this->issuedDocumentId);
        if (! $doc || $doc->nom151_status === Nom151Stamper::STAMPED || ! $stamper->enabled()) {
            return;
        }

        try {
            $stamper->stamp($doc);
        } catch (Throwable $e) {
            // Nunca se propaga: el documento ya está firmado y vale sin la constancia. Se reintenta con espera
            // creciente y, agotados los intentos, el comando signing:nom151-stamp lo vuelve a intentar.
            $doc->update(['nom151_status' => Nom151Stamper::FAILED]);
            Log::warning('NOM-151: el PSC no entregó la constancia', ['issued_document_id' => $doc->id, 'intento' => $this->attempts(), 'error' => $e->getMessage()]);
            if ($this->job && $this->attempts() < $this->tries) {
                $this->release($this->backoff[min($this->attempts() - 1, count($this->backoff) - 1)]);
            }
        }
    }
}
