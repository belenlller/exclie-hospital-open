<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AccessProfile;
use App\Models\User;
use App\Support\ProfileGates;
use App\Support\ViewAccess;
use App\Support\ViewRegistry;
use Database\Seeders\AccessProfileSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

/**
 * PERFILES DE ACCESO — «borrón y cuenta nueva» de los roles (decisión de producto, 2026-08-28).
 *
 * Lo que este archivo amarra, en el orden en que dolería que se rompiera:
 *
 *  1. LA MATRIZ DE LA CLÍNICA ES EJECUTABLE. La spec §2 trae una tabla de visualizar/editar
 *     por puesto. Aquí cada perfil sembrado entra a lo suyo (200) y choca contra 403 en lo
 *     demás. Un permiso "que se ve bien en la pantalla de configuración" no vale nada: lo
 *     que vale es qué contesta la URL.
 *  2. EL MÉDICO NO VE FINANZAS NI ADMINISTRACIÓN. Es la decisión explícita del responsable del producto sobre
 *     el consultorio de un médico: no lleva perfil propio, es el perfil de MÉDICO, «porque
 *     ningún médico ve finanzas». Si mañana alguien le abre Reportes al médico por comodidad,
 *     esta prueba lo detiene.
 *  3. UN PERFIL NUEVO FUNCIONA SIN PROGRAMADOR. Se crea desde la pantalla, se le marcan
 *     capacidades desde la pantalla, se le asigna una persona desde la pantalla, y esa
 *     persona entra. Ése es el motivo entero del refactor: la siguiente clínica con otros
 *     puestos no debe obligar a tocar el enum.
 *  4. NADIE SE QUEDA SIN LLAVES. Tras la migración queda un administrador funcional, y el
 *     sistema se niega a quitarse el último.
 *  5. EL MAPA DE GATES ESTÁ COMPLETO. Un gate sin traducir niega para los usuarios con
 *     perfil; la prueba de completitud evita que el 39.º gate nazca huérfano.
 */
class AccessProfileTest extends TestCase
{
    use RefreshDatabase;

    private function seedProfiles(): void
    {
        $this->seed(AccessProfileSeeder::class);
        ViewAccess::flush();
    }

    private function userWith(string $slug, array $attrs = []): User
    {
        $profile = AccessProfile::where('slug', $slug)->firstOrFail();

        return User::factory()->create(array_merge([
            'access_profile_id' => $profile->id,
            // El rol viejo se deja a propósito en algo que NO abre nada: si una prueba pasa
            // es por el perfil, no porque el enum siguiera mandando por debajo.
            'role' => UserRole::DEPENDENCIA,
            'active' => true,
        ], $attrs));
    }

    /** Comprueba de golpe qué abre y qué rebota una persona. */
    private function assertRutas(User $user, array $permitidas, array $prohibidas): void
    {
        foreach ($permitidas as $ruta) {
            $this->actingAs($user)->get($ruta)->assertStatus(200, "Debería poder entrar a {$ruta}");
        }
        foreach ($prohibidas as $ruta) {
            $this->actingAs($user)->get($ruta)->assertStatus(403, "NO debería entrar a {$ruta}");
        }
    }

    public function test_el_seeder_siembra_los_siete_perfiles_de_la_clinica(): void
    {
        $this->seedProfiles();

        $esperados = ['admin', 'admision', 'almacen', 'enfermeria', 'enfermera-quirurgica', 'jefa-enfermeria', 'medico'];
        foreach ($esperados as $slug) {
            $this->assertDatabaseHas('access_profiles', ['slug' => $slug, 'is_system' => true]);
        }

        // El consultorio de un médico NO estrena perfil: es el de médico (decisión de producto).
        $this->assertDatabaseMissing('access_profiles', ['slug' => 'consultorio-medico']);
        $this->assertSame(7, AccessProfile::count());

        // Y el ADMIN es el único con poder cableado.
        $this->assertSame(1, AccessProfile::where('is_admin', true)->count());
    }

