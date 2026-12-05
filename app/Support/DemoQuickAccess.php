<?php

namespace App\Support;

use App\Models\User;

/**
 * Los accesos rápidos del login: botones que entran con una cuenta de DEMOSTRACIÓN.
 *
 * ── POR QUÉ VIVEN EN EL SERVIDOR ────────────────────────────────────────────────
 * Hasta el 23-oct la lista estaba escrita en `Login.vue` con la contraseña en claro. El
 * bundle de Vite es público: apagar la bandera escondía los botones, pero cualquiera que
 * abriera el JS del login seguía leyendo correo y contraseña de las siete cuentas, la de
 * Administrador incluida. Ocultar no cerraba nada.
 *
 * Ahora la pantalla solo recibe nombre y correo, y solo cuando los accesos están abiertos. El
 * botón no manda contraseña: entra por `POST /login/rapido`, que responde 403 si la bandera está
 * apagada o la clínica declaró datos reales. La contraseña no sale del servidor.
 *
 * Diferencia con la clínica: aquí la bandera nace APAGADA (`LOGIN_QUICK_ACCESS`, por omisión
 * false). Una instalación nueva no ofrece entradas sin contraseña hasta que alguien lo decide en
 * su `.env`; la demo de la casa la enciende ahí.
 */
class DemoQuickAccess
{
    /**
     * Un botón por puesto, en el orden en que se pintan. Son las mismas cuentas que siembra
     * `DemoUsersSeeder` (correo => etiqueta del botón).
     */
    public const CUENTAS = [
        'admin@his.test' => 'Administrador',
        'medico@his.test' => 'Médico',
        'recepcion@his.test' => 'Admisión',
        'admin.caja@his.test' => 'Admisión · caja',
        'enfermeria@his.test' => 'Enfermería',
        'quirofano@his.test' => 'Enf. quirúrgica',
        'almacen@his.test' => 'Almacén',
        'tecnico@his.test' => 'Técnico',
        'captura@his.test' => 'Capturista',
    ];

    /**
     * ¿Se ofrecen los accesos rápidos? Hacen falta las dos llaves: la bandera de siempre
     * (`LOGIN_QUICK_ACCESS`, se apaga sin desplegar) y que la base siga siendo de
     * demostración. Con datos reales no hay bandera que los reabra.
     */
    public static function abiertos(): bool
    {
        return (bool) config('app.login_quick_access') && ClinicMode::esDemostracion();
    }

    /**
     * Lo que ve la pantalla: nombre y correo, nunca la contraseña. Solo las cuentas que de
     * verdad existen como demostración y activas; un botón hacia una cuenta borrada, dada de
     * baja o convertida en real no se pinta.
     *
     * @return list<array{name: string, email: string}>
     */
    public static function paraLogin(): array
    {
        if (! self::abiertos()) {
            return [];
        }

        $existentes = User::whereIn('email', array_keys(self::CUENTAS))
            ->where('is_demo', true)
            ->where('active', true)
            ->pluck('email')
            ->all();

        $botones = [];
        foreach (self::CUENTAS as $email => $nombre) {
            if (in_array($email, $existentes, true)) {
                $botones[] = ['name' => $nombre, 'email' => $email];
            }
        }

        return $botones;
    }

    /**
     * La cuenta con la que entra un botón, o null si ese botón no debe abrir nada: accesos
     * cerrados, correo fuera de la lista, o cuenta que ya no es de demostración o está inactiva.
     */
    public static function cuentaPara(string $email): ?User
    {
        if (! self::abiertos() || ! array_key_exists($email, self::CUENTAS)) {
            return null;
        }

        return User::where('email', $email)
            ->where('is_demo', true)
            ->where('active', true)
            ->first();
    }
}
