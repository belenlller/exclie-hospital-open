<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\AccessProfile;
use App\Models\Branch;
use App\Models\Surgeon;
use App\Models\User;
use App\Support\ClinicMode;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Usuarios de prueba por rol (PDF punto 1: "agrega esos roles a la pantalla de
 * inicio"). **Idempotente** (firstOrCreate por email): seguro en prod de pruebas
 * (SEED_CATALOGS=true). Sin PHI. Quitar al entrar datos/usuarios reales.
 */
class DemoUsersSeeder extends Seeder
{
    /**
     * Cuentas demo cuyo PUESTO no se deduce de su rol legado. Enfermería, quirófano y almacén
     * no tenían cuenta de prueba: los accesos rápidos solo daban Admisión (cuatro cuentas con
     * el mismo menú), médico y administrador, y no había cómo enseñar lo que ve una enfermera.
     * Lo lee también `AccessProfileSeeder::migrateUsers()` para la base recién creada.
     */
    public const PERFIL_POR_CORREO = [
        'enfermeria@his.test' => 'enfermeria',
        'quirofano@his.test' => 'enfermera-quirurgica',
        'almacen@his.test' => 'almacen',
    ];

    /**
     * Cédula FICTICIA del médico demo mientras no tenga otra. `ClinicaDemoDataSeeder` la cambia
     * por la de su ficha («Dr. Emiliano Vargas Sotelo»): es la misma persona.
     */
    public const CONTRASENAS_PUBLICAS = ['password'];

    /**
     * Hash de una contraseña aleatoria que nadie conoce (ni este código). Las cuentas demo
     * entran por el acceso rápido (`POST /login/rapido`), que no pide contraseña; tener una
     * conocida solo servía para entrar por el formulario cuando los accesos están cerrados.
     */
    public static function contrasenaDesconocida(): string
    {
        return Hash::make(Str::random(64));
    }

    /** ¿La cuenta sigue con una contraseña que fue pública? */
    public static function tieneContrasenaPublica(User $usuario): bool
    {
        foreach (self::CONTRASENAS_PUBLICAS as $publica) {
            if (Hash::check($publica, (string) $usuario->password)) {
                return true;
            }
        }

        return false;
    }

    public function run(): void
    {
        $branch = Branch::where('name', 'Unidad Principal')->first() ?? Branch::first();
        if (! $branch) {
            return; // sin catálogo base no se siembra nada
        }

        // Un usuario por cada acceso rápido del login (`App\Support\DemoQuickAccess::CUENTAS`):
        // los correos DEBEN coincidir. El botón entra sin contraseña por `/login/rapido`.
        $users = [
            ['email' => 'admin@his.test', 'name' => 'Admin del Sistema', 'role' => UserRole::ADMIN, 'pin' => '1010'],
            ['email' => 'medico@his.test', 'name' => 'Dr. Médico Tratante', 'role' => UserRole::MEDICO, 'pin' => '3030'],
            ['email' => 'recepcion@his.test', 'name' => 'Laura Recepción', 'role' => UserRole::RECEPCION, 'pin' => '5555'],
            ['email' => 'admin.caja@his.test', 'name' => 'Ana Administrativo', 'role' => UserRole::ADMINISTRATIVO, 'pin' => '2020'],
            ['email' => 'tecnico@his.test', 'name' => 'Tec. Carlos', 'role' => UserRole::TECNICO, 'pin' => '6666'],
            ['email' => 'captura@his.test', 'name' => 'Capturista de Datos', 'role' => UserRole::CAPTURISTA, 'pin' => '7777'],
            ['email' => 'enfermeria@his.test', 'name' => 'Enf. Rosa Recuperación', 'role' => UserRole::ENFERMERIA, 'pin' => '8181'],
            ['email' => 'quirofano@his.test', 'name' => 'Enf. Quirófano', 'role' => UserRole::ENFERMERIA, 'pin' => '8282'],
            ['email' => 'almacen@his.test', 'name' => 'Almacén', 'role' => UserRole::TECNICO, 'pin' => '8383'],
        ];

        foreach ($users as $u) {
            $existe = User::where('email', $u['email'])->exists();
            // Con datos reales ya no se abren cuentas de demostración nuevas.
            if (! $existe && ClinicMode::esReal()) {
                continue;
            }
            // El PIN es único: si alguien ya lo usa, la cuenta nace sin PIN en vez de tumbar
            // el arranque (este seeder corre en cada despliegue).
            if (! $existe && User::where('pin', $u['pin'])->exists()) {
                $u['pin'] = null;
            }
            $usuario = User::firstOrCreate(
                ['email' => $u['email']],
                [
                    'name' => $u['name'],
                    // Aleatoria y desconocida: el acceso rápido no la necesita (revisión 2026-11-25).
                    'password' => self::contrasenaDesconocida(),
                    // Cuenta de DEMOSTRACIÓN: deja de autenticar cuando la clínica declara
                    // que su base tiene datos reales (`ClinicMode`).
                    'is_demo' => true,
                    'role' => $u['role'],
                    'branch_id' => $branch->id,
                    'pin' => $u['pin'],
                    'show_kpis' => false,
                    'active' => true,
                ],
            );

            // Una cuenta demo YA sembrada conserva la contraseña que fue pública: se rota aquí,
            // y solo esa. Si alguien de la casa le puso otra a propósito, no se le pisa.
            if (! $usuario->wasRecentlyCreated && $usuario->is_demo && self::tieneContrasenaPublica($usuario)) {
                $usuario->forceFill(['password' => self::contrasenaDesconocida()])->save();
            }
        }

        $this->asignarPuestos();
        $this->ligarMedicoAlCatalogoQuirurgico();
    }

    /** Puesto de las cuentas demo que no lo deducen del rol. Solo si aún no tienen uno. */
    private function asignarPuestos(): void
    {
        foreach (self::PERFIL_POR_CORREO as $email => $slug) {
            $perfil = AccessProfile::where('slug', $slug)->first();
            $usuario = User::where('email', $email)->whereNull('access_profile_id')->first();
            if ($perfil && $usuario) {
                $usuario->forceFill(['access_profile_id' => $perfil->id])->save();
            }
        }
    }

    /**
     * La cuenta demo del médico necesita ser cirujano del catálogo para ver «sus» cirugías:
     * la bandeja de Procedimientos filtra por la cuenta del cirujano asignado, y
     * ningún cirujano tenía cuenta, así que el médico de la demo entraba a una bandeja vacía.
     * Solo en modo demostración, y sin tocar a ningún cirujano real.
     */
    private function ligarMedicoAlCatalogoQuirurgico(): void
    {
        if (ClinicMode::esReal()) {
            return;
        }
        $medico = User::where('email', 'medico@his.test')->where('is_demo', true)->first();
        if (! $medico || Surgeon::where('user_id', $medico->id)->exists()) {
            return;
        }

        $cirujano = Surgeon::whereNull('user_id')->where('name', $medico->name)->first()
            ?? new Surgeon(['name' => $medico->name, 'specialty' => 'Cirugía plástica, estética y reconstructiva', 'active' => true]);
        $cirujano->forceFill(['user_id' => $medico->id])->save();
    }
}
