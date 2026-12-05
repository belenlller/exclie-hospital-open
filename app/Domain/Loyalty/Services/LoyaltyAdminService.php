<?php

namespace App\Domain\Loyalty\Services;

use App\Models\AuditLog;
use App\Models\LoyaltyCard;
use App\Models\LoyaltyCardPrint;
use App\Models\LoyaltyExpiryRun;
use App\Models\LoyaltyPointMovement;
use App\Models\LoyaltyReason;
use App\Models\LoyaltyRule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * P2 · ADMINISTRACIÓN del programa de puntos: ajuste manual, baja/reactivación,
 * reposición del plástico, reverso por contrapartida y caducidad.
 *
 * Vive APARTE de `LoyaltyService` a propósito. Aquél es la mecánica del programa
 * (acumular, canjear, saldos) y lo llama la caja en cada cobro; esto es la palanca
 * administrativa, que crea o destruye PASIVO de la empresa y solo la toca quien pasa
 * el gate de catálogos. Mezclarlos invitaría a que la caja llame ajustes.
 *
 * REGLA TRANSVERSAL — nada se borra ni se marca «anulado». Deshacer es insertar la
 * CONTRAPARTIDA (el movimiento inverso con `reverses_movement_id`), porque el saldo es
 * `SUM(points)` sin filtros: una bandera «anulado» obliga a que TODOS los cálculos la
 * filtren, y el día que uno se olvide, todos los saldos mienten a la vez.
 */
class LoyaltyAdminService
{
    /** Valor de una regla del programa, LEÍDA DE LA BASE (nunca de una constante). */
    public function rule(string $key, ?string $default = null): ?string
    {
        return LoyaltyRule::where('key', $key)->value('value') ?? $default;
    }

    // ────────────────────────────── ajuste manual ────────────────────────────

    /**
     * Ajuste manual de puntos. Validaciones EN ORDEN: puntos ≠ 0 → motivo válido y
     * activo → tope desde BD → signo del motivo → saldo resultante no negativo.
     * Todo o nada, dentro de una transacción.
     */
    public function adjust(LoyaltyCard $card, float $points, int $reasonId, ?string $note = null): LoyaltyPointMovement
    {
        $points = round($points, 2);

        if (abs($points) < 0.01) {
            throw new \RuntimeException('Los puntos del ajuste no pueden ser 0.');
        }

        $reason = LoyaltyReason::where('id', $reasonId)->where('active', true)->first();
        if (! $reason) {
            throw new \RuntimeException('Selecciona un motivo de ajuste válido y activo.');
        }

        // EL TOPE VIVE EN LA BASE. Que estuviera quemado en el código fue la queja que
        // originó este programa: se cambia el dato, no el despliegue.
        $tope = (float) $this->rule(LoyaltyRule::AJUSTE_TOPE, '500');
        if (abs($points) > $tope) {
            throw new \RuntimeException(
                'El ajuste ('.number_format($points, 2).' pts) supera el tope de '
                .number_format($tope, 2).' pts por operación.'
            );
        }

        // El SIGNO del motivo manda: 1 solo abona, −1 solo carga, 0 ambos.
        if ($reason->sign === LoyaltyReason::SIGN_ABONA && $points < 0) {
            throw new \RuntimeException('Ese motivo solo permite ABONAR puntos.');
        }
        if ($reason->sign === LoyaltyReason::SIGN_CARGA && $points > 0) {
            throw new \RuntimeException('Ese motivo solo permite DESCONTAR puntos.');
        }

        return DB::transaction(function () use ($card, $points, $reason, $note) {
            $antes = $card->balance();
            $despues = round($antes + $points, 2);

            if ($despues < 0) {
                throw new \RuntimeException(
                    'El ajuste dejaría el saldo en '.number_format($despues, 2)
                    .' pts. No se permite saldo negativo.'
                );
            }

            $movement = LoyaltyPointMovement::create([
                'loyalty_card_id' => $card->id,
                'type' => LoyaltyPointMovement::TYPE_ADJUST,
                'points' => $points,
                'occurred_on' => Carbon::today(),
                'user_id' => Auth::id(),
                'concept' => $note !== null && trim($note) !== '' ? trim($note) : $reason->name,
                'origin' => 'admin',
                'reason_id' => $reason->id,
                'authorized_by' => Auth::id(),
            ]);

            // El rastro guarda el saldo ANTES y DESPUÉS: un ajuste sin ese par no se
            // puede auditar después sin recalcular toda la historia de la tarjeta.
            AuditLog::create([
                'user_id' => Auth::id(),
                'action' => 'LOYALTY_ADJUSTED',
                'patient_id' => $card->patient_id,
                'description' => "Ajuste manual de puntos (exp. {$card->patient_id}): "
                    .($points > 0 ? '+' : '').number_format($points, 2)." pts ({$reason->name}). "
                    .'Saldo '.number_format($antes, 2).' → '.number_format($despues, 2),
                'new_values' => [
                    'loyalty_card_id' => $card->id,
                    'movement_id' => $movement->id,
                    'points' => $points,
                    'reason_id' => $reason->id,
                    'balance_before' => $antes,
                    'balance_after' => $despues,
                ],
            ]);

            return $movement;
        });
    }

