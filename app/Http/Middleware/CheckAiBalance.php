<?php

namespace App\Http\Middleware;

use App\Domain\Ai\Services\AiCreditService;
use App\Support\DemoOutbound;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Corta cualquier ruta que consuma IA si el monedero global de la clínica no tiene saldo.
 * Responde HTTP 402 (Payment Required) con el saldo actual.
 */
class CheckAiBalance
{
    public function __construct(private readonly AiCreditService $credits) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user()) {
            return response()->json(['error' => 'No autenticado.'], 401);
        }

        if (! $this->credits->hasBalance()) {
            $wallet = $this->credits->clinicWallet();

            return response()->json([
                'error' => 'Saldo de créditos IA insuficiente. Recarga el monedero para continuar.',
                'balance' => (float) $wallet->balance,
                'grace_limit' => (float) $wallet->grace_limit,
            ], 402);
        }

        // Cuentas de DEMOSTRACIÓN (accesos rápidos públicos): cupo por IP y por día para que la
        // demo abierta no gaste créditos de IA sin freno (revisión de seguridad 2026-11-23, A3).
        if (DemoOutbound::aplica($request->user()) && ($aviso = DemoOutbound::consumirIa($request))) {
            return response()->json(['error' => $aviso], 429);
        }

        return $next($request);
    }
}
