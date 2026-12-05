<?php

namespace App\Http\Middleware;

use App\Support\DemoVisits\DemoVisitTracker;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Registro de visitas a la demostración (ver `DemoVisitTracker`). Decide y pone las cookies
 * con la respuesta ya armada; la escritura en BD va en `terminate()`, cuando la respuesta ya
 * salió. Nunca altera ni tumba la respuesta: cualquier falla se reporta y se sigue.
 */
class TrackDemoVisit
{
    private const ATTRIBUTE = 'demo_visit.hit';

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        try {
            $hit = DemoVisitTracker::capture($request, $response);
            if ($hit !== null) {
                $request->attributes->set(self::ATTRIBUTE, $hit);
            }
        } catch (\Throwable $e) {
            report($e);
        }

        return $response;
    }

    public function terminate(Request $request, Response $response): void
    {
        $hit = $request->attributes->get(self::ATTRIBUTE);
        if (! is_array($hit)) {
            return;
        }

        try {
            DemoVisitTracker::record($hit);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
