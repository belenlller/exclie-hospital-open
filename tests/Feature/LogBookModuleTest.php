<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\LogArea;
use App\Models\LogEntry;
use App\Models\Setting;
use App\Models\User;
use App\Models\UserViewOverride;
use App\Support\ViewRegistry;
use Database\Seeders\LogAreaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * BITÁCORAS POR ÁREA (especificación de la clínica, §3).
 *
 * Lo que este archivo amarra, en el orden en que se rompería:
 *
 *  1. EL CATÁLOGO ES DATO, NO CÓDIGO. La spec dice literalmente «(Pedir clasificación de
 *     bitácoras a enfermería y biomédica)»: la lista definitiva NO existe todavía. Si las
 *     áreas estuvieran quemadas en un enum, el día que la entreguen habría que tocar el repo
 *     y desplegar para capturar un nombre. Aquí se prueba que se agregan, renombran y
 *     confirman DESDE LA PANTALLA.
 *  2. LO PROVISIONAL SE VE. El seeder supone cinco áreas para que la pantalla no nazca
 *     vacía, y las marca. Sin esa bandera, en tres semanas una suposición del sistema pasa
 *     por dato del cliente. Y el seeder es idempotente POR LÍNEA: correrlo otra vez no pisa
 *     un renombre ni una confirmación de la unidad.
 *  3. EL ÁMBITO ES UN CANDADO DE SERVIDOR, NO UNA PESTAÑA OCULTA. «La jefa de enfermería
 *     puede subir las de TODAS las áreas; las demás enfermeras, las de su ámbito» (spec §2).
 *     Ocultar el botón se salta escribiendo la URL: lo que se prueba es el 403.
 *  4. Y que la jefa NO es un rol nuevo: es la misma ENFERMERIA con la capacidad
 *     `scope.bitacoras_todas` otorgada por persona — que es exactamente lo que la §2 de la
 *     spec recomienda para no meter seis puestos más en el enum de roles.
 *  5. Los adjuntos suben Y BAJAN. Un adjunto que se guarda y no se puede descargar es un
 *     archivo perdido con pasos extra.
 *  6. La pantalla declara lo que el backend le manda (lección cara de Inventarios: el
 *     servidor respondía perfecto y la pantalla estaba rota).
 */
class LogBookModuleTest extends TestCase
{
    use RefreshDatabase;

    private static int $seq = 0;

    private int $branchId;

    private LogArea $quirofano;

    private LogArea $almacen;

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

