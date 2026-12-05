<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Models\User;
use App\Support\DemoQuickAccess;
use App\Support\LoginThrottle;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

class AuthController extends Controller
{
    /**
     * Pantalla de aterrizaje según el rol. Evita el 403 de mandar a todos a /main
     * (que Médico y Técnico no podían ver). Cada rol cae en una pantalla que SÍ puede abrir.
     */
    private function homeFor(?User $user): string
    {
        // Todos los usuarios entran al TABLERO (/dashboard) por defecto; desde ahí ven sus KPIs y
        // navegan con el menú lateral (decisión de producto, 2026-06-25). $user se conserva por si a futuro
        // se quiere un landing por rol.
        return '/dashboard';
    }

    /**
     * Show the login form.
     */
    public function showLoginForm(): Response|RedirectResponse
    {
        if (Auth::check()) {
            return redirect($this->homeFor(Auth::user()));
        }

        return Inertia::render('Auth/Login', [
            // Los accesos rápidos se ocultan Y se cierran (ver `login()` y `quickLogin()`):
            // esto es sólo la mitad visible de la compuerta, no la compuerta.
            'quickAccess' => DemoQuickAccess::abiertos(),
            // Nombre y correo de cada botón, nunca la contraseña. Vacío si están cerrados.
            'testingAccounts' => DemoQuickAccess::paraLogin(),
            // Aviso del registro de visitas (DemoVisitTracker): se muestra mientras registra.
            'demoVisitNotice' => (bool) config('demo_visits.enabled') && \App\Support\ClinicMode::esDemostracion(),
        ]);
    }

    /**
     * Acceso rápido de demostración: entra con una cuenta `is_demo` sin teclear contraseña.
     *
     * Antes el botón llenaba el formulario con la contraseña escrita en el JS público.
     * Ahora la contraseña no sale del servidor y esta ruta es la que se cierra: 403 con la
     * bandera `login_quick_access` apagada o con la base en datos reales.
     */
    public function quickLogin(Request $request): RedirectResponse
    {
        $email = (string) $request->validate(['email' => ['required', 'email']])['email'];

        $usuario = DemoQuickAccess::cuentaPara($email);
        abort_unless($usuario, 403, 'Los accesos rápidos de prueba están cerrados.');

        Auth::login($usuario);
        $request->session()->regenerate();

        \App\Models\AuditLog::create([
            'user_id' => $usuario->id,
            'action' => 'LOGIN_SUCCESS',
            'description' => 'Usuario inició sesión con un acceso rápido de demostración.',
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->intended($this->homeFor($usuario));
    }

    /**
     * Handle authentication attempt.
     */
    public function login(Request $request, LoginThrottle $throttle)
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required'],
        ]);
        $ip = (string) $request->ip();

        // Límite de intentos (revisión de seguridad 2026-11-23, porte de la clínica): se revisa
        // ANTES de tocar la contraseña, así un intento bloqueado no gasta bcrypt ni escribe
        // bitácora (sólo el fallo que abre el bloqueo la escribe).
        if ($espera = $throttle->segundosDeEspera($credentials['email'], $ip)) {
            return back()->withErrors(['email' => LoginThrottle::mensaje($espera)])->onlyInput('email');
        }

        // Cuando la clínica declara que su base tiene datos REALES, las cuentas
        // sembradas para demostración dejan de abrir la puerta. Ocultar los botones del
        // login (`login_quick_access`) no bastaba: las cuentas seguían existiendo con la
        // contraseña sembrada, y quien la supiera entraba escribiéndola.
        // No se borran —la bitácora de quién hizo qué las referencia—, sólo no autentican.
        if (\App\Support\ClinicMode::esReal()) {
            $usuario = \App\Models\User::where('email', $credentials['email'])->first();

            if ($usuario?->is_demo) {
                \App\Models\AuditLog::create([
                    'action' => 'LOGIN_BLOCKED_DEMO_ACCOUNT',
                    'description' => 'Intento de entrar con una cuenta de demostración en una base con datos reales: '.$credentials['email'],
                    'ip_address' => $request->ip(),
                    'user_agent' => $request->userAgent(),
                ]);

                // Cuenta como fallo en las dos capas del límite. Sin esto, con `clinic_live`
                // encendido los correos demo (públicos hasta el 10-23) daban intentos
                // sin freno y un asiento de bitácora por intento.
                return $this->bloqueoTrasFallo($request, $throttle, $credentials['email'], $ip)
                    ?? back()->withErrors([
                        'email' => 'Esta cuenta era de demostración y quedó cerrada al pasar el sistema a uso real. Pida su cuenta al administrador.',
                    ]);
            }
        }

        // Cuenta INACTIVA (dada de baja en Configuración → Usuarios): no autentica. Antes
        // `active = false` solo la ocultaba de las listas y la persona seguía entrando con su
        // contraseña (revisión de seguridad 2026-11-23). Responde igual que una contraseña
        // equivocada para no confirmar qué correos existen.
        if (Auth::attempt([...$credentials, 'active' => true], $request->boolean('remember'))) {
            $request->session()->regenerate();
            $throttle->registrarAcierto($credentials['email'], $ip);

            // Store audit log for successful login
            \App\Models\AuditLog::create([
                'user_id' => Auth::id(),
                'action' => 'LOGIN_SUCCESS',
                'description' => 'Usuario inició sesión exitosamente.',
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            return redirect()->intended($this->homeFor(Auth::user()));
        }

        // Store audit log for failed login attempt
        \App\Models\AuditLog::create([
            'action' => 'LOGIN_FAILED',
            'description' => 'Intento fallido de inicio de sesión para el correo: ' . $credentials['email'],
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return $this->bloqueoTrasFallo($request, $throttle, $credentials['email'], $ip)
            ?? back()->withErrors([
                'email' => 'Las credenciales proporcionadas no coinciden con nuestros registros.',
            ])->onlyInput('email');
    }

    /**
     * Suma un fallo al límite de intentos. Si ESTE fallo abre un bloqueo, lo asienta
     * (`LOGIN_LOCKOUT`) y devuelve la respuesta con el aviso; si no, null.
     */
    private function bloqueoTrasFallo(Request $request, LoginThrottle $throttle, string $email, string $ip): ?RedirectResponse
    {
        $bloqueo = $throttle->registrarFallo($email, $ip);
        if (! $bloqueo) {
            return null;
        }

        \App\Models\AuditLog::create([
            'action' => 'LOGIN_LOCKOUT',
            'description' => $bloqueo.' Correo: '.$email,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return back()->withErrors([
            'email' => LoginThrottle::mensaje($throttle->segundosDeEspera($email, $ip)),
        ])->onlyInput('email');
    }

    /**
     * Handle logout.
     */
    public function logout(Request $request)
    {
        $userId = Auth::id();

        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        if ($userId) {
            \App\Models\AuditLog::create([
                'user_id' => $userId,
                'action' => 'LOGOUT',
                'description' => 'Usuario cerró sesión.',
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        }

        return redirect('/');
    }
}
