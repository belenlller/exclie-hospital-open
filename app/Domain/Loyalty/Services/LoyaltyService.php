<?php

namespace App\Domain\Loyalty\Services;

use App\Models\AuditLog;
use App\Models\LoyaltyCard;
use App\Models\LoyaltyPointMovement;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\StudyType;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;

/**
 * M6 · TARJETA CLIENTE FRECUENTE — reglas del programa de puntos.
 *
 * Fuente ÚNICA de las reglas que la bitácora del legacy dejó por escrito
 * (la bitácora de diseño de las tarjetas), NO inventadas aquí:
 *
 *  · Solo **Público en General** acumula. Instituciones y convenios no.
 *  · **1 punto = $1** (`POINT_VALUE`).
 *  · El **% vive en el catálogo, por servicio** (`study_types.points_percent`), no
 *    en el código. Un cobro que mezcla servicios con distinto % se PONDERA solo:
 *    los puntos se calculan línea por línea y se suman.
 *  · El canje es una **forma de pago**; la venta se registra COMPLETA y el corte
 *    lo reporta como «no cobrado» (`CorteService::NOT_COLLECTED_METHODS`).
 *  · **Nunca saldo negativo.** La UI topa, pero la autoridad es el servidor.
 *
 * El saldo NUNCA se cachea: se deriva de `loyalty_point_movements`, igual que la
 * verdad del cobro se deriva de `payments`.
 */
final class LoyaltyService
{
    /** 1 punto = 1 peso. Toda conversión puntos↔pesos pasa por aquí. */
    public const POINT_VALUE = 1.0;

    /**
     * BASE DE ACUMULACIÓN — el ÚNICO lugar donde se decide si los puntos se calculan
     * sobre el precio CON IVA o sin él.
     *
     * Hoy `1.16`: se acumula sobre lo COBRADO (con IVA), que es como quedó el legacy
     * en producción y el supuesto aprobado para este port. Si el negocio decide
     * acumular sobre el precio sin IVA, se cambia esta constante a `1.0` y no hay
     * que tocar nada más — por eso el factor no está repartido por el código (era el
     * pendiente §6 de la bitácora).
     */
    public const ACCRUAL_TAX_FACTOR = 1.16;

    /** % que se asume cuando el servicio no lo trae (paridad legacy: 2%). */
    public const DEFAULT_POINTS_PERCENT = 2.0;

    private ?Payer $publicPayer = null;

    private bool $publicPayerResolved = false;

    // ───────────────────────────── quién acumula ─────────────────────────────

    /**
     * La dependencia «Público en General» (la dependencia 4 del legacy).
     *
     * Se busca por NOMBRE —con y sin acento— porque el ID NO es estable entre
     * instalaciones: en el HIS base la crea `firstOrCreate` en cuatro seeders distintos
     * (DatabaseSeeder, BillingCatalogSeeder, ProductionBaseSeeder,
     * LegacyMigrationSeeder), así que su id depende del orden en que se sembró.
     */
    public function publicPayer(): ?Payer
    {
        if (! $this->publicPayerResolved) {
            $this->publicPayer = Payer::query()
                ->where(fn ($q) => $q->where('name', 'like', '%Público en General%')
                    ->orWhere('name', 'like', '%Publico en General%'))
                ->orderBy('id')
                ->first();
            $this->publicPayerResolved = true;
        }

        return $this->publicPayer;
    }

    /** ¿Esta dependencia acumula puntos? Solo Público en General. */
    public function payerAccrues(?int $payerId): bool
    {
        $public = $this->publicPayer();

        return $public !== null && $payerId !== null && (int) $payerId === (int) $public->id;
    }

    // ──────────────────────────── cuánto acumula ─────────────────────────────

    /**
     * Base sobre la que se aplica el % de puntos, a partir del importe s/IVA.
     * Ver `ACCRUAL_TAX_FACTOR`: cambiar de con-IVA a sin-IVA es una línea.
     */
    public function accrualBase(float $amountWithoutTax): float
    {
        return $amountWithoutTax * self::ACCRUAL_TAX_FACTOR;
    }

