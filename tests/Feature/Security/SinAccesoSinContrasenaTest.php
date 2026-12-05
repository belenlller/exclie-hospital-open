<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\User;
use FilesystemIterator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Env;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

/**
 * NADIE ENTRA SIN CONTRASEÑA CON LA CONFIGURACIÓN DEL REPOSITORIO.
 *
 * Revisión de la versión abierta (2026-12-05), dos puertas:
 *  1. Con `APP_ENV=local`, el valor de `.env.example`, se registraban `/test-dashboard` y
 *     `/test-reports`: hacían `Auth::login()` como el primer usuario del rol pedido, sin credenciales.
 *     Una instalación hecha con el README quedaba abierta. Se quitaron.
 *  2. Los accesos rápidos del login (`POST /login/rapido`) entran sin contraseña con las cuentas de
 *     demostración, Administrador incluido, y venían ENCENDIDOS por omisión. Ahora se encienden solo con
 *     `LOGIN_QUICK_ACCESS=true`.
 *
 * Las rutas que dependen del entorno no se registran en las pruebas (`APP_ENV=testing`), así que parte
 * de esta prueba lee el código.
 */
class SinAccesoSinContrasenaTest extends TestCase
{
    use RefreshDatabase;

    /** Formas de abrir una sesión sin pasar por la contraseña. */
    private const INICIO_POR_CODIGO = '/(Auth::|auth\(\)->|guard\([^)]*\)->)(login|loginUsingId|onceUsingId)\s*\(/';

    /**
     * Los únicos inicios de sesión por código permitidos, y por qué:
     *  · AuthController: el acceso rápido de demostración, detrás de DemoQuickAccess (cerrado por
     *    omisión y con la base en datos reales).
     *  · PatientPortalController: la paciente que acaba de crear su cuenta con su propia contraseña.
     */
    private const PERMITIDOS = [
        'app/Http/Controllers/AuthController.php',
        'app/Http/Controllers/PatientPortalController.php',
    ];

    public function test_las_rutas_de_depuracion_no_existen_en_ningun_entorno(): void
    {
        $rutas = (string) file_get_contents(base_path('routes/web.php'));

        foreach (['/test-dashboard', '/test-reports'] as $uri) {
            $this->assertStringNotContainsString("'{$uri}'", $rutas);
        }
        $this->assertDoesNotMatchRegularExpression('/environment\(\s*[\'"]local[\'"]\s*\)/', $rutas,
            'Una ruta registrada solo con APP_ENV=local queda abierta en cualquier instalación hecha con la plantilla.');
    }

    public function test_ninguna_otra_ruta_ni_clase_inicia_sesion_por_codigo(): void
    {
        $hallazgos = [];

        foreach (['app', 'routes', 'bootstrap', 'config'] as $carpeta) {
            $archivos = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path($carpeta), FilesystemIterator::SKIP_DOTS));
            foreach ($archivos as $archivo) {
                $ruta = $archivo->getPathname();
                if ($archivo->getExtension() !== 'php' || str_starts_with($ruta, base_path('bootstrap/cache'))) {
                    continue;
                }
                $relativa = substr($ruta, strlen(base_path()) + 1);
                if (! in_array($relativa, self::PERMITIDOS, true)
                    && preg_match(self::INICIO_POR_CODIGO, (string) file_get_contents($ruta))) {
                    $hallazgos[] = $relativa;
                }
            }
        }

        $this->assertSame([], $hallazgos, implode("\n", array_merge(
            ['Inicio de sesión sin contraseña en:'],
            array_map(fn ($h) => "  · {$h}", $hallazgos),
            ['', 'Las cuentas entran por /login (Auth::attempt).'],
        )));
    }

    public function test_los_accesos_rapidos_vienen_cerrados_por_omision(): void
    {
        // Sin la variable, el valor de config/app.php es «cerrado»…
        $antes = Env::get('LOGIN_QUICK_ACCESS');
        putenv('LOGIN_QUICK_ACCESS');
        unset($_ENV['LOGIN_QUICK_ACCESS'], $_SERVER['LOGIN_QUICK_ACCESS']);
        try {
            $config = require config_path('app.php');
        } finally {
            if ($antes !== null) {
                $valor = is_bool($antes) ? ($antes ? 'true' : 'false') : (string) $antes;
                putenv("LOGIN_QUICK_ACCESS={$valor}");
                $_ENV['LOGIN_QUICK_ACCESS'] = $_SERVER['LOGIN_QUICK_ACCESS'] = $valor;
            }
        }
        $this->assertFalse($config['login_quick_access'], 'Los accesos rápidos no pueden venir abiertos por omisión.');

        // …y la plantilla del .env tampoco los enciende.
        $this->assertMatchesRegularExpression('/^LOGIN_QUICK_ACCESS=false$/m', (string) file_get_contents(base_path('.env.example')));
    }

    public function test_con_los_accesos_cerrados_el_boton_del_administrador_no_entra(): void
    {
        config(['app.login_quick_access' => false]);
        Branch::factory()->create(['name' => 'Unidad Principal']);
        User::factory()->create([
            'email' => 'admin@his.test', 'role' => UserRole::ADMIN, 'active' => true, 'is_demo' => true,
        ]);

        $this->post('/login/rapido', ['email' => 'admin@his.test'])->assertForbidden();
        $this->assertGuest();
        $this->get('/')->assertOk()->assertInertia(fn ($page) => $page->where('testingAccounts', []));
    }
}
