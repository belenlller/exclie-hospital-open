<?php

/*
| Documentos clínicos emitidos con e.firma del SAT (programa Cumplimiento 2026, porte desde Exclie EMR).
| Nada aquí es secreto: la llave maestra vive en Cloud KMS (prod) o se deriva de APP_KEY (local/tests).
| El interruptor del módulo NO vive aquí: es el Setting `firma_electronica_enabled` (Configuración →
| Módulos del sistema), para que cada hospital lo encienda por datos y no por despliegue.
*/
return [
    // kms (PROD) | local (dev/tests). Custodia de la .key del médico (sobre XChaCha20-Poly1305 + KEK).
    'custodian' => env('SIGNING_CUSTODIAN', env('APP_ENV') === 'production' ? 'kms' : 'local'),
    // Nombre completo de la llave de Cloud KMS (projects/…/locations/…/keyRings/…/cryptoKeys/…).
    'kms_key' => env('SIGNING_KMS_KEY'),

    // Ventana de desbloqueo (horas) tras teclear la contraseña de la e.firma: una jornada (guardia).
    'unlock_hours' => (int) env('SIGNING_UNLOCK_HOURS', 12),
    'unlock_cookie' => env('APP_ENV') === 'production' ? '__Host-esign' : 'his_esign',
    'unlock_max_failures_per_hour' => 5,
    // La ventana además queda ligada a la sesión de Laravel (cerrar sesión o expirar la sesión la invalida).
    'bind_session' => true,

    // Autoridades certificadoras del SAT de confianza (PEM) y responders OCSP.
    'sat_ca_dir' => resource_path('certs/sat/ac'),
    'sat_ocsp_dir' => resource_path('certs/sat/ocsp'),
    'verify_chain' => env('SIGNING_VERIFY_CHAIN', true),
    'ocsp_url' => env('SIGNING_OCSP_URL', 'https://cfdi.sat.gob.mx/edofiel'),
    'ocsp_timeout' => 6,
    // Si el OCSP no responde, se acepta con estado "desconocido" y se bloquea la firma pasadas estas horas.
    'ocsp_unknown_grace_hours' => 72,

    // NOM-151 (constancia de conservación) por sellado de tiempo RFC 3161 de un PSC acreditado por Economía.
    // APAGADO por defecto (none). Con PSC contratado: NOM151_DRIVER=rfc3161 + NOM151_TSA_URL (+ credenciales y CA).
    // "demo" = TSA propia de la instalación, rotulada como demostración (requiere `php artisan signing:nom151-demo-tsa`).
    'nom151' => [
        'driver' => env('NOM151_DRIVER', 'none'),
        'provider' => env('NOM151_PROVIDER', ''),
        'tsa_url' => env('NOM151_TSA_URL'),
        'auth_header' => env('NOM151_TSA_AUTH_HEADER'), // p. ej. "Authorization: Bearer ..."
        'ca_file' => env('NOM151_TSA_CA'),               // PEM de la CA del PSC para verificar su firma
        'timeout' => (int) env('NOM151_TIMEOUT', 15),
        'demo_dir' => env('NOM151_DEMO_DIR', storage_path('app/nom151-demo')),
    ],

    // Base pública del QR. Vacía = la URL de la instalación (APP_URL) + /v.
    'verify_url' => env('SIGNING_VERIFY_URL'),
    'custody_consent_version' => '2026-10-20',
];
