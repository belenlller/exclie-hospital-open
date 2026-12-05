<?php

namespace App\Console\Commands;

use App\Domain\Signing\Actions\RecheckSigningCertificatesAction;
use Illuminate\Console\Command;

class RecheckSigningCertificates extends Command
{
    protected $signature = 'signing:recheck {--dry-run : Solo consultar el OCSP, sin cambiar estados ni avisar}';

    protected $description = 'Re-chequea en el OCSP del SAT las e.firma en custodia: bloquea revocadas o sin respuesta prolongada y avisa vencimientos (30 y 7 días).';

    public function handle(RecheckSigningCertificatesAction $action): int
    {
        $counts = $action->execute((bool) $this->option('dry-run'));
        $this->info(($this->option('dry-run') ? '[dry-run] ' : '').'e.firma: '.json_encode($counts));

        return self::SUCCESS;
    }
}