        $this->quirofano = LogArea::create(['name' => 'Quirófano', 'sort' => 10, 'active' => true, 'provisional' => true]);
        $this->almacen = LogArea::create(['name' => 'Almacén', 'sort' => 20, 'active' => true, 'provisional' => true]);
    }

    private function user(UserRole $role): User
    {
        // Directo (sin factory): `users` no tiene `email_verified_at`.
        return User::forceCreate([
            'name' => 'Test '.$role->name,
            'email' => 'bitacora'.(++self::$seq).'@test.local',
            'password' => bcrypt('secret'),
            'role' => $role,
            'branch_id' => $this->branchId,
            'active' => true,
        ]);
    }

    /** La JEFA de enfermería: mismo rol ENFERMERIA + la capacidad otorgada a la PERSONA. */
    private function jefaDeEnfermeria(): User
    {
        $jefa = $this->user(UserRole::ENFERMERIA);
        UserViewOverride::create([
            'user_id' => $jefa->id,
            'view_key' => 'scope.bitacoras_todas',
            'capability' => 'ver',
            'enabled' => true,
        ]);

        return $jefa;
    }

    private function payload(LogArea $area, array $extra = []): array
    {
        return array_merge([
            'log_area_id' => $area->id,
            'logged_at' => '2026-08-28T07:30',
            'shift' => 'Matutino',
            'title' => 'Recepción de turno',
            'content' => 'Sala 1 lista, sin novedades.',
        ], $extra);
    }

    // ── 1. El catálogo de áreas se edita desde la pantalla ───────────────────

    public function test_el_catalogo_de_areas_se_captura_y_se_corrige_sin_tocar_codigo(): void
    {
        $admin = $this->user(UserRole::ADMIN);

        // ALTA: el área que enfermería pida y que nadie previó.
        $this->actingAs($admin)->post('/bitacoras/areas', [
            'name' => 'CEYE',
            'description' => 'Central de equipos y esterilización.',
        ])->assertRedirect();

        $ceye = LogArea::where('name', 'CEYE')->first();
        $this->assertNotNull($ceye, 'No se pudo dar de alta un área nueva desde la pantalla.');
        // Un área capturada A MANO nace CONFIRMADA: la escribió alguien de la clínica.
        $this->assertFalse($ceye->provisional, 'Un área capturada a mano no es una suposición del sistema.');

        // EDICIÓN + CONFIRMACIÓN: quitar la marca «provisional» es el gesto con el que
        // enfermería/biomédica dan por buena un área que el sistema supuso.
        $this->actingAs($admin)->put("/bitacoras/areas/{$this->quirofano->id}", [
            'name' => 'Quirófano central',
            'description' => 'Bitácora de sala.',
            'active' => true,
            'provisional' => false,
        ])->assertRedirect();

        $this->quirofano->refresh();
        $this->assertSame('Quirófano central', $this->quirofano->name);
        $this->assertFalse($this->quirofano->provisional);

        // El nombre es ÚNICO: dos «CEYE» harían dos pestañas iguales y nadie sabría en cuál capturar.
        $this->actingAs($admin)->post('/bitacoras/areas', ['name' => 'CEYE'])
            ->assertSessionHasErrors('name');
    }

    public function test_un_area_con_bitacoras_se_retira_en_vez_de_borrarse(): void
    {
        $admin = $this->user(UserRole::ADMIN);
        $this->actingAs($admin)->post('/bitacoras', $this->payload($this->quirofano))->assertRedirect();

        $this->actingAs($admin)->delete("/bitacoras/areas/{$this->quirofano->id}")->assertRedirect();

        // Sigue existiendo (el histórico se conserva) pero ya no se ofrece para capturar.
        $this->quirofano->refresh();
        $this->assertNotNull($this->quirofano->retired_at, 'Un área con histórico NO debe borrarse.');
        $this->assertFalse($this->quirofano->active);
        $this->assertSame(1, LogEntry::where('log_area_id', $this->quirofano->id)->count());

        // La que no tiene nada sí se borra de verdad.
        $vacia = LogArea::create(['name' => 'Área de prueba', 'active' => true]);
        $this->actingAs($admin)->delete("/bitacoras/areas/{$vacia->id}")->assertRedirect();
        $this->assertNull(LogArea::find($vacia->id));
    }

    // ── 2. El seeder: provisional y idempotente por línea ────────────────────

    public function test_el_seeder_marca_las_areas_como_provisionales_y_es_idempotente(): void
    {
        // Base limpia: el setUp sembró dos a mano.
        LogArea::query()->delete();

        (new LogAreaSeeder)->run();
        $primera = LogArea::count();
        $this->assertGreaterThan(0, $primera);
        $this->assertSame(
            $primera,
            LogArea::where('provisional', true)->count(),
            'Todo lo que siembra el seeder es una SUPOSICIÓN y debe quedar marcado: la clasificación real la dan enfermería y biomédica.',
        );

        // La unidad renombra una y la confirma…
        $almacen = LogArea::where('name', 'Almacén')->firstOrFail();
        $almacen->update(['name' => 'Almacén general', 'provisional' => false]);

        // …y el seeder vuelve a correr (DatabaseSeeder lo llama sin condiciones).
        (new LogAreaSeeder)->run();

        // Idempotente POR LÍNEA: no duplica lo que existe y no pisa lo que la unidad tocó.
        // Ojo: el renombre libera el nombre original, así que «Almacén» vuelve a sembrarse;
        // lo que NO puede pasar es que el trabajo de la unidad se revierta.
        $almacen->refresh();
        $this->assertSame('Almacén general', $almacen->name, 'El seeder pisó un renombre de la unidad.');
        $this->assertFalse($almacen->provisional, 'El seeder revirtió una confirmación de enfermería.');
        $this->assertSame(1, LogArea::where('name', 'Quirófano')->count(), 'El seeder duplicó un área existente.');
    }

    // ── 3. Se registra y se lista POR ÁREA (la pestaña de la spec) ───────────

    public function test_una_bitacora_se_registra_y_se_lista_por_area(): void
    {
        $admin = $this->user(UserRole::ADMIN);

        $this->actingAs($admin)->post('/bitacoras', $this->payload($this->quirofano, [
            'title' => 'Falla de lámpara cielítica',
            'content' => 'Se reporta a biomédica a las 07:40.',
        ]))->assertRedirect();

        $this->actingAs($admin)->post('/bitacoras', $this->payload($this->almacen, [
            'title' => 'Faltante de gasas',
            'content' => 'Se levanta requisición.',
        ]))->assertRedirect();

        $entrada = LogEntry::where('log_area_id', $this->quirofano->id)->firstOrFail();
        // El responsable, si no se nombra, es quien captura: una bitácora sin responsable
        // no sirve en una revisión.
        $this->assertSame($admin->id, $entrada->responsible_user_id);
        $this->assertSame($admin->id, $entrada->created_by);

        // La pestaña del área muestra SOLO lo suyo…
        $this->actingAs($admin)->get('/bitacoras?area='.$this->quirofano->id)
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p
                // `false` = no verificar la existencia del archivo: el paquete busca en
                // `js/pages` (minúscula) y este repo usa `js/Pages`. Misma convención que
                // WorklistSurgeryMergeTest. Que el .vue exista y cuadre lo prueba el último caso.
                ->component('LogBook', false)
                ->where('filters.area', $this->quirofano->id)
                ->has('entries.data', 1)
                ->where('entries.data.0.title', 'Falla de lámpara cielítica')
                // La HORA viene formateada del SERVIDOR: el cliente no reinterpreta zonas.
                ->where('entries.data.0.time', '07:30')
                ->where('entries.data.0.date', '28/08/2026')
            );

        // …y «Todas» muestra las dos.
        $this->actingAs($admin)->get('/bitacoras')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p->has('entries.data', 2));
    }

    public function test_el_filtro_de_fechas_incluye_el_ultimo_dia_completo(): void
    {
        $admin = $this->user(UserRole::ADMIN);

        // `logged_at` es DATETIME: un `<=` contra la fecha pelada se come todo lo que
        // ocurrió después de las 00:00 del último día del rango.
        LogEntry::create([
            'log_area_id' => $this->quirofano->id, 'logged_at' => '2026-08-28 23:45:00',
            'content' => 'Cierre de sala', 'created_by' => $admin->id,
        ]);
        LogEntry::create([
            'log_area_id' => $this->quirofano->id, 'logged_at' => '2026-08-29 06:00:00',
            'content' => 'Fuera del rango', 'created_by' => $admin->id,
        ]);

        $this->actingAs($admin)->get('/bitacoras?from=2026-08-28&to=2026-08-28')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p
                ->has('entries.data', 1)
                ->where('entries.data.0.content', 'Cierre de sala')
            );
    }

    // ── 4. El ámbito: la jefa sube en todas, la enfermera solo en la suya ────

    public function test_la_jefa_de_enfermeria_sube_bitacoras_de_todas_las_areas(): void
    {
        $jefa = $this->jefaDeEnfermeria();

        // No tiene NINGUNA área asignada en `log_area_user`: la capacidad la cubre completa.
        $this->assertSame(0, $jefa->logAreas()->count());
        $this->assertTrue($jefa->seesAllLogAreas());

        foreach ([$this->quirofano, $this->almacen] as $area) {
            $this->actingAs($jefa)->post('/bitacoras', $this->payload($area))->assertRedirect();
        }

        $this->assertSame(2, LogEntry::count());

        // Y sigue siendo una ENFERMERIA: la jefatura NO estrenó un rol en el enum (spec §2).
        $this->assertSame(UserRole::ENFERMERIA, $jefa->fresh()->role);
    }

    public function test_una_enfermera_solo_sube_en_las_areas_de_su_ambito(): void
    {
        $enfermera = $this->user(UserRole::ENFERMERIA);
        $enfermera->logAreas()->sync([$this->quirofano->id]);

        $this->assertFalse($enfermera->seesAllLogAreas());

        // En SU área, sí.
        $this->actingAs($enfermera)->post('/bitacoras', $this->payload($this->quirofano))
            ->assertRedirect();

        // En la ajena, 403 — y el 403 lo da el SERVIDOR, no un botón escondido: aquí se está
        // llegando por POST directo, exactamente como quien escribe la URL.
        $this->actingAs($enfermera)->post('/bitacoras', $this->payload($this->almacen))
            ->assertForbidden();

        $this->assertSame(1, LogEntry::count());
        $this->assertSame(0, LogEntry::where('log_area_id', $this->almacen->id)->count());
    }

    public function test_sin_ambito_no_se_escribe_en_ninguna_area_pero_si_se_consulta(): void
    {
        $admin = $this->user(UserRole::ADMIN);
        $this->actingAs($admin)->post('/bitacoras', $this->payload($this->quirofano))->assertRedirect();

        // Enfermera recién dada de alta: ve la pantalla, no tiene ámbito.
        $nueva = $this->user(UserRole::ENFERMERIA);

        // LEER sí: una bitácora existe para que el turno siguiente se entere. La spec acota
        // quién SUBE, no quién consulta.
        $this->actingAs($nueva)->get('/bitacoras')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p
                ->has('entries.data', 1)
                ->where('writableAreaIds', [])
                ->where('seesAllAreas', false)
            );

        // ESCRIBIR no, en ninguna.
        $this->actingAs($nueva)->post('/bitacoras', $this->payload($this->quirofano))->assertForbidden();
        $this->actingAs($nueva)->post('/bitacoras', $this->payload($this->almacen))->assertForbidden();
    }

    public function test_mover_una_bitacora_exige_ambito_en_las_dos_areas(): void
    {
        $admin = $this->user(UserRole::ADMIN);
        $this->actingAs($admin)->post('/bitacoras', $this->payload($this->almacen))->assertRedirect();
        $entrada = LogEntry::firstOrFail();

        // Tiene quirófano en su ámbito, pero la bitácora vive en almacén: no puede sacarla
        // de ahí. Comprobar solo el área DESTINO dejaría un hueco por el que se saca
        // cualquier bitácora del área ajena.
        $enfermera = $this->user(UserRole::ENFERMERIA);
        $enfermera->logAreas()->sync([$this->quirofano->id]);

        $this->actingAs($enfermera)->put("/bitacoras/{$entrada->id}", $this->payload($this->quirofano, [
            'content' => 'Intento de mover a mi área',
        ]))->assertForbidden();

        $this->assertSame($this->almacen->id, $entrada->fresh()->log_area_id);
    }

    // ── 5. Adjuntos: suben y bajan ───────────────────────────────────────────

    public function test_los_adjuntos_suben_se_descargan_y_se_borran_con_su_bitacora(): void
    {
        Storage::fake(config('filesystems.uploads_disk', 'local'));
        $jefa = $this->jefaDeEnfermeria();

        $this->actingAs($jefa)->post('/bitacoras', $this->payload($this->quirofano, [
            'files' => [UploadedFile::fake()->create('orden-servicio.pdf', 40, 'application/pdf')],
        ]))->assertRedirect();

        $entrada = LogEntry::firstOrFail();
        $adjunto = $entrada->attachments()->firstOrFail();
        $this->assertSame('orden-servicio.pdf', $adjunto->original_name);
        Storage::disk(config('filesystems.uploads_disk', 'local'))->assertExists($adjunto->file_path);

        // Al disco PRIVADO, no a `public/`: una bitácora de recuperación trae nombres de
        // pacientes y `public/` no pregunta quién eres.
        $this->assertStringStartsWith('bitacoras/', $adjunto->file_path);

        // BAJA por el controlador. Un adjunto que sube y no se puede descargar es un
        // archivo perdido con pasos extra.
        $this->actingAs($jefa)->get("/bitacoras/adjuntos/{$adjunto->id}")
            ->assertOk()
            ->assertDownload('orden-servicio.pdf');

        // Se pueden agregar más después del alta.
        $this->actingAs($jefa)->post("/bitacoras/{$entrada->id}/adjuntos", [
            'files' => [UploadedFile::fake()->image('equipo.jpg')],
        ])->assertRedirect();
        $this->assertSame(2, $entrada->fresh()->attachments()->count());

        // BORRAR no es de enfermería: el gate `eliminar` es admin/administrativo en todo el
        // sistema, y una bitácora es justo lo que no debe poder desaparecer desde el turno.
        $this->actingAs($jefa)->delete("/bitacoras/{$entrada->id}")->assertForbidden();

        // Y al borrarla el admin, el ARCHIVO del disco se va con ella (si no, queda huérfano).
        $rutas = $entrada->fresh()->attachments->pluck('file_path')->all();
        $this->actingAs($this->user(UserRole::ADMIN))->delete("/bitacoras/{$entrada->id}")->assertRedirect();
        foreach ($rutas as $ruta) {
            Storage::disk(config('filesystems.uploads_disk', 'local'))->assertMissing($ruta);
        }
        $this->assertSame(0, DB::table('log_entry_attachments')->count());
    }

    public function test_una_enfermera_no_adjunta_en_un_area_ajena(): void
    {
        Storage::fake(config('filesystems.uploads_disk', 'local'));
        $admin = $this->user(UserRole::ADMIN);
        $this->actingAs($admin)->post('/bitacoras', $this->payload($this->almacen))->assertRedirect();
        $entrada = LogEntry::firstOrFail();

        $enfermera = $this->user(UserRole::ENFERMERIA);
        $enfermera->logAreas()->sync([$this->quirofano->id]);

        $this->actingAs($enfermera)->post("/bitacoras/{$entrada->id}/adjuntos", [
            'files' => [UploadedFile::fake()->create('ajeno.pdf', 10, 'application/pdf')],
        ])->assertForbidden();

        $this->assertSame(0, DB::table('log_entry_attachments')->count());
    }

    // ── 6. Ámbito administrable + puertas de la pantalla ─────────────────────

    public function test_el_ambito_de_un_area_se_administra_desde_la_pantalla(): void
    {
        $admin = $this->user(UserRole::ADMIN);
        $enfermera = $this->user(UserRole::ENFERMERIA);

        $this->actingAs($admin)->put("/bitacoras/areas/{$this->almacen->id}/ambito", [
            'user_ids' => [$enfermera->id],
        ])->assertRedirect();

        $this->assertTrue($enfermera->fresh()->canWriteLogArea($this->almacen));

        // Y se le quita mandando la lista vacía (no hay «endpoint de quitar»: es un sync).
        $this->actingAs($admin)->put("/bitacoras/areas/{$this->almacen->id}/ambito", ['user_ids' => []])
            ->assertRedirect();
        $this->assertFalse($enfermera->fresh()->canWriteLogArea($this->almacen));
    }

    public function test_quien_no_tiene_el_permiso_no_alcanza_la_pantalla(): void
    {
        // Recepción no lleva bitácoras: ni de enfermería, ni de biomédica, ni de almacén.
        $this->actingAs($this->user(UserRole::RECEPCION))->get('/bitacoras')->assertForbidden();

        // El MÉDICO sí la alcanza desde el 2026-08-29, y es un cambio deliberado: la decisión
        // del responsable del producto es que la firma final de la bitácora es de médico y jefa de enfermería,
        // y no se puede firmar lo que no se puede abrir. Entra a LEER y a FIRMAR — capturar
        // sigue exigiendo ámbito en el área, que no tiene.
        $medico = $this->user(UserRole::MEDICO);
        $this->actingAs($medico)->get('/bitacoras')->assertOk();
        $this->actingAs($medico)->post('/bitacoras', $this->payload($this->quirofano))->assertForbidden();

        // Y apagar la vista a una enfermera la deja fuera aunque el gate del rol la permita.
        $enfermera = $this->user(UserRole::ENFERMERIA);
        $this->actingAs($enfermera)->get('/bitacoras')->assertOk();

        UserViewOverride::create([
            'user_id' => $enfermera->id, 'view_key' => 'menu.bitacoras',
            'capability' => 'ver', 'enabled' => false,
        ]);
        $this->actingAs($enfermera)->get('/bitacoras')->assertNotFound();
    }

    public function test_el_modulo_esta_registrado_en_vistas_y_en_el_menu(): void
    {
        $llaves = ViewRegistry::keys();
        $this->assertContains('menu.bitacoras', $llaves);
        $this->assertContains('scope.bitacoras_todas', $llaves);

        // La capacidad de la jefa es de ALCANCE y solo-ver: no tiene sentido «crear» un scope.
        $this->assertSame(['ver'], ViewRegistry::capsFor('scope.bitacoras_todas'));

        // Y NO es `sensitive`: si lo fuera, el override no podría OTORGARLA (los sensibles
        // solo restringen) y la jefa, que es ENFERMERIA, jamás podría recibirla.
        $def = ViewRegistry::byKey()['scope.bitacoras_todas'];
        $this->assertArrayNotHasKey('sensitive', $def);

        // La pantalla entra al menú EN EL MISMO commit: una pantalla sin puerta no se usa.
        $layout = file_get_contents(resource_path('js/Layouts/AppLayout.vue'));
        $this->assertStringContainsString("view: 'menu.bitacoras'", $layout);
        $this->assertStringContainsString("path: '/bitacoras'", $layout);
    }

    // ── 7. La pantalla y el backend no se separan ────────────────────────────
    //
    // Lección cara de Inventarios (26-ago): el backend respondía perfecto mientras la
    // pantalla llamaba a funciones inexistentes y no declaraba los props que el servidor le
    // mandaba. Ninguna prueba de backend puede ver eso. Este caso LEE el .vue.

    public function test_la_pantalla_declara_los_props_y_define_lo_que_su_plantilla_usa(): void
    {
        $path = resource_path('js/Pages/LogBook.vue');
        $this->assertFileExists($path);
        $vue = file_get_contents($path);

        $corte = strpos($vue, '<template>');
        $this->assertNotFalse($corte, 'LogBook.vue perdió su bloque <template>.');
        $script = substr($vue, 0, $corte);
        $template = substr($vue, $corte);

        // 1. Todo lo que sirve LogBookController::index tiene que estar DECLARADO como prop,
        //    o Vue lo ignora y la plantilla lee `undefined`.
        foreach (['areas', 'entries', 'filters', 'writableAreaIds', 'seesAllAreas', 'staff', 'caps', 'canManageAreas', 'esJefatura', 'puedeFirmarMedico', 'notice'] as $prop) {
            $this->assertMatchesRegularExpression(
                '/^\s{2}'.$prop.':\s*\{/m',
                $script,
                "LogBook.vue no declara el prop `{$prop}`: llega del backend y se tira.",
            );
        }

        // 2. Cada helper que la plantilla invoca tiene que estar DEFINIDO. Un nombre suelto
        //    revienta el render completo de la pantalla.
        foreach ([
            'elegirArea', 'consultar', 'limpiar', 'abrirNueva', 'abrirEdicion', 'guardar',
            'eliminar', 'onFiles', 'subirAdjuntos', 'borrarAdjunto', 'puedeEscribir',
            'abrirAreas', 'nuevaArea', 'editarArea', 'guardarArea', 'eliminarArea',
            'abrirAmbito', 'alternarAmbito', 'guardarAmbito',
        ] as $helper) {
            $this->assertStringContainsString($helper, $template, "La plantilla dejó de usar `{$helper}`.");
            $this->assertMatchesRegularExpression(
                '/^const '.$helper.'\s*=/m',
                $script,
                "LogBook.vue llama a `{$helper}` en la plantilla y no lo define en el script.",
            );
        }

        // 3. Los computed que la plantilla lee como valores.
        foreach (['activeAreas', 'areasCapturables', 'areaActual', 'puedeCrear', 'puedeEditar', 'puedeEliminar'] as $computed) {
            $this->assertStringContainsString($computed, $template, "La plantilla dejó de usar `{$computed}`.");
            $this->assertMatchesRegularExpression('/^const '.$computed.'\s*=/m', $script);
        }

        // 4. La promesa de la spec: UNA PESTAÑA POR ÁREA, pintada desde el catálogo. Si esto
        //    se convirtiera en una lista fija en el .vue, volveríamos a necesitar un deploy
        //    para capturar un área — que es justo lo que este módulo existe para evitar.
        $this->assertStringContainsString('v-for="a in activeAreas"', $template);

        // 5. Los adjuntos viajan como multipart: sin `forceFormData` Inertia manda JSON y
        //    los archivos se pierden en silencio.
        $this->assertStringContainsString('forceFormData: true', $script);
    }
}
