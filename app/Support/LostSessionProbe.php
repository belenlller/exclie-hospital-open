<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Sonda de sesiones perdidas.
 *
 * Los cierres de sesión del recorrido del 01-sep no se pudieron reproducir ni correlacionar
 * (sin acceso a los registros de Cloud Run en ese ciclo). Esta sonda deja la evidencia que
 * faltaba: cada vez que un invitado que TRAE cookie de sesión es mandado al login, escribe una
 * línea `session.lost` con la causa y la revisión que lo atendió.
 *
 * La cookie caduca con la misma vida que la sesión (`session.lifetime`, deslizante), así que
 * «el navegador manda la cookie pero la fila ya no existe» NO es una expiración normal: es una
 * sesión borrada antes de tiempo. Causas que distingue:
 *   - `row_missing`         la fila de `sessions` desapareció (borrado/recolección/BD distinta).
 *   - `expired`             la fila sigue con usuario pero su última actividad pasó de
 *                           `session.lifetime`: caducidad por inactividad (la causa medida el
 *                           16-oct: 3 h 12 min sin peticiones con el equipo dormido).
 *   - `row_with_user`       la fila tiene usuario y no ha caducado, y aun así no autenticó
 *                           (el usuario se borró o la sesión se invalidó sin cerrar la fila).
 *   - `row_without_user`    la fila existe sin usuario: hubo logout (p. ej. en otra pestaña),
 *                           el navegador nunca llegó a iniciar sesión, o es la MISMA sesión
 *                           que ya caducó y quedó guardada sin usuario en la petición anterior.
 *   - `cookie_undecryptable` llegó la cookie pero no se pudo descifrar (APP_KEY distinta).
 * Sin cookie no registra nada: es un visitante nuevo o una cookie vencida, lo esperado.
 *
 * Solo corre en la redirección de invitados (no en cada petición) y nunca altera la respuesta.
 * No registra PHI: ruta, revisión, minutos de inactividad y un prefijo del hash del id.
 */
class LostSessionProbe
{
    public static function record(Request $request): void
    {
        try {
            $reason = self::reason($request);

            if ($reason === null) {
                return;
            }

            Log::warning('session.lost', array_merge($reason, [
                'path' => $request->path(),
                'method' => $request->method(),
                'inertia' => $request->hasHeader('X-Inertia'),
                // Cloud Run inyecta K_REVISION: permite ver si la pérdida coincide con un cambio de revisión.
                'revision' => env('K_REVISION', 'local'),
            ]));
        } catch (\Throwable $e) {
            // La sonda nunca debe tumbar el login.
            report($e);
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function reason(Request $request): ?array
    {
        $cookie = config('session.cookie');

        if (! $request->cookies->has($cookie)) {
            return null;
        }

        // EncryptCookies conserva la llave pero deja en null la cookie que no pudo descifrar.
        if ($request->cookies->get($cookie) === null) {
            return ['reason' => 'cookie_undecryptable'];
        }

        if (config('session.driver') !== 'database' || ! $request->hasSession()) {
            return null;
        }

        $id = $request->session()->getId();
        $row = DB::connection(config('session.connection'))
            ->table(config('session.table', 'sessions'))
            ->where('id', $id)
            ->first(['user_id', 'last_activity']);

        $sid = substr(hash('sha256', $id), 0, 8);

        if ($row === null) {
            return ['reason' => 'row_missing', 'sid' => $sid];
        }

        $idleMinutes = intdiv(max(0, time() - (int) $row->last_activity), 60);

        if ($row->user_id === null) {
            return ['reason' => 'row_without_user', 'sid' => $sid, 'idle_minutes' => $idleMinutes];
        }

        // La sonda corre antes de que Laravel guarde la sesión de esta petición: la fila aún
        // conserva el usuario de la última petición autenticada.
        $reason = $idleMinutes >= (int) config('session.lifetime') ? 'expired' : 'row_with_user';

        return ['reason' => $reason, 'sid' => $sid, 'idle_minutes' => $idleMinutes];
    }
}
