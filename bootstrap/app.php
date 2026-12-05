<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // El Host se acota aparte:
        // `trustHosts()` solo acepta el host de APP_URL y sus subdominios, sea por `Host` o por
        // `X-Forwarded-Host`; cualquier otro responde 400. Laravel lo desactiva en `local` y en
        // tests. Los enlaces que salen por correo o QR no dependen de esto: se arman con
        // App\Support\PublicUrl desde APP_URL.
        //
        // De las cabeceras del proxy solo se confían las que el frontal pone de verdad:
        // X-Forwarded-For, -Host y -Proto (`frontal-proxy.inc`). Con el valor por defecto
        // Laravel también confiaba en X-Forwarded-Prefix (y -Port), y un prefijo ajeno acababa
        // dentro de las URL absolutas que arma la app: con `@otro.dominio` una redirección
        // quedaba `https://<host>@otro.dominio/…` (revisión de seguridad 2026-11-23).
        //
        // Solo se confía en el proxy que de verdad está delante: el nginx de este mismo equipo
        // (loopback). El frontal sobrescribe X-Forwarded-For con la IP real y manda `Host $host`
        // (`frontal-proxy.inc:3,5`), y el nginx interno ya entrega esa IP como REMOTE_ADDR
        // (`real_ip`). Con `*` bastaba que un día alguien llegara a PHP sin pasar por el frontal
        // para elegir su IP y saltarse los límites de intentos (revisión 2026-11-25).
        $middleware->trustProxies(
            at: ['127.0.0.1', '::1'],
            headers: Request::HEADER_X_FORWARDED_FOR
                | Request::HEADER_X_FORWARDED_HOST
                | Request::HEADER_X_FORWARDED_PROTO,
        );
        $middleware->trustHosts();

        // Global (no solo web): también cubre /up, archivos servidos por PHP y páginas de error.
        $middleware->append(\App\Http\Middleware\SecurityHeaders::class);

        $middleware->web(append: [
            // (Del HIS base: SecurityHeaders ya corre global, arriba; no se repite aquí.)
            // con datos reales, una sesión ya abierta de cuenta demo se cierra aquí;
            // el bloqueo del login solo vigila la entrada.
            \App\Http\Middleware\CloseDemoSessionsWhenLive::class,
            // Cuenta dada de baja (`active = false`): pierde la sesión abierta en la siguiente
            // petición; el login ya no la deja entrar (revisión de seguridad 2026-11-23).
            \App\Http\Middleware\CloseInactiveUserSessions::class,
            \App\Http\Middleware\HandleInertiaRequests::class,
            // Visitas a la demostración (solo con `clinic_live` apagado): cookie + fila en `demo_visits`.
            \App\Http\Middleware\TrackDemoVisit::class,
        ]);

        // antes de mandar al login, deja constancia si el invitado traía una sesión que se perdió.
        $middleware->redirectGuestsTo(function (Request $request) {
            \App\Support\LostSessionProbe::record($request);

            return route('login');
        });

        // Alias para gatear rutas que consumen IA por saldo de créditos.
        $middleware->alias([
            'ai.balance' => \App\Http\Middleware\CheckAiBalance::class,
            // Portal público de resultados: cabeceras noindex/no-store. Es PHI servida sin
            // sesión de personal; no debe indexarse ni quedarse en cachés intermedias.
            'portal.secure' => \App\Http\Middleware\PortalSecurityHeaders::class,
            // Portal del paciente: exige la sesión del guard `patient` SIN cambiar el guard por
            // defecto (`auth:patient` lo haría, y lo compartido con Inertia leería al paciente
            // como si fuera personal).
            'patient.auth' => \App\Http\Middleware\EnsurePatientAuthenticated::class,
            // Feature flag RIS/LIS: bloquea rutas DICOM/Worklist si está desactivado.
            'feature.worklist' => \App\Http\Middleware\EnsureWorklistEnabled::class,
            // Feature flag Quirófanos: bloquea catálogo de quirófanos + AgendaQX si está desactivado.
            'feature.quirofano' => \App\Http\Middleware\EnsureQuirofanoEnabled::class,
            // Feature flag Expediente Quirúrgico: bloquea notas/recetas Qx en /interpretations.
            'feature.expediente_qx' => \App\Http\Middleware\EnsureExpedienteQxEnabled::class,
            // Feature flag Inventario avanzado: bloquea proveedores/lotes/OC si está desactivado.
            'feature.inventario_avanzado' => \App\Http\Middleware\EnsureInventarioAvanzadoEnabled::class,
            // Feature flag Personal (art. 132 LFT): apaga expediente laboral, asistencia
            // y el kiosco de checado. El kiosco es ruta PÚBLICA con PIN de 4 dígitos:
            // sin este candado, el módulo apagado seguiría aceptando PINes del personal.
            'feature.personal' => \App\Http\Middleware\EnsurePersonalEnabled::class,
            // Control de vistas por usuario/rol: `view:<llave>` → 404 si el usuario no la tiene.
            'view' => \App\Http\Middleware\EnsureViewAllowed::class,
            // Capacidad por vista: `cap:<llave>,<crear|editar|eliminar>` → 403 si no la tiene.
            'cap' => \App\Http\Middleware\EnsureCapAllowed::class,
        ]);

        // El webhook de Stripe llega sin token CSRF; se valida por firma en el controlador.
        $middleware->validateCsrfTokens(except: [
            'stripe/webhook',
            'tasks/*', // disparadores de Cloud Scheduler (protegidos por token compartido)
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Las acciones de firma (fetch desde el panel de documentos firmados) responden JSON también en error:
        // 422 con el motivo legal, 403/404 de alcance. El resto del HIS conserva su comportamiento.
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*')
                || ($request->expectsJson() && $request->is('documentos-firmados/*', 'studies/*/documentos-firmados*', 'configuracion/efirma/desbloquear')),
        );
    })->create();