    // ──────────────────────────── baja y reposición ──────────────────────────

    /**
     * Baja LÓGICA: la tarjeta deja de acumular Y de canjear, y el saldo se CONSERVA.
     *
     * El dominio consulta `active` en los dos caminos (`LoyaltyService::accrue` y
     * `assertCanRedeem`). En el legacy la bandera existía y nadie la miraba al cobrar,
     * así que la baja era decorativa; ese agujero no se porta.
     */
    public function deactivate(LoyaltyCard $card, string $reason): LoyaltyCard
    {
        if (! $card->active) {
            throw new \RuntimeException('La tarjeta ya está dada de baja.');
        }

        $saldo = $card->balance();

        $card->update([
            'active' => false,
            'deactivated_at' => now(),
            'deactivation_reason' => $reason,
            'deactivated_by' => Auth::id(),
        ]);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'LOYALTY_CARD_DEACTIVATED',
            'patient_id' => $card->patient_id,
            'description' => "Baja de Tarjeta Cliente Frecuente (exp. {$card->patient_id}): {$reason}. "
                .'Saldo conservado: '.number_format($saldo, 2).' pts; acumulación y canje cortados.',
        ]);

        return $card->fresh();
    }

    /** Reactivar limpia los TRES campos de la baja: la tarjeta queda como estaba. */
    public function reactivate(LoyaltyCard $card): LoyaltyCard
    {
        $card->update([
            'active' => true,
            'deactivated_at' => null,
            'deactivation_reason' => null,
            'deactivated_by' => null,
        ]);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'LOYALTY_CARD_REACTIVATED',
            'patient_id' => $card->patient_id,
            'description' => "Reactivación de Tarjeta Cliente Frecuente (exp. {$card->patient_id}).",
        ]);

        return $card->fresh();
    }

    /**
     * REPOSICIÓN del plástico: no toca la tarjeta ni su saldo. El monedero es el
     * mismo; lo que se repuso fue el pedazo de plástico. Queda la constancia con su
     * motivo, y la reimpresión se hace desde la pantalla de siempre.
     */
    public function registerReplacement(LoyaltyCard $card, string $reason): LoyaltyCardPrint
    {
        $print = LoyaltyCardPrint::create([
            'loyalty_card_id' => $card->id,
            'patient_id' => $card->patient_id,
            'printed_at' => now(),
            'user_id' => Auth::id(),
            'kind' => LoyaltyCardPrint::KIND_REPLACEMENT,
            'reason' => $reason,
        ]);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'LOYALTY_CARD_REPLACED',
            'patient_id' => $card->patient_id,
            'description' => "Reposición de tarjeta (exp. {$card->patient_id}): {$reason}",
        ]);

        return $print;
    }

    /**
     * Marca una impresión REAL del plástico (no una vista previa).
     * `print_count` es CONTADOR: la N-ésima reimpresión también cuenta.
     */
    public function registerPrint(LoyaltyCard $card, string $kind = LoyaltyCardPrint::KIND_PRINT, ?string $batch = null): LoyaltyCardPrint
    {
        $card->update(['printed_at' => now(), 'print_count' => (int) $card->print_count + 1]);

        return LoyaltyCardPrint::create([
            'loyalty_card_id' => $card->id,
            'patient_id' => $card->patient_id,
            'printed_at' => now(),
            'user_id' => Auth::id(),
            'kind' => $kind,
            'batch' => $batch,
        ]);
    }

    // ──────────────────────────────── reverso ────────────────────────────────

    /**
     * Reverso por CONTRAPARTIDA: inserta el movimiento inverso apuntando al original.
     * Un canje mal hecho, un abono equivocado — cualquier movimiento se deshace así,
     * NUNCA con DELETE ni con una bandera «anulado».
     *
     * Candados: no se reversa un reverso, no se reversa dos veces el mismo movimiento,
     * y el reverso no puede dejar el saldo negativo.
     */
    public function reverse(LoyaltyPointMovement $movement, string $reason): LoyaltyPointMovement
    {
        if ($movement->reverses_movement_id) {
            throw new \RuntimeException('Ese movimiento ES un reverso; no se reversa un reverso.');
        }

        return DB::transaction(function () use ($movement, $reason) {
            // Revisión de seguridad 2026-11-25: «ya fue reversado» y el saldo se revisaban sin
            // candado: dos reversos simultáneos del mismo movimiento pasaban los dos (doble
            // contrapartida). Se bloquea la tarjeta y se revisa ya con el candado puesto.
            $card = \App\Models\LoyaltyCard::whereKey($movement->loyalty_card_id)->lockForUpdate()->firstOrFail();
            if (LoyaltyPointMovement::where('reverses_movement_id', $movement->id)->exists()) {
                throw new \RuntimeException('Ese movimiento ya fue reversado.');
            }
            $puntos = round(-1 * (float) $movement->points, 2);

            // Reversar un abono DESCUENTA: si el paciente ya usó esos puntos, el saldo
            // quedaría negativo, y eso no se permite.
            $antes = $card->balance();
            $despues = round($antes + $puntos, 2);
            if ($despues < 0) {
                throw new \RuntimeException(
                    'El reverso dejaría el saldo en '.number_format($despues, 2)
                    .' pts (el paciente ya usó esos puntos). No se permite saldo negativo.'
                );
            }

            $reverso = LoyaltyPointMovement::create([
                'loyalty_card_id' => $card->id,
                'type' => LoyaltyPointMovement::TYPE_REVERSAL,
                'points' => $puntos,
                'occurred_on' => Carbon::today(),
                'user_id' => Auth::id(),
                'concept' => 'Reverso del movimiento #'.$movement->id.': '.$reason,
                'origin' => 'admin',
                'authorized_by' => Auth::id(),
                'reverses_movement_id' => $movement->id,
            ]);

            AuditLog::create([
                'user_id' => Auth::id(),
                'action' => 'LOYALTY_REVERSED',
                'patient_id' => $card->patient_id,
                'description' => "Reverso del movimiento #{$movement->id} ("
                    .number_format((float) $movement->points, 2).' pts) '
                    ."exp. {$card->patient_id}: {$reason}. "
                    .'Saldo '.number_format($antes, 2).' → '.number_format($despues, 2),
                'new_values' => [
                    'movement_id' => $reverso->id,
                    'reverses_movement_id' => $movement->id,
                    'balance_before' => $antes,
                    'balance_after' => $despues,
                ],
            ]);

            return $reverso;
        });
    }

    // ─────────────────────────────── caducidad ───────────────────────────────

    /**
     * SIMULAR una corrida de caducidad. NO escribe ni un movimiento de puntos: deja
     * constancia en `loyalty_expiry_runs` con estado `previo` y devuelve el impacto.
     *
     * Base `ultimo_movimiento`: caduca TODO el saldo de quien no tiene movimientos
     * desde el corte − meses. Es exacta cuando el saldo es un SUM.
     *
     * @return array{run_id:int, patients:int, points:float, pasivo:float, sample:array}
     */
    public function simulateExpiry(Carbon $cutoff, int $months): array
    {
        $limite = $cutoff->copy()->subMonths($months)->toDateString();

        $candidatos = $this->expiryCandidates($limite)
            ->with('card.patient:id,first_name,paternal_last_name,maternal_last_name')
            ->get();

        $total = round((float) $candidatos->sum('saldo'), 2);

        $run = LoyaltyExpiryRun::create([
            'cutoff' => $cutoff->toDateString(),
            'months' => $months,
            'base' => 'ultimo_movimiento',
            'patients_count' => $candidatos->count(),
            'points_total' => $total,
            'status' => LoyaltyExpiryRun::STATUS_PREVIEW,
            'user_id' => Auth::id(),
        ]);

        return [
            'run_id' => $run->id,
            'patients' => $candidatos->count(),
            'points' => $total,
            'pasivo' => $this->pasivoTotal(),
            'sample' => $candidatos->take(40)->map(fn ($c) => [
                'patient' => trim(($c->card?->patient?->paternal_last_name ?? '').', '.($c->card?->patient?->first_name ?? '')),
                'expediente' => $c->card?->patient_id,
                // Fecha formateada en SERVIDOR: la pantalla no interpreta fechas.
                'ultimo' => $c->ultimo ? substr((string) $c->ultimo, 0, 10) : '—',
                'saldo' => round((float) $c->saldo, 2),
            ])->values()->all(),
        ];
    }

    /**
     * APLICAR una corrida — con los CUATRO candados, en orden:
     *  1. el interruptor en BD tiene que estar encendido (hoy nace APAGADO);
     *  2. quien aplica teclea literalmente «CADUCAR»;
     *  3. existe una simulación previa Y el recálculo no cambió (±0.01);
     *  4. la corrida no supera el % del pasivo permitido.
     *
     * @return array{batch:string, patients:int}
     */
    public function applyExpiry(int $runId, string $confirmText): array
    {
        // 1 · INTERRUPTOR. Sin política de negocio, nada caduca. Y no hay cron: esto
        // solo corre cuando una persona lo pide desde la pantalla.
        if ($this->rule(LoyaltyRule::CADUCIDAD_ACTIVA, '0') !== '1') {
            throw new \RuntimeException(
                'La caducidad está APAGADA. No hay política de negocio definida (meses y base): '
                .'hasta que exista, solo se puede simular.'
            );
        }

        // 2 · LA PALABRA, tal cual.
        if ($confirmText !== 'CADUCAR') {
            throw new \RuntimeException('Escribe CADUCAR (tal cual, en mayúsculas) para confirmar la corrida.');
        }

        $run = LoyaltyExpiryRun::where('id', $runId)
            ->where('status', LoyaltyExpiryRun::STATUS_PREVIEW)
            ->first();
        if (! $run) {
            throw new \RuntimeException('No hay una simulación previa para aplicar. Simula primero.');
        }

        // 3 · RECÁLCULO IDÉNTICO, con los mismos parámetros y la MISMA consulta que la
        // simulación: si el resultado cambió (hubo movimientos nuevos), no se aplica.
        $limite = Carbon::parse($run->cutoff)->subMonths((int) $run->months)->toDateString();
        $actual = $this->expiryCandidates($limite)->get();

        if (abs(round((float) $actual->sum('saldo'), 2) - (float) $run->points_total) > 0.01) {
            throw new \RuntimeException(
                'Los datos cambiaron desde la simulación (hubo movimientos nuevos). Vuelve a simular.'
            );
        }

        // 4 · TOPE % DEL PASIVO.
        $pasivo = $this->pasivoTotal();
        $topePct = (float) $this->rule(LoyaltyRule::CADUCIDAD_TOPE_PCT, '25');
        if ($pasivo > 0 && ((float) $run->points_total / $pasivo * 100) > $topePct) {
            throw new \RuntimeException(
                'La corrida caducaría el '.number_format((float) $run->points_total / $pasivo * 100, 1)
                ."% del pasivo; el tope es {$topePct}%."
            );
        }

        return DB::transaction(function () use ($run, $actual) {
            // Por LOTE: el lote es lo que hace la corrida reversible de un solo golpe.
            $batch = 'CAD'.now()->format('YmdHis').'-'.$run->id;
            $n = 0;

            foreach ($actual as $c) {
                LoyaltyPointMovement::create([
                    'loyalty_card_id' => $c->loyalty_card_id,
                    'type' => LoyaltyPointMovement::TYPE_EXPIRY,
                    'points' => round(-1 * (float) $c->saldo, 2),
                    'occurred_on' => Carbon::today(),
                    'user_id' => Auth::id(),
                    'concept' => 'Caducidad de puntos por inactividad (lote '.$batch.')',
                    'origin' => 'caducidad',
                    'batch' => $batch,
                ]);
                $n++;
            }

            $run->update(['status' => LoyaltyExpiryRun::STATUS_APPLIED, 'batch' => $batch]);

            AuditLog::create([
                'user_id' => Auth::id(),
                'action' => 'LOYALTY_EXPIRY_APPLIED',
                'description' => "Caducidad aplicada: lote {$batch}, {$n} paciente(s), "
                    .number_format((float) $run->points_total, 2).' pts.',
            ]);

            return ['batch' => $batch, 'patients' => $n];
        });
    }

    /**
     * REVERTIR una corrida completa, por CONTRAPARTIDAS. Nunca DELETE. Correrlo dos
     * veces no duplica: lo ya revertido se salta.
     */
    public function revertExpiry(string $batch): int
    {
        $movimientos = LoyaltyPointMovement::where('batch', $batch)
            ->where('type', LoyaltyPointMovement::TYPE_EXPIRY)
            ->get();

        if ($movimientos->isEmpty()) {
            throw new \RuntimeException('No hay movimientos de caducidad con ese lote.');
        }

        return DB::transaction(function () use ($movimientos, $batch) {
            $n = 0;
            foreach ($movimientos as $mov) {
                if (LoyaltyPointMovement::where('reverses_movement_id', $mov->id)->exists()) {
                    continue;
                }

                LoyaltyPointMovement::create([
                    'loyalty_card_id' => $mov->loyalty_card_id,
                    'type' => LoyaltyPointMovement::TYPE_REVERSAL,
                    'points' => round(-1 * (float) $mov->points, 2),
                    'occurred_on' => Carbon::today(),
                    'user_id' => Auth::id(),
                    'concept' => 'Reverso de caducidad (lote '.$batch.')',
                    'origin' => 'admin',
                    'reverses_movement_id' => $mov->id,
                    'batch' => $batch.'-REV',
                ]);
                $n++;
            }

            LoyaltyExpiryRun::where('batch', $batch)->update(['status' => LoyaltyExpiryRun::STATUS_REVERTED]);

            AuditLog::create([
                'user_id' => Auth::id(),
                'action' => 'LOYALTY_EXPIRY_REVERTED',
                'description' => "Caducidad revertida: lote {$batch}, {$n} contrapartida(s).",
            ]);

            return $n;
        });
    }

    /**
     * Candidatos a caducar: tarjetas con saldo POSITIVO cuyo último movimiento es
     * anterior al límite. UNA sola definición para simular y para aplicar — si fueran
     * dos consultas distintas, el candado 3 (recálculo idéntico) no probaría nada.
     */
    private function expiryCandidates(string $limite): \Illuminate\Database\Eloquent\Builder
    {
        return LoyaltyPointMovement::query()
            ->select('loyalty_card_id')
            ->selectRaw('SUM(points) as saldo')
            ->selectRaw('MAX(occurred_on) as ultimo')
            ->groupBy('loyalty_card_id')
            ->havingRaw('SUM(points) > 0')
            ->havingRaw('MAX(occurred_on) < ?', [$limite]);
    }

    /** Pasivo total del programa: SUM de TODOS los movimientos, sin filtros. */
    public function pasivoTotal(): float
    {
        return round((float) LoyaltyPointMovement::sum('points'), 2);
    }
}
