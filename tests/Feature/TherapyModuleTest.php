<?php

namespace Tests\Feature;

use App\Domain\Reports\ReportFilters;
use App\Domain\Reports\TherapyWeeklyService;
use App\Enums\UserRole;
use App\Models\Patient;
use App\Models\Setting;
use App\Models\Study;
use App\Models\TherapySession;
use App\Models\TherapyType;
use App\Models\User;
use App\Support\ViewAccess;
use App\Support\ViewRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * TERAPIAS DE REHABILITACIÓN (especificación de la clínica, §3) — decisiones de producto del 2026-08-28.
 *
 * Lo que este archivo amarra, en el orden en que se rompería:
 *
 *  1. La sesión se liga a la paciente DEL EXPEDIENTE, no a la que mande el cliente. La
 *     rehabilitación es post-quirúrgica: es la misma paciente de la clínica y no hay padrón
 *     paralelo. Un `patient_id` aceptado del request permitiría colgar la sesión de otra.
 *  2. Vive DENTRO del tab de Procedimientos: registrada en `ViewRegistry` y realmente
 *     cableada en `Interpretations.vue` (pestaña + plantilla + métodos). Una pestaña que el
 *     backend sirve y el .vue no declara es la lección cara de Inventarios: el servidor
 *     responde perfecto y la pantalla está rota.
 *  3. El reporte semanal cuenta ASISTENCIAS (no citas) por tipo, y respeta el rango en LOS
 *     DOS extremos — incluido el último día completo, que es donde muere un `whereBetween`
 *     sobre un DATETIME.
 *  4. Lo ven admin, médico y enfermería; los demás no. Y quien entra por esa puerta NO
 *     alcanza los otros diez reportes escribiendo `?tipo=`.
 *  5. El export CSV tiene SU rama (la tercera pata del tipo nuevo): sin ella caería al
 *     layout de facturas, que es el defecto que la familia ya cometió dos veces.
 */
class TherapyModuleTest extends TestCase
{
    use RefreshDatabase;

    private static int $seq = 0;

    private int $branchId;

    private int $otherBranchId;

    private int $payerId;

    private TherapyType $linfatico;

    private TherapyType $presoterapia;