    public function test_correr_el_seeder_dos_veces_no_duplica_ni_pisa_lo_ajustado(): void
    {
        $this->seedProfiles();

        $almacen = AccessProfile::where('slug', 'almacen')->first();
        $almacen->update(['name' => 'Compras y almacén']);
        $almacen->capabilities()->where('view_key', 'menu.inventarios')->delete();

        $this->seed(AccessProfileSeeder::class);

        $this->assertSame(7, AccessProfile::count());
        $this->assertSame('Compras y almacén', $almacen->fresh()->name);
        // Lo que la clínica quitó desde la pantalla sigue quitado: el seeder no lo revive.
        $this->assertSame(0, $almacen->capabilities()->where('view_key', 'menu.inventarios')->count());
    }

    public function test_el_admin_sigue_viendolo_todo(): void
    {
        $this->seedProfiles();
        $admin = $this->userWith('admin');

        $this->assertRutas($admin, [
            '/finances', '/reports', '/inventory', '/proveedores', '/corte', '/facturas',
            '/catalogs', '/medicos', '/patients', '/interpretations', '/main', '/perfiles',
        ], []);

        // Y su mapa de capacidades no tiene un solo apagado entre las vistas sin feature flag.
        $caps = ViewAccess::capabilities($admin->fresh());
        foreach (ViewRegistry::all() as $def) {
            if ($def['feature'] !== null) {
                continue; // esas dependen del flag de instalación, no del perfil
            }
            $this->assertTrue($caps[$def['key']]['ver'], "El admin debería ver {$def['key']}");
        }
    }

    public function test_el_medico_no_ve_finanzas_ni_administracion(): void
    {
        $this->seedProfiles();
        $medico = $this->userWith('medico');

        $this->assertRutas(
            $medico,
            ['/dashboard', '/configuracion', '/interpretations', '/patients', '/main', '/medicos', '/reportes/terapias'],
            [
                // Dinero
                '/finances', '/corte', '/facturas', '/cotizaciones', '/emisores', '/reports',
                '/tarjetas-admin', '/ai-credits',
                // Administración
                '/catalogs', '/inventory', '/proveedores', '/marketing', '/documentoslegales',
                '/arco', '/perfiles',
            ],
        );

        // Y tampoco puede dar de alta un médico ni tocar sus datos bancarios: mira, no edita.
        $this->actingAs($medico)->post('/medicos', ['name' => 'X'])->assertStatus(403);
        $this->assertFalse(Gate::forUser($medico)->allows('ver-datos-bancarios-medicos'));
    }

    public function test_admision_ingresa_pacientes_y_factura_pero_no_entra_al_almacen(): void
    {
        $this->seedProfiles();
        $admision = $this->userWith('admision');

        $this->assertRutas(
            $admision,
            ['/patients', '/facturas', '/cotizaciones', '/corte', '/proveedores', '/medicos', '/main'],
            ['/inventory', '/finances', '/reports', '/catalogs', '/perfiles'],
        );

        // «Edita: datos de médicos» → sí puede; pero los datos bancarios del médico no son suyos.
        $this->assertTrue(Gate::forUser($admision)->allows('gestionar-medicos'));
        $this->assertFalse(Gate::forUser($admision)->allows('ver-datos-bancarios-medicos'));
        // Ve proveedores (la matriz se los da) pero no captura una CLABE de proveedor.
        $this->assertTrue(Gate::forUser($admision)->allows('ver-proveedores'));
        $this->assertFalse(Gate::forUser($admision)->allows('gestionar-proveedores'));
    }

    public function test_almacen_maneja_inventarios_y_proveedores_pero_no_el_dinero(): void
    {
        $this->seedProfiles();
        $almacen = $this->userWith('almacen');

        $this->assertRutas(
            $almacen,
            ['/inventory', '/proveedores', '/main', '/interpretations', '/patients'],
            ['/corte', '/facturas', '/finances', '/reports', '/catalogs', '/medicos', '/perfiles'],
        );

        // «Generar y enviar orden de compra» y «recibir factura de proveedor» viven detrás de
        // estas dos capacidades: sin ellas el módulo se le abre en modo mirón.
        $this->assertTrue(Gate::forUser($almacen)->allows('gestionar-inventario'));
        $this->assertTrue(Gate::forUser($almacen)->allows('gestionar-proveedores'));
    }