    /**
     * Puntos que gana un cobro, SERVICIO POR SERVICIO.
     *
     * La PONDERACIÓN de un cobro mixto sale sola: cada línea aporta su propio % sobre
     * su propio importe. Si todos los servicios están en 2%, el resultado es
     * exactamente el 2% del cobro; si están mezclados, NO es el 2% plano.
     *
     * @param  array<int, array{study_type_id: int|null, amount: float}>  $lines
     *                                                                            importes s/IVA YA con el descuento prorrateado (las líneas de
     *                                                                            `payment_categories`), para no regalar puntos por lo que no se cobró.
     */
    public function pointsForLines(array $lines): float
    {
        $ids = collect($lines)->pluck('study_type_id')->filter()->unique()->all();
        $percents = $ids
            ? StudyType::whereIn('id', $ids)->pluck('points_percent', 'id')
            : collect();

        $points = 0.0;
        foreach ($lines as $line) {
            $percent = (float) ($percents[$line['study_type_id']] ?? self::DEFAULT_POINTS_PERCENT);
            if ($percent <= 0) {
                continue; // servicio en 0%: no da puntos (promoción apagada)
            }
            $points += $this->accrualBase((float) $line['amount']) * ($percent / 100.0);
        }

        return round($points, 2);
    }

    /**
     * % PONDERADO real de un cobro (informativo: aviso de caja / recibo). Es el
     * porcentaje que el cliente vería si preguntara «¿y esto de dónde salió?».
     *
     * @param  array<int, array{study_type_id: int|null, amount: float}>  $lines
     */
    public function weightedPercent(array $lines, float $points): float
    {
        $base = $this->accrualBase((float) array_sum(array_column($lines, 'amount')));

        return $base > 0 ? round($points / $base * 100, 2) : 0.0;
    }

    // ──────────────────────────────── tarjeta ────────────────────────────────

    public function cardFor(Patient|int $patient): ?LoyaltyCard
    {
        $patientId = $patient instanceof Patient ? $patient->id : $patient;

        return LoyaltyCard::where('patient_id', $patientId)->first();
    }

