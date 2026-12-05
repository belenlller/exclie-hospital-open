<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Application Name
    |--------------------------------------------------------------------------
    |
    | This value is the name of your application, which will be used when the
    | framework needs to place the application's name in a notification or
    | other UI elements where an application name needs to be displayed.
    |
    */

    // Vacío = nombre del producto (config/brand.php, el único lugar donde se escribe).
    'name' => env('APP_NAME') ?: (require __DIR__.'/brand.php')['product'],

    /*
    |--------------------------------------------------------------------------
    | Modo demo sin marca (temporal)
    |--------------------------------------------------------------------------
    |
    | Oculta el logo y el nombre "Unidad Principal" en sidebar, login e impresos para
    | demos donde no se quiere mostrar de qué cliente es el sistema. Se activa
    | con la env var DEMO_HIDE_BRANDING=true (sin rebuild: gcloud run services
    | update --update-env-vars). Poner en false para restaurar la marca.
    |
    */

    'demo_hide_branding' => (bool) env('DEMO_HIDE_BRANDING', false),

    /*
    |--------------------------------------------------------------------------
    | Accesos rápidos de la pantalla de login
    |--------------------------------------------------------------------------
    |
    | Los botones "Admin / Médico / Recepción…" que entran con una cuenta de
    | demostración. Existen para validar QUÉ VE CADA QUIEN sin andar tecleando
    | credenciales, y son la puerta de la demo pública.
    |
    | Revisión de seguridad 2026-11-23 (A3): la lista la arma el servidor
    | (App\Support\DemoQuickAccess) con nombre y correo, nunca con contraseña, y
    | el botón entra por `POST /login/rapido`. La bandera nace APAGADA: una
    | instalación solo los ofrece si su `.env` dice LOGIN_QUICK_ACCESS=true, y ni
    | así con la base en datos reales (`clinic_live`). Con la configuración
    | en caché hay que correr `php artisan config:cache` tras cambiarla.
    |
    */

    'login_quick_access' => (bool) env('LOGIN_QUICK_ACCESS', false),

    /*
    |--------------------------------------------------------------------------
    | Content-Security-Policy (B1, revisión de seguridad 2026-11-23)
    |--------------------------------------------------------------------------
    |
    | Apagado (por omisión) la política sale como Report-Only: el navegador
    | anota en la consola lo que bloquearía y no bloquea nada. CSP_ENFORCE=true
    | la vuelve efectiva, después de recorrer las pantallas en un navegador
    | sin avisos de CSP. Ver App\Http\Middleware\SecurityHeaders.
    |
    */

    'csp_enforce' => (bool) env('CSP_ENFORCE', false),

    /*
    |--------------------------------------------------------------------------
    | Nombre del producto en modo demo
    |--------------------------------------------------------------------------
    |
    | Con DEMO_HIDE_BRANDING=true, este es el nombre que llevan los membretes en
    | lugar del de la clínica (ver App\Support\ClinicIdentity). Es del PRODUCTO,
    | no de ningún cliente: por eso puede vivir en config y no en datos.
    |
    */

    'demo_org_name' => env('DEMO_ORG_NAME'),

    /*
    |--------------------------------------------------------------------------
    | Application Environment
    |--------------------------------------------------------------------------
    |
    | This value determines the "environment" your application is currently
    | running in. This may determine how you prefer to configure various
    | services the application utilizes. Set this in your ".env" file.
    |
    */

    'env' => env('APP_ENV', 'production'),

    /*
    |--------------------------------------------------------------------------
    | Application Debug Mode
    |--------------------------------------------------------------------------
    |
    | When your application is in debug mode, detailed error messages with
    | stack traces will be shown on every error that occurs within your
    | application. If disabled, a simple generic error page is shown.
    |
    */

    'debug' => (bool) env('APP_DEBUG', false),

    /*
    |--------------------------------------------------------------------------
    | Application URL
    |--------------------------------------------------------------------------
    |
    | This URL is used by the console to properly generate URLs when using
    | the Artisan command line tool. You should set this to the root of
    | the application so that it's available within Artisan commands.
    |
    */

    'url' => env('APP_URL', 'http://localhost'),

    /*
    |--------------------------------------------------------------------------
    | Application Timezone
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default timezone for your application, which
    | will be used by the PHP date and date-time functions. The timezone
    | is set to "UTC" by default as it is suitable for most use cases.
    |
    */

    // Zona horaria del centro (Chihuahua). "Hoy" del worklist/KPIs debe ser
    // el día local, no UTC: a las 6pm locales UTC ya es mañana y la lista salía vacía.
    'timezone' => env('APP_TIMEZONE', 'America/Chihuahua'),

    /*
    |--------------------------------------------------------------------------
    | Application Locale Configuration
    |--------------------------------------------------------------------------
    |
    | The application locale determines the default locale that will be used
    | by Laravel's translation / localization methods. This option can be
    | set to any locale for which you plan to have translation strings.
    |
    */

    'locale' => env('APP_LOCALE', 'en'),

    'fallback_locale' => env('APP_FALLBACK_LOCALE', 'en'),

    'faker_locale' => env('APP_FAKER_LOCALE', 'en_US'),

    /*
    |--------------------------------------------------------------------------
    | Encryption Key
    |--------------------------------------------------------------------------
    |
    | This key is utilized by Laravel's encryption services and should be set
    | to a random, 32 character string to ensure that all encrypted values
    | are secure. You should do this prior to deploying the application.
    |
    */

    'cipher' => 'AES-256-CBC',

    'key' => env('APP_KEY'),

    'previous_keys' => [
        ...array_filter(
            explode(',', (string) env('APP_PREVIOUS_KEYS', ''))
        ),
    ],

    /*
    |--------------------------------------------------------------------------
    | Maintenance Mode Driver
    |--------------------------------------------------------------------------
    |
    | These configuration options determine the driver used to determine and
    | manage Laravel's "maintenance mode" status. The "cache" driver will
    | allow maintenance mode to be controlled across multiple machines.
    |
    | Supported drivers: "file", "cache"
    |
    */

    'maintenance' => [
        'driver' => env('APP_MAINTENANCE_DRIVER', 'file'),
        'store' => env('APP_MAINTENANCE_STORE', 'database'),
    ],

];
