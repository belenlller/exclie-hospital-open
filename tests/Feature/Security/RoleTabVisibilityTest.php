<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\RoleViewSetting;
use App\Models\Setting;
use App\Models\User;
use App\Models\UserViewOverride;
use App\Support\ViewAccess;
use Database\Seeders\RoleTabTemplatesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Anti-saturación 2026-08-07 (decisión del responsable del producto tras una demostración):
 * las pestañas del folio de Procedimientos se activan/desactivan por rol/usuario
 * y SOLO el admin ve todo. Tres candados:
 *
 *  1. La MATRIZ sembrada (RoleTabTemplatesSeeder) deja a cada rol solo sus pestañas.
 *  2. La PRECEDENCIA del resolver (override usuario > plantilla rol > baseline,
 *     sensible no escala, flag global manda) — antes sin cobertura.
 *  3. El REFUERZO en backend: ocultar la pestaña también cierra sus endpoints
 *     (middleware `view:proc.*`; ocultar ya no es solo cosmético).
 */
class RoleTabVisibilityTest extends TestCase
{
    use RefreshDatabase;

    private static int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        // Setting memoiza la tabla por PROCESO (static): con RefreshDatabase la BD
        // se revierte pero el cache no — se limpia para que cada test parta de cero
        // (si no, la marca de versión del seeder "sobrevive" entre tests).
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setAccessible(true);
        $prop->setValue(null, null);
    }

    private function user(UserRole $role): User
    {
        // Directo (sin factory): `users` no tiene `email_verified_at` (ver PhiPrintRouteGatesTest).
        return User::forceCreate([
            'name' => 'Test '.$role->name,
            'email' => 'tab'.(++self::$seq).'@test.local',
            'password' => bcrypt('secret'),
            'role' => $role,
            'active' => true,
        ]);
    }

    private function seedTemplates(): void
    {
        Setting::set('expediente_qx_enabled', true); // flag global de las pestañas del expediente
        (new RoleTabTemplatesSeeder)->run();
    }

    // --- 1. La matriz sembrada -------------------------------------------------

    public function test_admin_ve_todas_las_pestanas_del_folio(): void
    {
        $this->seedTemplates();
        $views = ViewAccess::for($this->user(UserRole::ADMIN));

        foreach (['interpretacion', 'anestesia', 'enfermeria', 'kardex', 'materiales', 'histopatologia', 'dieta'] as $tab) {
            $this->assertTrue($views['proc.'.$tab], "Admin debe ver proc.{$tab} (solo admin ve todo).");
        }
    }

    public function test_medico_pierde_las_pestanas_operativas_pero_conserva_el_nucleo_clinico(): void
    {
        $this->seedTemplates();
        $views = ViewAccess::for($this->user(UserRole::MEDICO));

        foreach (['notasqx', 'evoluciones', 'recetas', 'laboratorios', 'egreso', 'ingreso'] as $tab) {
            $this->assertTrue($views['proc.'.$tab], "Médico debe conservar proc.{$tab}.");
        }
        foreach (['materiales', 'enfermeria', 'kardex', 'admision'] as $tab) {
            $this->assertFalse($views['proc.'.$tab], "Médico NO debe ver proc.{$tab} (matriz anti-saturación).");
        }

        // Decisión del responsable del producto 2026-08-13: el tratante tampoco ve lo que NO llena él —
        // interpretación/residente (herencia de radiología) ni anestesia, cirugía
        // segura y consentimientos, que capturan otros roles.
        foreach (['interpretacion', 'residente', 'anestesia', 'checklist', 'consentimientos'] as $tab) {
            $this->assertFalse($views['proc.'.$tab], "Médico NO debe ver proc.{$tab} (lo captura otro rol).");
        }
    }

    public function test_cirujano_conserva_el_nucleo_clinico_completo(): void
    {
        // El recorte del tratante NO debe arrastrar al cirujano: él sí entra a
        // cirugía segura y consulta la valoración anestésica antes de operar.
        $this->seedTemplates();
        $views = ViewAccess::for($this->user(UserRole::CIRUJANO));

        foreach (['anestesia', 'checklist', 'consentimientos', 'notasqx'] as $tab) {
            $this->assertTrue($views['proc.'.$tab], "Cirujano debe conservar proc.{$tab}.");
        }
    }

    public function test_enfermeria_y_anestesiologo_ven_solo_su_trabajo(): void
    {
        $this->seedTemplates();

        $enf = ViewAccess::for($this->user(UserRole::ENFERMERIA));
        $this->assertTrue($enf['proc.enfermeria'] && $enf['proc.kardex'] && $enf['proc.materiales']);
        $this->assertFalse($enf['proc.anestesia'], 'Enfermería no captura la hoja de anestesia.');
        $this->assertFalse($enf['proc.interpretacion']);

        $anest = ViewAccess::for($this->user(UserRole::ANESTESIOLOGO));
        $this->assertTrue($anest['proc.anestesia'] && $anest['proc.checklist'] && $anest['proc.preoperatoria']);
        $this->assertFalse($anest['proc.enfermeria']);
        $this->assertFalse($anest['proc.notasqx'], 'La nota quirúrgica es del cirujano, no del anestesiólogo.');
    }

    public function test_tecnico_y_capturista_quedan_en_su_subconjunto(): void
    {
        $this->seedTemplates();

        $tec = ViewAccess::for($this->user(UserRole::TECNICO));
        $this->assertTrue($tec['proc.laboratorios'] && $tec['proc.archivos']);
        $this->assertFalse($tec['proc.anestesia']);
        $this->assertFalse($tec['proc.interpretacion']);

        $cap = ViewAccess::for($this->user(UserRole::CAPTURISTA));
        $this->assertTrue($cap['proc.solicitud'] && $cap['proc.admision']);
        $this->assertFalse($cap['proc.notasqx']);
    }

    // --- 2. Precedencia del resolver -------------------------------------------

    public function test_override_de_usuario_gana_a_la_plantilla_del_rol(): void
    {
        $this->seedTemplates();
        $medico = $this->user(UserRole::MEDICO);

        // La plantilla apaga proc.kardex para médico; un override individual lo reactiva.
        UserViewOverride::create(['user_id' => $medico->id, 'view_key' => 'proc.kardex', 'capability' => 'ver', 'enabled' => true]);

        $this->assertTrue(ViewAccess::allows($medico, 'proc.kardex'), 'El override del usuario debe ganar a la plantilla del rol.');
    }

    public function test_vista_sensible_no_escala_por_override_ni_plantilla(): void
    {
        // menu.finanzas es sensible y el baseline (gate ver-finanzas) NO incluye al médico:
        // ni plantilla ni override pueden concederla por encima del rol.
        $medico = $this->user(UserRole::MEDICO);
        RoleViewSetting::create(['role' => UserRole::MEDICO->value, 'view_key' => 'menu.finanzas', 'capability' => 'ver', 'enabled' => true]);
        UserViewOverride::create(['user_id' => $medico->id, 'view_key' => 'menu.finanzas', 'capability' => 'ver', 'enabled' => true]);

        $this->assertFalse(ViewAccess::allows($medico, 'menu.finanzas'), 'Una vista sensible nunca escala por plantilla/override.');
    }

    public function test_el_flag_global_apagado_manda_sobre_todo_incluso_admin(): void
    {
        Setting::set('expediente_qx_enabled', false);

        $this->assertFalse(ViewAccess::allows($this->user(UserRole::ADMIN), 'proc.kardex'), 'Flag global apagado → nadie ve la vista, ni el admin.');
    }

    public function test_el_seeder_no_pisa_ajustes_posteriores_de_la_ui(): void
    {
        $this->seedTemplates();

        // El hospital reactiva proc.materiales para médico desde Configuración…
        RoleViewSetting::where(['role' => UserRole::MEDICO->value, 'view_key' => 'proc.materiales', 'capability' => 'ver'])
            ->update(['enabled' => true]);

        // …y un nuevo arranque (misma versión de matriz) NO lo revierte.
        (new RoleTabTemplatesSeeder)->run();
        $this->assertTrue(ViewAccess::allows($this->user(UserRole::MEDICO), 'proc.materiales'));
    }

    // --- 3. Refuerzo en backend: ocultar la pestaña cierra sus endpoints ---------

    public function test_endpoint_gateado_devuelve_404_para_rol_sin_la_pestana_y_pasa_con_ella(): void
    {
        $this->seedTemplates();
        Route::get('/_test-tab-enfermeria', fn () => response('ok'))
            ->middleware(['web', 'auth', 'view:proc.enfermeria']);
        Route::get('/_test-tab-any', fn () => response('ok'))
            ->middleware(['web', 'auth', 'view:proc.enfermeria,proc.anestesia']);

        // Médico: la plantilla le apaga enfermería → 404 aunque su gate de rol pasa.
        $this->actingAs($this->user(UserRole::MEDICO))->get('/_test-tab-enfermeria')->assertNotFound();
        // Enfermería sí la ve.
        $this->actingAs($this->user(UserRole::ENFERMERIA))->get('/_test-tab-enfermeria')->assertOk();
        // Variádico (cualquiera-de): anestesiólogo pasa por proc.anestesia…
        $this->actingAs($this->user(UserRole::ANESTESIOLOGO))->get('/_test-tab-any')->assertOk();
        // …y administrativo (no ve ninguna de las dos) recibe 404.
        $this->actingAs($this->user(UserRole::ADMINISTRATIVO))->get('/_test-tab-any')->assertNotFound();
    }

    // Candado estructural anti-regresión (mismo criterio que PhiPrintRouteGatesTest):
    // cada endpoint de pestaña lleva el `view:` de SU pestaña. Si alguien agrega una
    // ruta de pestaña sin su view: o la saca del grupo, aquí truena.
    private const TAB_ROUTES = [
        'interpretations.store'       => 'view:proc.interpretacion',
        'interpretations.resident-chat' => 'view:proc.residente',
        'procedures.anesthesia'       => 'view:proc.anestesia',
        'procedures.admission'        => 'view:proc.admision',
        'procedures.checklist'        => 'view:proc.checklist',
        'procedures.consents.store'   => 'view:proc.consentimientos',
        'procedures.nursing'          => 'view:proc.enfermeria',
        'procedures.materials'        => 'view:proc.materiales',
        'procedures.surgical-note'    => 'view:proc.notasqx',
        'procedures.clinical-note'    => 'view:proc.ingreso,proc.preoperatoria,proc.evoluciones,proc.egreso',
        'procedures.prescription'     => 'view:proc.recetas',
        'procedures.kardex.save'      => 'view:proc.kardex',
        'labs.store'                  => 'view:proc.laboratorios,menu.worklist',
        'labs.print'                  => 'view:proc.laboratorios,menu.worklist',
        'proc.files.index'            => 'view:proc.archivos,menu.worklist',
        'proc.photos.index'           => 'view:proc.fotografias',
        'proc.implants.store'         => 'view:proc.implantes',
        'proc.pathology.store'        => 'view:proc.histopatologia',
        'diets.orders.store'          => 'view:proc.dieta,menu.dietas',
        'proc.print.anestesia'        => 'view:proc.anestesia',
        'proc.print.kardex'           => 'view:proc.kardex',
        'proc.print.receta'           => 'view:proc.recetas',
        'proc.print.enfermeria'       => 'view:proc.enfermeria',
        'proc.print.notas-clinicas'   => 'view:proc.ingreso,proc.preoperatoria,proc.evoluciones,proc.egreso',
        'proc.print.insumos'          => 'view:proc.materiales',
    ];

    public function test_toda_ruta_de_pestana_lleva_el_view_de_su_pestana(): void
    {
        foreach (self::TAB_ROUTES as $routeName => $expected) {
            $route = Route::getRoutes()->getByName($routeName);
            $this->assertNotNull($route, "La ruta '{$routeName}' no está registrada.");
            $this->assertContains(
                $expected,
                $route->gatherMiddleware(),
                "La ruta '{$routeName}' debe llevar '{$expected}' (ocultar la pestaña debe también cerrar su endpoint)."
            );
        }
    }
}