    /**
     * La tarjeta del paciente, creándola si no existe (ALTA IMPLÍCITA al primer
     * movimiento: recepción no tiene que «dar de alta» a nadie antes de cobrar).
     */
    public function ensureCard(Patient|int $patient, string $origin = 'caja'): LoyaltyCard
    {
        $patientId = $patient instanceof Patient ? $patient->id : $patient;

        $card = LoyaltyCard::where('patient_id', $patientId)->first();
        if ($card) {
            return $card;
        }

        $card = LoyaltyCard::create([
            'patient_id' => $patientId,
            'active' => true,
            'issued_on' => Carbon::today(),
            'origin' => $origin,
        ]);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'LOYALTY_CARD_CREATE',
            'patient_id' => $patientId,
            'description' => "Tarjeta Cliente Frecuente #{$card->id} dada de alta para el paciente #{$patientId} (origen: {$origin})",
        ]);

        return $card;
    }

    /** Saldo de puntos del paciente. 0 si no tiene tarjeta. */
    public function balanceFor(Patient|int $patient): float
    {
        $card = $this->cardFor($patient);

        return $card ? $card->balance() : 0.0;
    }

    /**
     * Saldos de varios pacientes de un jalón (la caja los necesita por fila de la
     * Lista de Trabajo; una consulta por fila sería N+1).
     *
     * @param  int[]  $patientIds
     * @return array<int, float> patient_id => saldo
     */
    public function balancesFor(array $patientIds): array
    {
        if (! $patientIds) {
            return [];
        }

        return LoyaltyCard::query()
            ->whereIn('loyalty_cards.patient_id', $patientIds)
            ->where('loyalty_cards.active', true)
            ->leftJoin('loyalty_point_movements', 'loyalty_point_movements.loyalty_card_id', '=', 'loyalty_cards.id')
            ->groupBy('loyalty_cards.patient_id')
            ->selectRaw('loyalty_cards.patient_id, COALESCE(SUM(loyalty_point_movements.points), 0) as balance')
            ->pluck('balance', 'patient_id')
            ->map(fn ($b) => round((float) $b, 2))
            ->all();
    }

    // ────────────────────────────── movimientos ──────────────────────────────

    /**
     * Acumula puntos. Devuelve el movimiento, o null si no hay nada que acumular (un
     * cobro de puros servicios al 0% no ensucia el estado de cuenta).
     *
     * P2 · Una tarjeta DADA DE BAJA tampoco acumula. En el legacy la baja era
     * decorativa —la bandera existía y nadie la consultaba al cobrar—, así que dar de
     * baja no apagaba nada. Ese agujero no se porta: la baja corta los DOS caminos,
     * acumulación (esta guarda) y canje (`assertCanRedeem`).
     */
    public function accrue(
        LoyaltyCard $card,
        float $points,
        string $concept,
        ?int $paymentId = null,
        ?string $reference = null,
    ): ?LoyaltyPointMovement {
        $points = round($points, 2);
        if ($points <= 0 || ! $card->active) {
            return null;
        }

        $movement = LoyaltyPointMovement::create([
            'loyalty_card_id' => $card->id,
            'type' => LoyaltyPointMovement::TYPE_EARN,
            'points' => $points,
            'occurred_on' => Carbon::today(),
            'payment_id' => $paymentId,
            'user_id' => Auth::id(),
            'concept' => $concept,
            'origin' => 'pos',
            'reference' => $reference,
        ]);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'LOYALTY_ACCRUE',
            'patient_id' => $card->patient_id,
            'description' => "Tarjeta Cliente Frecuente: +{$points} pts al paciente #{$card->patient_id}"
                .($paymentId ? " por el cobro #{$paymentId}" : '')
                .'. Saldo: '.number_format($card->balance(), 2),
            'new_values' => [
                'loyalty_card_id' => $card->id,
                'movement_id' => $movement->id,
                'points' => $points,
                'payment_id' => $paymentId,
            ],
        ]);

        return $movement;
    }

    /**
     * Canjea puntos. **Rechaza** (excepción) si no alcanza el saldo: el cobro
     * completo se revierte con la transacción del POS — no se cobra a medias.
     */
    public function redeem(
        LoyaltyCard $card,
        float $points,
        string $concept,
        ?int $paymentId = null,
        ?string $reference = null,
    ): LoyaltyPointMovement {
        $points = round($points, 2);

        if ($points <= 0) {
            throw new \RuntimeException('El canje de puntos debe ser mayor a cero.');
        }

        $this->assertCanRedeem($card, $points);

        $movement = LoyaltyPointMovement::create([
            'loyalty_card_id' => $card->id,
            'type' => LoyaltyPointMovement::TYPE_REDEEM,
            'points' => -$points, // con signo: baja el saldo
            'occurred_on' => Carbon::today(),
            'payment_id' => $paymentId,
            'user_id' => Auth::id(),
            'concept' => $concept,
            'origin' => 'pos',
            'reference' => $reference,
        ]);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'LOYALTY_REDEEM',
            'patient_id' => $card->patient_id,
            'description' => "Tarjeta Cliente Frecuente: −{$points} pts canjeados por el paciente #{$card->patient_id}"
                .($paymentId ? " en el cobro #{$paymentId}" : '')
                .'. Saldo: '.number_format($card->balance(), 2),
            'new_values' => [
                'loyalty_card_id' => $card->id,
                'movement_id' => $movement->id,
                'points' => -$points,
                'payment_id' => $paymentId,
            ],
        ]);

        return $movement;
    }

    /**
     * Validación de canje. Se llama ANTES de tocar nada (para poder rechazar el cobro
     * ENTERO) y otra vez dentro de `redeem()`: el saldo no puede quedar negativo ni
     * aunque alguien llame al servicio por otro camino.
     */
    public function assertCanRedeem(LoyaltyCard $card, float $points): void
    {
        if (! $card->active) {
            throw new \RuntimeException('La Tarjeta Cliente Frecuente del paciente está inactiva; no se pueden canjear puntos.');
        }

        $balance = $card->balance();
        if (round($points, 2) > round($balance, 2) + 0.0001) {
            throw new \RuntimeException(
                'Saldo de puntos insuficiente: la tarjeta tiene '.number_format($balance, 2)
                .' pts y se intentan canjear '.number_format($points, 2)
                .' pts. El cobro NO se registró.'
            );
        }
    }

    // ───────────────────────────── estado de cuenta ──────────────────────────

    /**
     * Estado de cuenta de puntos del paciente: fecha, concepto, tipo, movimiento y
     * SALDO CORRIENTE (acumulado en orden cronológico, como un estado de cuenta
     * bancario). El último renglón cronológico cuadra con `balanceFor()`.
     *
     * @return array{card: array<string,mixed>|null, movements: list<array<string,mixed>>, balance: float}
     */
    public function statementFor(Patient|int $patient): array
    {
        $card = $this->cardFor($patient);

        if (! $card) {
            return ['card' => null, 'movements' => [], 'balance' => 0.0];
        }

        $running = 0.0;
        $movements = $card->movements()
            ->with('user:id,name')
            ->orderBy('occurred_on')
            ->orderBy('id')
            ->get()
            ->map(function (LoyaltyPointMovement $m) use (&$running) {
                $points = round((float) $m->points, 2);
                $running = round($running + $points, 2);

                return [
                    'id' => $m->id,
                    // Fecha formateada en SERVIDOR: `occurred_on` es un date y Eloquent lo
                    // serializa a UTC — dejar que el navegador lo interprete corre el día.
                    'date' => $m->occurred_on?->toDateString() ?? $m->created_at?->toDateString(),
                    'type' => $m->type,
                    'type_label' => $m->type === LoyaltyPointMovement::TYPE_EARN ? 'Ganó' : 'Canjeó',
                    'concept' => $m->concept ?? '—',
                    'points' => $points,
                    'balance' => $running,
                    'payment_id' => $m->payment_id,
                    'reference' => $m->reference,
                    'user' => $m->user?->name ?? '—',
                ];
            })
            ->all();

        // Se pinta el más reciente arriba, pero el saldo corriente se calculó en orden
        // cronológico (el único orden en el que un saldo tiene sentido).
        return [
            'card' => [
                'id' => $card->id,
                'active' => $card->active,
                'issued_on' => $card->issued_on?->toDateString(),
                'origin' => $card->origin,
            ],
            'movements' => array_reverse($movements),
            'balance' => $running,
        ];
    }

    /**
     * Puntos ganados / canjeados / saldo resultante de UN cobro — lo que imprime el
     * recibo. El saldo es el que había AL MOMENTO de ese cobro (movimientos hasta el
     * último de este pago), no el de hoy: una reimpresión no puede contradecir al
     * papel original.
     *
     * @return array{earned: float, redeemed: float, balance: float, has: bool}
     */
    public function summaryForPayment(int $paymentId): array
    {
        $movements = LoyaltyPointMovement::where('payment_id', $paymentId)->orderBy('id')->get();

        if ($movements->isEmpty()) {
            return ['earned' => 0.0, 'redeemed' => 0.0, 'balance' => 0.0, 'has' => false];
        }

        $cardId = $movements->first()->loyalty_card_id;
        $lastId = (int) $movements->max('id');

        $balance = (float) LoyaltyPointMovement::where('loyalty_card_id', $cardId)
            ->where('id', '<=', $lastId)
            ->sum('points');

        return [
            'earned' => round((float) $movements->where('type', LoyaltyPointMovement::TYPE_EARN)->sum('points'), 2),
            'redeemed' => round(abs((float) $movements->where('type', LoyaltyPointMovement::TYPE_REDEEM)->sum('points')), 2),
            'balance' => round($balance, 2),
            'has' => true,
        ];
    }
}
