<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Verifica a diario la integridad de la cadena de sellos (document_seals).
// El comando sale con código != 0 ante una ruptura; el scheduler registra el
// fallo. Complementa la corrida en CI. Sin solapes.
Schedule::command('seals:verify')
    ->dailyAt('03:15')
    ->withoutOverlapping()
    ->onFailure(function (): void {
        logger()->critical('seals:verify detectó una ruptura en la cadena de document_seals (integridad NOM-024).');
    });

// e.firma: re-chequeo OCSP del SAT de los certificados en custodia + avisos de vencimiento. Una vez al día,
// para que el aviso llegue al empezar la jornada. Idempotente.
Schedule::command('signing:recheck')->dailyAt('14:30')->withoutOverlapping();

// NOM-151: rezago y reintentos de constancias del PSC (no hace nada mientras no haya PSC configurado).
Schedule::command('signing:nom151-stamp')->hourly()->withoutOverlapping();

// Visitas a la demostración: retira las que pasaron `demo_visits.retention_days`. Donde el scheduler
// no corre, la misma limpieza la hace `/tasks/refresh-demo`, que dispara un programador externo.
Artisan::command('demo-visits:prune', function () {
    $this->info('Visitas retiradas: '.\App\Models\DemoVisit::prune().'.');
})->purpose('Borra las visitas a la demostración más viejas que la retención configurada');
Schedule::command('demo-visits:prune')->dailyAt('04:30')->withoutOverlapping();