    public function test_enfermeria_mira_a_los_medicos_pero_no_los_edita(): void
    {
        $this->seedProfiles();
        $enfermera = $this->userWith('enfermeria');

        $this->assertRutas(
            $enfermera,
            ['/main', '/interpretations', '/patients', '/medicos', '/bitacoras', '/reportes/terapias'],
            ['/inventory', '/proveedores', '/corte', '/facturas', '/finances', '/reports', '/catalogs'],
        );

        $this->assertTrue(Gate::forUser($enfermera)->allows('ver-medicos'));
        $this->assertFalse(Gate::forUser($enfermera)->allows('gestionar-medicos'));
        // Escribe la nota de su puesto; no firma interpretaciones.
        $this->assertTrue(Gate::forUser($enfermera)->allows('escribir-nota-clinica'));
        $this->assertFalse(Gate::forUser($enfermera)->allows('aprobar-interpretacion'));
    }

    public function test_la_enfermera_quirurgica_programa_cirugias_y_la_jefa_ademas_ve_inventarios(): void
    {
        $this->seedProfiles();
        $quirurgica = $this->userWith('enfermera-quirurgica');
        $jefa = $this->userWith('jefa-enfermeria');

        // «Edita: programación de cirugías» — la capacidad, no la pantalla (AgendaQX depende
        // del flag de quirófanos, que en el demo puede estar apagado).
        $this->assertTrue(ViewAccess::allowsCap($quirurgica, 'menu.agenda_qx', 'editar'));
        // Ve proveedores y convenios; el almacén no es suyo.
        $this->assertRutas($quirurgica, ['/proveedores', '/main', '/patients'], ['/inventory', '/corte', '/finances']);

        // La jefa: «lo anterior + inventarios» y «bitácoras de TODAS las áreas».
        $this->assertRutas($jefa, ['/inventory', '/proveedores', '/bitacoras'], ['/corte', '/finances', '/facturas', '/reports']);
        $this->assertTrue($jefa->seesAllLogAreas());
        $this->assertFalse($quirurgica->seesAllLogAreas());
        // Y sube documentos del expediente clínico, que la enfermera quirúrgica no.
        $this->assertTrue(ViewAccess::allowsCap($jefa, 'proc.archivos', 'crear'));
        $this->assertFalse(ViewAccess::allowsCap($quirurgica, 'proc.archivos', 'crear'));
    }

    public function test_un_perfil_nuevo_creado_desde_pantalla_funciona_sin_tocar_codigo(): void
    {
        $this->seedProfiles();
        $admin = $this->userWith('admin');

        // 1. Se crea desde la pantalla.
        $this->actingAs($admin)->post('/perfiles', [
            'name' => 'Coordinadora de quirófano',
            'description' => 'Puesto que la clínica inventó el martes.',
        ])->assertRedirect();

        $nuevo = AccessProfile::where('name', 'Coordinadora de quirófano')->firstOrFail();
        $this->assertFalse($nuevo->is_system);
        $this->assertFalse($nuevo->is_admin);
        // Nace sin poder nada: se decide qué abrir, no qué se olvidó cerrar.
        $this->assertSame(0, $nuevo->capabilities()->count());

        // 2. Se le marcan capacidades desde la pantalla.
        $this->actingAs($admin)->put("/perfiles/{$nuevo->id}/capacidades", [
            'capabilities' => [
                'menu.inventarios|ver' => true,
                'menu.inventarios|editar' => true,
                'menu.finanzas|ver' => false,
            ],
        ])->assertRedirect();

        // 3. Se le asigna una persona desde la pantalla.
        $persona = User::factory()->create(['role' => UserRole::DEPENDENCIA, 'active' => true]);
        $this->actingAs($admin)->put("/perfiles/usuarios/{$persona->id}", [
            'access_profile_id' => $nuevo->id,
        ])->assertRedirect();

        // 4. Y entra a lo que se le marcó, sin que nadie haya tocado el enum ni un gate.
        $persona = $persona->fresh();
        $this->assertSame($nuevo->id, $persona->access_profile_id);
        $this->assertRutas($persona, ['/inventory'], ['/finances', '/corte', '/proveedores', '/perfiles']);
        $this->assertTrue(Gate::forUser($persona)->allows('gestionar-inventario'));
    }

