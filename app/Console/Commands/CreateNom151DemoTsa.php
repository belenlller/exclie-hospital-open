<?php

namespace App\Console\Commands;

use App\Domain\Signing\Services\Nom151Stamper;
use Illuminate\Console\Command;

class CreateNom151DemoTsa extends Command
{
    protected $signature = 'signing:nom151-demo-tsa';

    protected $description = 'Crea la TSA de demostración (llave y certificado en storage, fuera de git) para NOM151_DRIVER=demo.';

    public function handle(Nom151Stamper $stamper): int
    {
        if (is_file($stamper->demoDir().'/tsa.key')) {
            $this->info('La TSA de demostración ya existe en '.$stamper->demoDir().'; no se reemplaza.');

            return self::SUCCESS;
        }
        $stamper->createDemoTsa();
        $this->info('TSA de demostración creada en '.$stamper->demoDir().'.');

        return self::SUCCESS;
    }
}