    protected function setUp(): void
    {
        parent::setUp();

        // `Setting` memoiza la tabla por PROCESO (propiedad static): con RefreshDatabase la
        // BD se revierte pero el cache no, y ViewAccess partiría de flags de otro caso.
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setAccessible(true);
        $prop->setValue(null, null);

        $this->branchId = DB::table('branches')->insertGetId([
            'name' => 'Unidad Centro', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->otherBranchId = DB::table('branches')->insertGetId([
            'name' => 'Otra Unidad', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->payerId = DB::table('payers')->insertGetId([
            'name' => 'Particular', 'active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->linfatico = TherapyType::create(['name' => 'Drenaje linfático manual', 'default_minutes' => 60]);
        $this->presoterapia = TherapyType::create(['name' => 'Presoterapia', 'default_minutes' => 30]);
    }

    private function user(UserRole $role, ?int $branchId = null): User
    {
        // Directo (sin factory): `users` no tiene `email_verified_at`.
        return User::forceCreate([
            'name' => 'Test '.$role->name,
            'email' => 'terapia'.(++self::$seq).'@test.local',
            'password' => bcrypt('secret'),
            'role' => $role,
            'branch_id' => $branchId ?? $this->branchId,
            'active' => true,
        ]);
    }

    private function patient(string $nombre): Patient
    {
        return Patient::forceCreate([
            'first_name' => $nombre,
            'paternal_last_name' => 'Ruiz',
            'maternal_last_name' => 'Lara',
            'gender' => 'Femenino',
            'birth_date' => '1990-04-12',
            'municipality' => 'Chihuahua',
            'phone_primary' => '6141112233',
        ]);
    }

    private function study(?Patient $patient = null, ?int $branchId = null): Study
    {
        $patient ??= $this->patient('Ana');

        return Study::forceCreate([
            'patient_id' => $patient->id,
            'branch_id' => $branchId ?? $this->branchId,
            'payer_id' => $this->payerId,
            'study_date' => '2026-08-24 09:00:00',
            'status' => 1,
        ]);
    }

    // --- 1. La sesión se liga a la paciente del expediente -------------------------

    public function test_la_sesion_se_liga_a_la_paciente_del_expediente(): void
    {
        $paciente = $this->patient('Marcela');
        $study = $this->study($paciente);
        // Una paciente AJENA, la que un cliente malicioso (o un formulario viejo) mandaría.
        $ajena = $this->patient('Ajena');

        $this->actingAs($this->user(UserRole::ADMIN))
            ->post("/studies/{$study->id}/therapies", [
                'therapy_type_id' => $this->linfatico->id,
                'scheduled_at' => '2026-08-25 10:00',
                'notes' => 'Primera sesión, buena tolerancia.',
                'attended' => true,
                // Se manda a propósito: el controlador NO debe mirarlo.
                'patient_id' => $ajena->id,
            ])
            ->assertRedirect();

        $session = TherapySession::first();
        $this->assertNotNull($session, 'La sesión de terapia no se guardó.');
        $this->assertSame(
            $paciente->id,
            $session->patient_id,
            'La sesión se colgó de la paciente que mandó el cliente en vez de la del expediente: '
            .'eso es justo el padrón paralelo que se decidió NO construir.'
        );
        $this->assertSame($study->id, $session->study_id);
        $this->assertNotNull($session->attended_at, 'Se marcó «ya se dio» y no quedó la asistencia.');
        // Autonumeración: el consultorio dice «sesión 1», no teclea el consecutivo.
        $this->assertSame(1, $session->session_number);
    }

    public function test_la_sesion_se_autonumera_y_la_asistencia_se_puede_quitar(): void
    {
        $study = $this->study();
        $admin = $this->user(UserRole::ADMIN);

        foreach (['2026-08-25 10:00', '2026-08-27 10:00'] as $cuando) {
            $this->actingAs($admin)->post("/studies/{$study->id}/therapies", [
                'therapy_type_id' => $this->linfatico->id,
                'scheduled_at' => $cuando,
                // Citada, todavía no asistida.
                'attended' => false,
            ])->assertRedirect();
        }

        $this->assertSame([1, 2], TherapySession::orderBy('id')->pluck('session_number')->all());

        $segunda = TherapySession::orderBy('id')->skip(1)->first();
        $this->assertNull($segunda->attended_at, 'Una sesión citada no puede nacer asistida.');

        // Marcar → asistió. Volver a llamar con false → se retira (fue un error de captura).
        $this->actingAs($admin)->post("/therapy-sessions/{$segunda->id}/attend", ['attended' => true])->assertRedirect();
        $this->assertNotNull($segunda->fresh()->attended_at);

        $this->actingAs($admin)->post("/therapy-sessions/{$segunda->id}/attend", ['attended' => false])->assertRedirect();
        $this->assertNull($segunda->fresh()->attended_at);
    }

    public function test_el_medico_ve_y_registra_terapias_de_su_procedimiento(): void
    {
        // Decisión 2 del responsable del producto: «el médico ve ese procedimiento». No se le inventa un gate.
        $medico = $this->user(UserRole::MEDICO);
        $study = $this->study();
        // StudyPolicy: un médico sin «ver todos» solo alcanza los suyos.
        $study->update(['radiologist_id' => $medico->id]);

        $this->actingAs($medico)
            ->getJson("/studies/{$study->id}/therapies")
            ->assertOk()
            ->assertJsonPath('types.0.name', 'Drenaje linfático manual');

        $this->actingAs($medico)->post("/studies/{$study->id}/therapies", [
            'therapy_type_id' => $this->presoterapia->id,
            'scheduled_at' => '2026-08-26 11:30',
        ])->assertRedirect();

        $this->assertSame(1, TherapySession::count());
    }

    public function test_un_medico_de_otra_unidad_no_alcanza_las_terapias_del_expediente(): void
    {
        // IDOR a nivel de objeto: el gate de rol dice «entra a Procedimientos», la Policy
        // dice «este procedimiento no es tuyo».
        $ajeno = $this->user(UserRole::MEDICO, $this->otherBranchId);
        $study = $this->study();

        $this->actingAs($ajeno)->getJson("/studies/{$study->id}/therapies")->assertForbidden();
    }

    // --- 2. Vive DENTRO del tab de Procedimientos ---------------------------------

    public function test_la_pestana_esta_en_el_registro_de_vistas(): void
    {
        $this->assertContains('proc.terapias', ViewRegistry::keys());

        $def = ViewRegistry::byKey()['proc.terapias'];
        $this->assertSame('Procedimientos', $def['group'], 'Terapias debe vivir en el grupo Procedimientos, no en uno propio.');
        $this->assertSame(
            'ver-interpretaciones',
            $def['gate'],
            'La pestaña comparte el gate de la estación: el MÉDICO la ve como parte de su vista clínica normal.'
        );
    }

    /**
     * Lee `Interpretations.vue`. Una pestaña servida por el backend que el .vue no declara
     * deja la pantalla rota mientras el servidor responde perfecto (lección de Inventarios).
     */
    public function test_la_pestana_de_terapias_esta_cableada_en_la_estacion_medica(): void
    {
        $path = resource_path('js/Pages/Interpretations.vue');
        $this->assertFileExists($path);
        $vue = file_get_contents($path);

        // La pestaña está en la lista que el filtro por permisos recorre. Sin esto,
        // `visibleTabs` nunca la devuelve y la pestaña no se pinta aunque el permiso exista.
        preg_match('/const ALL_PROC_TABS = \[(.*?)\];/s', $vue, $m);
        $this->assertNotEmpty($m, 'La constante ALL_PROC_TABS desapareció de Interpretations.vue.');
        $this->assertStringContainsString("'terapias'", $m[1], 'ALL_PROC_TABS no incluye «terapias».');

        $this->assertStringContainsString('<TabsTrigger v-if="isTab(\'terapias\')" value="terapias">', $vue);
        $this->assertStringContainsString('<TabsContent value="terapias">', $vue);

        // Todo lo que la plantilla invoca tiene que existir en el script, o la pestaña
        // revienta al primer clic (4 funciones inexistentes fue el defecto de Inventarios).
        foreach ([
            'therapySessions', 'therapyTypes', 'therapyForm', 'therapySaving',
            'addTherapySession', 'toggleTherapyAttendance', 'deleteTherapySession', 'loadTherapies',
        ] as $simbolo) {
            $this->assertMatchesRegularExpression(
                '/const '.$simbolo.'\s*=/',
                $vue,
                "La pestaña Terapias usa `{$simbolo}` pero no está definido en el script de Interpretations.vue."
            );
        }

        // El impreso de la sesión se pide sobre la MISMA ruta del menú, con `?session=`.
        $this->assertStringContainsString('openPrint(`terapias?session=${s.id}`)', $vue);
    }

    public function test_el_impreso_de_terapias_sale_con_el_membrete_de_la_casa(): void
    {
        $study = $this->study();
        TherapySession::create([
            'study_id' => $study->id, 'patient_id' => $study->patient_id,
            'therapy_type_id' => $this->linfatico->id, 'session_number' => 1,
            'scheduled_at' => '2026-08-25 10:00:00', 'attended_at' => '2026-08-25 10:05:00',
            'notes' => 'Buena tolerancia al drenaje.',
        ]);

        $this->actingAs($this->user(UserRole::ADMIN))
            ->get("/studies/{$study->id}/print/terapias")
            ->assertOk()
            ->assertSee('Hoja de Sesiones de Terapia de Rehabilitación')
            ->assertSee('Drenaje linfático manual')
            ->assertSee('Buena tolerancia al drenaje.');

        // La ruta lleva la guardia de SU pestaña (el impreso es PHI).
        $route = Route::getRoutes()->getByName('proc.print.terapias');
        $this->assertNotNull($route);
        $this->assertContains('view:proc.terapias', $route->gatherMiddleware());
    }

    public function test_el_impreso_sale_en_blanco_cuando_todavia_no_hay_sesiones(): void
    {
        // En el consultorio se imprime la hoja vacía para llenarla a mano: un impreso que
        // revienta sin captura es un impreso inútil.
        $study = $this->study();

        $this->actingAs($this->user(UserRole::ADMIN))
            ->get("/studies/{$study->id}/print/terapias")
            ->assertOk()
            ->assertSee('Hoja de Sesiones de Terapia de Rehabilitación');
    }

    // --- 3. El reporte semanal ----------------------------------------------------

    /** Siembra sesiones: [fecha-hora, tipo, asistió, paciente]. */
    private function sembrarSesiones(): void
    {
        $ana = $this->patient('Ana');
        $bea = $this->patient('Bea');
        $studyAna = $this->study($ana);
        $studyBea = $this->study($bea);

        $filas = [
            // Semana del 24 al 30 de agosto de 2026 (lunes a domingo).
            [$studyAna, '2026-08-25 10:00:00', $this->linfatico, true],
            [$studyAna, '2026-08-27 10:00:00', $this->linfatico, true],
            [$studyBea, '2026-08-27 12:00:00', $this->presoterapia, true],
            // Citada y NO asistió: no cuenta como asistencia.
            [$studyBea, '2026-08-28 12:00:00', $this->presoterapia, false],
            // Última hora del último día del rango: es donde muere un `whereBetween`.
            [$studyAna, '2026-08-30 19:45:00', $this->linfatico, true],
            // FUERA del rango (semana siguiente): no debe contarse.
            [$studyBea, '2026-08-31 09:00:00', $this->linfatico, true],
        ];

        $n = 0;
        foreach ($filas as [$study, $cuando, $tipo, $asistio]) {
            TherapySession::create([
                'study_id' => $study->id,
                'patient_id' => $study->patient_id,
                'therapy_type_id' => $tipo->id,
                'session_number' => ++$n,
                'scheduled_at' => $cuando,
                'attended_at' => $asistio ? $cuando : null,
            ]);
        }
    }

    private function filtros(string $desde, string $hasta, ?int $branchId = null): ReportFilters
    {
        return new ReportFilters(startDate: $desde, endDate: $hasta, branchId: $branchId);
    }

    public function test_el_reporte_cuenta_asistencias_por_tipo_y_respeta_el_rango(): void
    {
        $this->sembrarSesiones();

        $report = app(TherapyWeeklyService::class)->build($this->filtros('2026-08-24', '2026-08-30'));

        // 5 citadas dentro del rango (la del 31 queda fuera), 4 asistencias.
        $this->assertSame(5, $report['totals']['sessions'], 'El rango dejó entrar o salir sesiones que no debía.');
        $this->assertSame(4, $report['totals']['attended']);
        $this->assertSame(1, $report['totals']['missed']);
        // «Cuántas PACIENTES asistieron»: distintas, no sesiones. Ana (3) + Bea (1) = 2.
        $this->assertSame(2, $report['totals']['patients']);

        $porTipo = collect($report['byType'])->keyBy('name');
        $this->assertSame(3, $porTipo['Drenaje linfático manual']['attended']);
        $this->assertSame(1, $porTipo['Drenaje linfático manual']['patients']);
        // Presoterapia: 2 citadas, 1 asistió, 1 faltó.
        $this->assertSame(2, $porTipo['Presoterapia']['sessions']);
        $this->assertSame(1, $porTipo['Presoterapia']['attended']);
        $this->assertSame(1, $porTipo['Presoterapia']['missed']);
    }

    public function test_el_ultimo_dia_del_rango_entra_completo(): void
    {
        $this->sembrarSesiones();

        $report = app(TherapyWeeklyService::class)->build($this->filtros('2026-08-30', '2026-08-30'));

        // La sesión de las 19:45 del 30 tiene que aparecer: `whereDate` en AMBOS extremos.
        // Con `whereBetween('scheduled_at', ['2026-08-30', '2026-08-30'])` saldría cero.
        $this->assertSame(1, $report['totals']['sessions'], 'Se perdió la sesión de la tarde del último día del rango.');
        $this->assertSame('19:45', $report['rows'][0]['time'], 'La hora debe venir formateada del SERVIDOR.');
    }

    public function test_la_semana_agrupa_de_lunes_a_domingo_y_trae_su_agenda(): void
    {
        $this->sembrarSesiones();

        $report = app(TherapyWeeklyService::class)->build($this->filtros('2026-08-01', '2026-09-30'));

        $semanas = collect($report['byWeek'])->keyBy('period');
        // Lunes 24 → domingo 30: las cinco de esa semana.
        $this->assertArrayHasKey('2026-08-24', $semanas->all());
        $this->assertSame('2026-08-30', $semanas['2026-08-24']['week_end']);
        $this->assertSame(5, $semanas['2026-08-24']['sessions']);
        $this->assertSame(4, $semanas['2026-08-24']['attended']);
        // El lunes 31 ya es OTRA semana, no la cola de la anterior.
        $this->assertArrayHasKey('2026-08-31', $semanas->all());
        $this->assertSame(1, $semanas['2026-08-31']['sessions']);

        // La agenda va cronológica ascendente (se lee hacia adelante).
        $fechas = array_column($report['agenda'], 'date');
        $ordenadas = $fechas;
        sort($ordenadas);
        $this->assertSame($ordenadas, $fechas, 'La agenda debe ir en orden cronológico.');
        $this->assertStringContainsString('de agosto de 2026', $report['agenda'][0]['label']);
    }

    public function test_el_reporte_respeta_el_scoping_por_unidad(): void
    {
        $ajena = $this->patient('Foránea');
        $studyAjeno = $this->study($ajena, $this->otherBranchId);
        TherapySession::create([
            'study_id' => $studyAjeno->id, 'patient_id' => $ajena->id,
            'therapy_type_id' => $this->linfatico->id, 'session_number' => 1,
            'scheduled_at' => '2026-08-25 10:00:00', 'attended_at' => '2026-08-25 10:00:00',
        ]);
        $this->sembrarSesiones();

        $solaUnidad = app(TherapyWeeklyService::class)
            ->build($this->filtros('2026-08-24', '2026-08-30', $this->branchId));

        $this->assertSame(4, $solaUnidad['totals']['attended'], 'La sesión de otra unidad se coló al reporte.');
    }

    // --- 4. Quién lo ve -----------------------------------------------------------

    public function test_admin_medico_y_enfermeria_ven_el_reporte_semanal(): void
    {
        // Decisión 5 del responsable del producto, literal: «el reporte semanal lo ven admin, médico y enfermeras».
        foreach ([UserRole::ADMIN, UserRole::MEDICO, UserRole::DOCTOR_EXTERNO, UserRole::ENFERMERIA] as $role) {
            $this->actingAs($this->user($role))
                ->get('/reportes/terapias')
                ->assertOk();
        }
    }

    public function test_los_demas_roles_no_alcanzan_el_reporte_semanal(): void
    {
        // Y NADIE más: en un gate de acceso lo caro es abrir de más, no de menos.
        foreach ([UserRole::RECEPCION, UserRole::TECNICO, UserRole::DEPENDENCIA,
            UserRole::ANESTESIOLOGO, UserRole::CIRUJANO, UserRole::CAPTURISTA] as $role) {
            $this->actingAs($this->user($role))
                ->get('/reportes/terapias')
                ->assertForbidden();
        }
    }

    public function test_la_puerta_de_terapias_no_destapa_los_otros_reportes(): void
    {
        $medico = $this->user(UserRole::MEDICO);

        // El tipo NO se toma del request en esta puerta.
        $this->actingAs($medico)
            ->get('/reportes/terapias?tipo=sabana')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('tipo', 'terapias')
                ->where('allowedTypes', ['terapias'])
                ->where('basePath', '/reportes/terapias'));

        // Y el módulo completo le sigue estando cerrado: ahí vive el dinero de la casa.
        $this->actingAs($medico)->get('/reports')->assertForbidden();
        $this->actingAs($medico)->get('/reports/export?tipo=sabana')->assertForbidden();
    }

    // --- 5. El export CSV tiene SU rama ------------------------------------------

    public function test_el_csv_de_terapias_usa_su_propio_layout(): void
    {
        $this->sembrarSesiones();
        // Desde la revisión 2026-11-25 el médico de planta ve en este reporte las sesiones de
        // SUS procedimientos (StudyPolicy::constrain), no las de toda la unidad: aquí es el
        // médico asignado de las dos pacientes.
        $medico = $this->user(UserRole::MEDICO);
        Study::query()->update(['radiologist_id' => $medico->id]);

        $response = $this->actingAs($medico)
            ->get('/reportes/terapias/export?start_date=2026-08-24&end_date=2026-08-30');

        $response->assertOk();
        $this->assertStringContainsString('text/csv', $response->headers->get('Content-Type'));

        $csv = $response->streamedContent();
        $this->assertStringContainsString('REPORTE SEMANAL DE TERAPIAS DE REHABILITACIÓN', $csv);
        $this->assertStringContainsString('POR SEMANA (más reciente primero)', $csv);
        $this->assertStringContainsString('QUÉ TERAPIA SE DIO', $csv);
        $this->assertStringContainsString('AGENDA DEL PERIODO', $csv);
        $this->assertStringContainsString('Drenaje linfático manual', $csv);

        // El agujero que se repitió dos veces en la familia: caer al layout de FACTURAS.
        $this->assertStringNotContainsString('Serie-Folio', $csv);
        $this->assertStringNotContainsString('Cliente receptor', $csv);
    }

    // --- 6. El catálogo es editable, no un enum ----------------------------------

    public function test_el_catalogo_de_tipos_de_terapia_se_edita_desde_catalogos(): void
    {
        $admin = $this->user(UserRole::ADMIN);

        $this->actingAs($admin)->post('/catalogs/therapy-types', [
            'name' => 'Radiofrecuencia corporal',
            'description' => 'Tensado cutáneo posquirúrgico.',
            'default_minutes' => 45,
            'active' => true,
        ])->assertRedirect();

        $nuevo = TherapyType::where('name', 'Radiofrecuencia corporal')->first();
        $this->assertNotNull($nuevo);
        $this->assertTrue($nuevo->active);

        // La pantalla de Catálogos sirve la lista y el .vue la declara como prop.
        $this->actingAs($admin)->get('/catalogs')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('therapyTypes', 3));

        $catalogs = file_get_contents(resource_path('js/Pages/Catalogs.vue'));
        $this->assertMatchesRegularExpression(
            '/^\s{4}therapyTypes:/m',
            $catalogs,
            'Catalogs.vue recibe `therapyTypes` del backend pero no lo declara como prop: se tira en silencio.'
        );
        $this->assertStringContainsString('value="therapy_types"', $catalogs, 'Falta la pestaña de Terapias en Catálogos.');
    }

    public function test_un_tipo_con_sesiones_historicas_se_da_de_baja_en_vez_de_borrarse(): void
    {
        // El expediente de la paciente tiene que seguir diciendo qué terapia recibió.
        $study = $this->study();
        TherapySession::create([
            'study_id' => $study->id, 'patient_id' => $study->patient_id,
            'therapy_type_id' => $this->linfatico->id, 'session_number' => 1,
            'scheduled_at' => '2026-08-25 10:00:00',
        ]);

        $this->actingAs($this->user(UserRole::ADMIN))
            ->delete("/catalogs/therapy-types/{$this->linfatico->id}")
            ->assertRedirect();

        $vivo = TherapyType::find($this->linfatico->id);
        $this->assertNotNull($vivo, 'El tipo con sesiones históricas no debe desaparecer.');
        $this->assertNotNull($vivo->retired_at);
        $this->assertFalse($vivo->active);
        // Y deja de ofrecerse en capturas nuevas.
        $this->assertFalse(TherapyType::active()->where('id', $this->linfatico->id)->exists());
    }

    // --- 7. Menú: la pantalla nueva entra con su entrada ---------------------------

    public function test_el_reporte_semanal_tiene_su_entrada_de_menu(): void
    {
        $this->assertContains('menu.reporte_terapias', ViewRegistry::keys());

        $layout = file_get_contents(resource_path('js/Layouts/AppLayout.vue'));
        $this->assertStringContainsString("view: 'menu.reporte_terapias'", $layout,
            'La pantalla nueva no tiene entrada en el menú lateral.');
        $this->assertStringContainsString("path: '/reportes/terapias'", $layout);

        // Y la enfermera realmente la ve resuelta (no solo declarada).
        $this->assertTrue(ViewAccess::allows($this->user(UserRole::ENFERMERIA), 'menu.reporte_terapias'));
        $this->assertFalse(ViewAccess::allows($this->user(UserRole::RECEPCION), 'menu.reporte_terapias'));
    }
}
