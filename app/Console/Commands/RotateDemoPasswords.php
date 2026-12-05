<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\User;
use Database\Seeders\DemoUsersSeeder;
use Illuminate\Console\Command;

/**
 * Rota la contraseña de TODAS las cuentas de demostración (`users.is_demo`) a una aleatoria que
 * nadie conoce (revisión de seguridad 2026-11-25).
 *
 * Las cuentas demo se sembraron con una contraseña que estuvo escrita en el JS público del
 * login. Desde A3 los botones del login entran por `POST /login/rapido`, que no pide
 * contraseña, así que la contraseña ya no le sirve a nadie de la casa y solo abría la puerta
 * del formulario cuando los accesos rápidos están cerrados. `DemoUsersSeeder` rota sola la
 * contraseña pública al sembrar; esta orden es para la base que ya existe, porque el despliegue
 * no corre seeders.
 *
 *  1. Ensayo por defecto: sin `--ejecutar` solo dice cuántas cuentas tocaría.
 *  2. Solo cuentas `is_demo`. Una cuenta real nunca pasa por aquí.
 *  3. No imprime contraseñas: no hay nada que imprimir, son aleatorias y se tiran.
 */
class RotateDemoPasswords extends Command
{
    protected $signature = 'demo:rotar-contrasenas {--ejecutar : Rota de verdad (sin esta bandera solo cuenta)}';

    protected $description = 'Pone una contraseña aleatoria y desconocida a cada cuenta de demostración (is_demo). Ensayo por defecto.';

    public function handle(): int
    {
        $cuentas = User::where('is_demo', true)->orderBy('id')->get();

        if (! $this->option('ejecutar')) {
            $this->info("Ensayo: {$cuentas->count()} cuenta(s) de demostración recibirían una contraseña aleatoria. Repita con --ejecutar.");

            return self::SUCCESS;
        }

        foreach ($cuentas as $cuenta) {
            $cuenta->forceFill(['password' => DemoUsersSeeder::contrasenaDesconocida()])->save();
        }

        AuditLog::create([
            'action' => 'DEMO_PASSWORDS_ROTATED',
            'description' => "Contraseñas de {$cuentas->count()} cuenta(s) de demostración rotadas a valores aleatorios (demo:rotar-contrasenas).",
        ]);

        $this->info("Listo: {$cuentas->count()} cuenta(s) de demostración con contraseña aleatoria. Los accesos rápidos siguen entrando sin contraseña.");

        return self::SUCCESS;
    }
}
