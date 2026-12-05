<?php

namespace App\Console\Commands;

use App\Domain\Signing\Services\Nom151Stamper;
use App\Jobs\StampIssuedDocumentNom151Job;
use App\Models\IssuedDocument;
use Illuminate\Console\Command;

class StampNom151 extends Command
{
    protected $signature = 'signing:nom151-stamp {--limit=200 : Máximo de documentos por corrida}';

    protected $description = 'Pide la constancia NOM-151 (PSC) de los documentos emitidos que aún no la tienen o cuyo intento falló.';

    public function handle(Nom151Stamper $stamper): int
    {
        if (! $stamper->enabled()) {
            $this->info('NOM-151: sin PSC configurado (NOM151_DRIVER/NOM151_TSA_URL); nada que hacer.');

            return self::SUCCESS;
        }

        $ids = IssuedDocument::where(fn ($q) => $q->whereNull('nom151_status')->orWhere('nom151_status', Nom151Stamper::FAILED))
            ->orderBy('id')->limit((int) $this->option('limit'))->pluck('id');
        // Síncrono: no hay worker de cola; el job nunca propaga el error (marca failed y se reintenta en la siguiente corrida).
        $ids->each(fn (int $id) => StampIssuedDocumentNom151Job::dispatchSync($id));
        $this->info("NOM-151: {$ids->count()} documentos procesados.");

        return self::SUCCESS;
    }
}