    public function test_al_desmarcar_una_capacidad_la_puerta_se_cierra(): void
    {
        $this->seedProfiles();
        $admin = $this->userWith('admin');
        $almacen = AccessProfile::where('slug', 'almacen')->firstOrFail();
        $usuario = $this->userWith('almacen');

        $this->actingAs($usuario)->get('/inventory')->assertStatus(200);

        $this->actingAs($admin)->put("/perfiles/{$almacen->id}/capacidades", [
            'capabilities' => ['menu.inventarios|ver' => false, 'menu.inventarios|editar' => false],
        ])->assertRedirect();

        $this->actingAs($usuario)->get('/inventory')->assertStatus(403);
    }

    public function test_la_pantalla_de_perfiles_es_solo_del_administrador(): void
    {
        $this->seedProfiles();

        foreach (['admision', 'almacen', 'enfermeria', 'jefa-enfermeria', 'medico'] as $slug) {
            $u = $this->userWith($slug);
            $this->actingAs($u)->get('/perfiles')->assertStatus(403);
            $this->actingAs($u)->post('/perfiles', ['name' => 'Mi propio perfil'])->assertStatus(403);
        }

        // Ni marcándose la capacidad a mano: `menu.perfiles` es admin_only en el registro.
        $jefa = $this->userWith('jefa-enfermeria');
        AccessProfile::where('slug', 'jefa-enfermeria')->firstOrFail()
            ->capabilities()->create(['view_key' => 'menu.perfiles', 'capability' => 'ver', 'enabled' => true]);
        ViewAccess::flush();
        $this->actingAs($jefa)->get('/perfiles')->assertStatus(403);
    }

    public function test_queda_un_administrador_funcional_tras_la_migracion(): void
    {
        // Usuarios "de antes", con el enum viejo y sin perfil.
        $viejoAdmin = User::factory()->create(['role' => UserRole::ADMIN, 'active' => true]);
        $recepcion = User::factory()->create(['role' => UserRole::RECEPCION, 'active' => true]);
        $medico = User::factory()->create(['role' => UserRole::MEDICO, 'active' => true]);
        $enfermera = User::factory()->create(['role' => UserRole::ENFERMERIA, 'active' => true]);
        $dependencia = User::factory()->create(['role' => UserRole::DEPENDENCIA, 'active' => true]);

        $this->seedProfiles();

        $this->assertSame('admin', $viejoAdmin->fresh()->accessProfile->slug);
        $this->assertSame('admision', $recepcion->fresh()->accessProfile->slug);
        $this->assertSame('medico', $medico->fresh()->accessProfile->slug);
        $this->assertSame('enfermeria', $enfermera->fresh()->accessProfile->slug);
        // Dependencia no tiene equivalente en el documento de la clínica: se queda en el
        // camino de compatibilidad por rol, y eso es honesto, no un olvido.
        $this->assertNull($dependencia->fresh()->access_profile_id);

        // El administrador migrado sigue entrando a todo.
        $this->assertRutas($viejoAdmin->fresh(), ['/perfiles', '/finances', '/catalogs'], []);
    }

