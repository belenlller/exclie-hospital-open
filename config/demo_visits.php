<?php

/*
 * Registro de visitas a la DEMOSTRACIÓN alojada.
 *
 * Solo corre mientras la instalación es demostración (`ClinicMode`/`clinic_live` apagado):
 * el día que la clínica declara datos reales no se registra nada más. Ver
 * `App\Support\DemoVisits\DemoVisitTracker`.
 */
return [

    // Interruptor de emergencia sin tocar código (el criterio de fondo sigue siendo ClinicMode).
    'enabled' => (bool) env('DEMO_VISITS_ENABLED', true),

    // Una visita nueva empieza tras este silencio (minutos sin abrir una página).
    'idle_minutes' => (int) env('DEMO_VISITS_IDLE_MINUTES', 30),

    // Días que se conservan las visitas. La limpieza corre con el disparador diario de Cloud
    // Scheduler (`/tasks/refresh-demo`) y con `php artisan demo-visits:prune`.
    'retention_days' => (int) env('DEMO_VISITS_RETENTION_DAYS', 90),

    // Visitas NUEVAS que se registran por IP y hora (revisión de seguridad 2026-11-25): sin tope,
    // un cliente sin cookies abría una visita por petición.
    'new_per_ip_hour' => (int) env('DEMO_VISITS_NEW_PER_IP_HOUR', 30),

    // Cookies de primera parte (httpOnly, Secure, SameSite=Lax). 400 días = el tope de Chrome.
    'cookie_minutes' => 60 * 24 * 400,
    'cookies' => [
        'visitor' => 'demo_vid',
        'optout' => 'demo_vno',
    ],
];