    public function test_si_no_habia_ningun_admin_la_migracion_deja_uno(): void
    {
        // Escenario feo a propósito: nadie con rol ADMIN. Sin la salvaguarda, el sistema
        // quedaría sin quién entre a repartir permisos, y se recuperaría por base de datos.
        $primero = User::factory()->create(['role' => UserRole::RECEPCION, 'active' => true]);
        User::factory()->create(['role' => UserRole::MEDICO, 'active' => true]);

        $this->seedProfiles();

        $adminProfile = AccessProfile::where('is_admin', true)->firstOrFail();
        $this->assertTrue(
            User::where('access_profile_id', $adminProfile->id)->where('active', true)->exists(),
            'Tras la migración debe quedar al menos un administrador activo',
        );
        $this->assertSame($adminProfile->id, $primero->fresh()->access_profile_id);
    }

    public function test_no_se_puede_dejar_al_sistema_sin_administrador(): void
    {
        $this->seedProfiles();
        $admin = $this->userWith('admin');
        $adminProfile = $admin->accessProfile;

        // Es el único administrador activo: moverlo de perfil se rechaza.
        $this->actingAs($admin)->put("/perfiles/usuarios/{$admin->id}", [
            'access_profile_id' => AccessProfile::where('slug', 'medico')->first()->id,
        ])->assertRedirect();
        $this->assertSame($adminProfile->id, $admin->fresh()->access_profile_id);

        // Desactivar el perfil de administrador, tampoco.
        $this->actingAs($admin)->put("/perfiles/{$adminProfile->id}", [
            'name' => $adminProfile->name, 'description' => null, 'active' => false,
        ])->assertRedirect();
        $this->assertTrue($adminProfile->fresh()->active);

        // Con un segundo administrador, el primero ya se puede mover.
        $otro = $this->userWith('admin');
        $this->actingAs($admin)->put("/perfiles/usuarios/{$admin->id}", [
            'access_profile_id' => AccessProfile::where('slug', 'medico')->first()->id,
        ])->assertRedirect();
        $this->assertSame('medico', $admin->fresh()->accessProfile->slug);
        $this->assertTrue($otro->fresh()->accessProfile->is_admin);
    }

    public function test_los_perfiles_del_sistema_no_se_eliminan(): void
    {
        $this->seedProfiles();
        $admin = $this->userWith('admin');
        $medico = AccessProfile::where('slug', 'medico')->firstOrFail();

        $this->actingAs($admin)->delete("/perfiles/{$medico->id}")->assertRedirect();
        $this->assertDatabaseHas('access_profiles', ['id' => $medico->id]);

        // Uno creado por la clínica sí se borra… salvo que tenga gente adentro.
        $this->actingAs($admin)->post('/perfiles', ['name' => 'Temporal'])->assertRedirect();
        $temporal = AccessProfile::where('name', 'Temporal')->firstOrFail();
        $ocupante = User::factory()->create(['access_profile_id' => $temporal->id, 'role' => UserRole::DEPENDENCIA]);

        $this->actingAs($admin)->delete("/perfiles/{$temporal->id}")->assertRedirect();
        $this->assertDatabaseHas('access_profiles', ['id' => $temporal->id]);

        $ocupante->forceFill(['access_profile_id' => null])->save();
        $this->actingAs($admin)->delete("/perfiles/{$temporal->id}")->assertRedirect();
        $this->assertDatabaseMissing('access_profiles', ['id' => $temporal->id]);
    }

    public function test_un_perfil_desactivado_deja_a_su_gente_sin_permisos(): void
    {
        $this->seedProfiles();
        $usuario = $this->userWith('almacen');
        $this->actingAs($usuario)->get('/inventory')->assertStatus(200);

        AccessProfile::where('slug', 'almacen')->firstOrFail()->update(['active' => false]);

        // Fallo seguro: se queda fuera y llama al administrador, en vez de heredar permisos
        // de un rol viejo que nadie revisó.
        $this->actingAs($usuario)->get('/inventory')->assertStatus(403);
    }

    public function test_el_usuario_sin_perfil_sigue_resolviendose_por_su_rol(): void
    {
        $this->seedProfiles();

        // Camino de compatibilidad: mientras quede gente sin migrar, su rol sigue mandando.
        $legado = User::factory()->create(['role' => UserRole::ADMIN, 'active' => true, 'access_profile_id' => null]);
        $this->actingAs($legado)->get('/finances')->assertStatus(200);

        $recepcion = User::factory()->create(['role' => UserRole::RECEPCION, 'active' => true, 'access_profile_id' => null]);
        $this->actingAs($recepcion)->get('/reports')->assertStatus(403);
    }

    public function test_el_mapa_de_gates_cubre_todos_los_gates_definidos(): void
    {
        // Un gate que no esté en ProfileGates::MAP NIEGA para quien tiene perfil. Es el
        // sentido correcto del error, pero es un permiso que la clínica no podrá conceder
        // nunca desde la pantalla: se detecta aquí y no en soporte.
        $definidos = array_keys(Gate::abilities());
        $traducidos = ProfileGates::gates();

        $huerfanos = array_values(array_diff($definidos, $traducidos));
        $this->assertSame([], $huerfanos, 'Hay gates sin traducir a capacidades de perfil: ' . implode(', ', $huerfanos));

        // Y al revés: cada traducción apunta a una llave que existe de verdad.
        foreach (ProfileGates::MAP as $gate => [$key, $cap]) {
            $this->assertTrue(ViewRegistry::exists($key), "El gate {$gate} apunta a la vista inexistente {$key}");
            $this->assertContains($cap, ViewRegistry::capsFor($key), "La vista {$key} no soporta la capacidad {$cap}");
        }
    }

    public function test_la_pantalla_declara_los_props_que_el_servidor_manda(): void
    {
        // Lección cara del 2026-08-28: el backend puede responder perfecto mientras la
        // pantalla llama a funciones que no existen. Se lee el .vue.
        $vue = file_get_contents(resource_path('js/Pages/AccessProfiles.vue'));

        foreach (['profiles', 'viewGroups', 'users'] as $prop) {
            $this->assertStringContainsString("{$prop}:", $vue, "La pantalla no declara el prop {$prop}");
        }

        // Cada método usado en la plantilla tiene que existir en el script.
        foreach (['toggle', 'saveMatrix', 'createProfile', 'openEdit', 'saveProfile', 'destroyProfile', 'assign'] as $fn) {
            $this->assertStringContainsString("const {$fn} = ", $vue, "Falta la función {$fn} que la plantilla invoca");
        }

        // Y la entrada de menú entró en el mismo commit que la pantalla.
        $layout = file_get_contents(resource_path('js/Layouts/AppLayout.vue'));
        $this->assertStringContainsString("view: 'menu.perfiles'", $layout);
        $this->assertStringContainsString("path: '/perfiles'", $layout);
    }

    public function test_la_pantalla_de_perfiles_responde_con_su_matriz(): void
    {
        $this->seedProfiles();
        $admin = $this->userWith('admin');

        $this->actingAs($admin)->get('/perfiles')
            ->assertStatus(200)
            ->assertInertia(fn ($page) => $page
                ->component('AccessProfiles', false)
                ->has('profiles', 7)
                ->has('viewGroups')
                ->has('users'));
    }

    public function test_los_accesos_rapidos_del_login_estan_detras_de_una_bandera(): void
    {
        // el responsable del producto: «por el momento es quitarlos, luego usar los nuevos». Se apagan por
        // configuración, no se borran: siguen siendo la forma cómoda de comprobar la matriz.
        config(['app.login_quick_access' => false]);
        $this->get('/login')->assertStatus(200)
            ->assertInertia(fn ($page) => $page->where('settings.login_quick_access', false));

        config(['app.login_quick_access' => true]);
        $this->get('/login')->assertStatus(200)
            ->assertInertia(fn ($page) => $page->where('settings.login_quick_access', true));

        $login = file_get_contents(resource_path('js/Pages/Auth/Login.vue'));
        $this->assertStringContainsString('showQuickAccess', $login);
    }
}
