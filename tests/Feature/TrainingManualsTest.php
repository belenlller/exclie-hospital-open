<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AccessProfile;
use App\Models\AccessProfileCapability;
use App\Models\User;
use App\Support\Manuals\Manual;
use App\Support\Manuals\ManualLibrary;
use App\Support\ViewAccess;
use App\Support\ViewRegistry;
use Database\Seeders\AccessProfileSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ZONA «ENTRENAMIENTO» — la casa del manual dentro del sistema.
 *
 * Lo que este archivo amarra, en el orden en que dolería que se rompiera:
 *
 *  1. CADA QUIEN VE SU MANUAL Y NO EL AJENO. Los cuadernillos son POR PERFIL (plan §5.1). Que
 *     la pantalla no los pinte no vale nada: lo que vale es qué contesta la URL. Por eso el
 *     manual ajeno se pide a pelo y tiene que responder 403.
 *  2. LA HOJITA DEL CHECADOR LA VE TODO EL MUNDO. Decisión expresa del responsable del producto (plan §5.3),
 *     incluido el médico, «porque es bueno para saber los movimientos de la clínica». Es la
 *     única excepción a la regla de arriba y por eso se prueba con TODOS los perfiles, no con
 *     uno de muestra — si mañana alguien la mete bajo `menu.entrenamiento` «por orden», el
 *     médico se queda sin saber cómo checa, y esta prueba lo detiene.
 *  3. LA ENTRADA DE MENÚ EXISTE Y RESPETA LA CAPACIDAD. Regla de la casa: pantalla y entrada
 *     de menú en el mismo commit. Y una capacidad que no apaga nada no es una capacidad.
 *  4. EL CONTENIDO DEL REPO ES VÁLIDO. Los manuales se versionan en `resources/manuales/`
 *     (plan §4) precisamente para que un manual roto se vea al correr la suite y no cuando un
 *     usuario abre la pantalla. Aquí se valida la estructura de TODOS, no solo la del ejemplo.
 *  5. LA PANTALLA DECLARA LO QUE SU PLANTILLA USA. Lección cara del 28-ago: el backend puede
 *     responder perfecto mientras el .vue llama a funciones que no existen. Se lee el archivo.
 */
class TrainingManualsTest extends TestCase
{
    use RefreshDatabase;

    /** Los siete perfiles de la clínica, ya sembrados. */
    private function seedProfiles(): void
    {
        $this->seed(AccessProfileSeeder::class);
        ViewAccess::flush();
        ManualLibrary::flush();
    }

    private function userWith(string $slug): User
    {
        $profile = AccessProfile::where('slug', $slug)->firstOrFail();

        return User::factory()->create([
            'access_profile_id' => $profile->id,
            // Rol que no abre nada: si algo pasa, es por el perfil y no por el enum viejo.
            'role' => UserRole::DEPENDENCIA,
            'active' => true,
        ]);
    }

    /** Slugs de los perfiles NO administradores sembrados. */
    private function perfilesNoAdmin(): array
    {
        return array_keys(array_filter(
            AccessProfileSeeder::MATRIX,
            fn ($def) => empty($def['is_admin']),
        ));
    }

    /**
     * Juego de manuales «de laboratorio»: una copia de los del repo con un PDF generado y una
     * captura declarada en el primer capítulo de Admisión. El repositorio publica el TEXTO de los
     * manuales sin capturas ni PDF (son fotos del sistema de una instalación); cada instalación
     * genera los suyos con `generar-manual.py`. Así se prueban la descarga y el permiso de las
     * capturas sin depender de archivos que el repo no trae.
     */
    private function usarManualesDeLaboratorio(): string
    {
        $dir = sys_get_temp_dir().'/manuales_lab_'.bin2hex(random_bytes(6));
        foreach (glob(resource_path('manuales').'/*/manual.json') as $archivo) {
            $slug = basename(dirname($archivo));
            @mkdir("{$dir}/{$slug}/capturas", 0755, true);
            $datos = json_decode((string) file_get_contents($archivo), true);
            if ($slug === 'admision') {
                $datos['capitulos'][0]['captura'] = '07-lista-trabajo.png';
                // PNG de 1×1 (ficticio).
                file_put_contents("{$dir}/{$slug}/capturas/07-lista-trabajo.png", base64_decode(
                    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='
                ));
            }
            file_put_contents("{$dir}/{$slug}/manual.json", json_encode($datos, JSON_UNESCAPED_UNICODE));
            file_put_contents("{$dir}/{$slug}/MANUAL-{$slug}.pdf", "%PDF-1.4\n%manual de laboratorio\n%%EOF\n");
        }
        config(['manuales.path' => $dir]);
        ManualLibrary::flush();
        $this->beforeApplicationDestroyed(fn () => (new \Illuminate\Filesystem\Filesystem)->deleteDirectory($dir));

        return $dir;
    }

    // ── 4. El contenido del repo ─────────────────────────────────────────────────────────

    public function test_los_manuales_del_repo_tienen_estructura_valida(): void
    {
        $manuales = ManualLibrary::all();

        // El recorrido con capturas (01-sep-2026) sustituyó el andamio por el contenido real:
        // los siete puestos sembrados tienen su cuadernillo, más los tres transversales.
        foreach (array_keys(AccessProfileSeeder::MATRIX) as $puesto) {
            $this->assertArrayHasKey($puesto, $manuales, "Falta el cuadernillo del puesto «{$puesto}»");
        }
        $this->assertArrayHasKey('checador-kiosco', $manuales, 'Falta la hojita transversal del checador');
        $this->assertArrayHasKey('primeros-pasos', $manuales, 'Falta la hojita de primeros pasos');
        $this->assertArrayHasKey('catalogos', $manuales, 'Falta el cuadernillo de catálogos');

        foreach ($manuales as $slug => $m) {
            $this->assertSame($slug, $m->slug);
            $this->assertNotSame('', $m->titulo, "El manual {$slug} no tiene título");
            $this->assertNotSame('', $m->version, "El manual {$slug} no dice de qué fecha es su contenido");
            $this->assertNotEmpty($m->capitulos, "El manual {$slug} no tiene capítulos");

            // Un manual por perfil sin perfiles no lo vería nadie más que el administrador:
            // sería un manual escrito para nadie.
            if (! $m->esTransversal()) {
                $this->assertNotEmpty($m->perfiles, "El manual {$slug} es por perfil y no dice de qué perfiles");
            }

            // Cada captura declarada tiene que existir en disco y ser de un tipo servible;
            // si no, la pantalla muestra una imagen rota y nadie se entera hasta producción.
            foreach ($m->capturasDeclaradas() as $archivo) {
                $this->assertNotNull(
                    $m->capturaPath($archivo),
                    "El manual {$slug} declara la captura {$archivo} y no está en capturas/",
                );
                $this->assertNotNull(
                    Manual::mimeDe($archivo),
                    "La captura {$archivo} de {$slug} tiene una extensión que el servidor no sabe servir",
                );
            }
        }
    }

    public function test_ningun_manual_publicado_sigue_marcado_como_ejemplo(): void
    {
        // Mientras el recorrido no existía, los manuales sembrados llevaban `ejemplo: true` y la
        // pantalla los rotulaba como tales, para que nadie los diera por buenos. Ya se hizo el
        // recorrido: si algo sigue marcado, es andamio que se está entregando al cliente.
        foreach (ManualLibrary::all() as $slug => $m) {
            $this->assertFalse(
                (bool) $m->ejemplo,
                "El manual {$slug} sigue marcado como EJEMPLO: o se completa o se retira",
            );
        }
    }

    public function test_todo_capitulo_ensena_pasos_y_cierra_con_si_algo_sale_mal(): void
    {
        // Las dos exigencias del plan del 29-ago que hacen útil un manual para quien tiene poco
        // nivel de informática: pasos concretos (§0.4) y el cierre «si algo sale mal» (§0.8).
        foreach (ManualLibrary::all() as $slug => $m) {
            foreach ($m->toArray()['capitulos'] as $i => $cap) {
                $donde = "{$slug} · capítulo ".($i + 1)." («{$cap['titulo']}»)";

                $this->assertNotEmpty($cap['pasos'], "{$donde} no dice qué hacer, paso por paso");
                // Las capturas no viajan en el repositorio (son fotos del sistema de una
                // instalación): cada instalación las agrega con el recorrido de su manual.
                $this->assertNotEmpty(
                    $cap['si_algo_sale_mal'],
                    "{$donde} no cierra con «si algo sale mal» (plan §0.8)",
                );

                foreach ($cap['si_algo_sale_mal'] as $caso) {
                    $this->assertArrayHasKey('problema', $caso);
                    $this->assertArrayHasKey('solucion', $caso);
                    $this->assertNotSame('', trim($caso['solucion']), "{$donde}: un problema sin solución");
                }
            }
        }
    }

    public function test_cada_cuadernillo_de_puesto_dice_su_lugar_en_el_flujo(): void
    {
        // Decisión 1 del responsable del producto: el manual por rol tiene que explicar DE QUIÉN RECIBE y A QUIÉN
        // ENTREGA. Es lo que evita el «entro y no hay nada que hacer» sin saber por qué.
        foreach (array_keys(AccessProfileSeeder::MATRIX) as $puesto) {
            $m = ManualLibrary::find($puesto);
            $this->assertNotNull($m, "Falta el cuadernillo de «{$puesto}»");

            $flujo = $m->toArray()['flujo'] ?? [];
            $this->assertNotEmpty($flujo['recibe_de'] ?? '', "El cuadernillo de «{$puesto}» no dice de quién recibe");
            $this->assertNotEmpty($flujo['entrega_a'] ?? '', "El cuadernillo de «{$puesto}» no dice a quién entrega");
        }
    }

    // ── 3. Entrada de menú y capacidad ───────────────────────────────────────────────────

    public function test_la_vista_esta_registrada_y_es_de_solo_lectura(): void
    {
        $this->assertContains('menu.entrenamiento', ViewRegistry::keys());

        // El manual se lee y se descarga; no se captura desde la pantalla.
        $this->assertSame(['ver'], ViewRegistry::capsFor('menu.entrenamiento'));

        // NO es sensible: un perfil nuevo tiene que poder recibirla (lo sensible solo
        // restringe), y no hay PHI en un manual.
        $this->assertArrayNotHasKey('sensitive', ViewRegistry::byKey()['menu.entrenamiento']);
    }

    public function test_la_entrada_del_menu_solo_aparece_para_quien_tiene_la_capacidad(): void
    {
        $this->seedProfiles();

        $admision = $this->userWith('admision');
        $this->assertTrue(ViewAccess::allows($admision, 'menu.entrenamiento'));
        $this->actingAs($admision)->get('/entrenamiento')->assertStatus(200);

        // Se le quita la capacidad desde el perfil, como lo haría el administrador.
        AccessProfileCapability::where('access_profile_id', $admision->access_profile_id)
            ->where('view_key', 'menu.entrenamiento')->delete();
        ViewAccess::flush();

        $sinZona = $admision->fresh();
        $this->assertFalse(ViewAccess::allows($sinZona, 'menu.entrenamiento'));
        // 404 y no 403: el middleware `view:` no anuncia lo que la persona no ve.
        $this->actingAs($sinZona)->get('/entrenamiento')->assertStatus(404);
        $this->actingAs($sinZona)->get('/entrenamiento/buscar?q=paciente')->assertStatus(404);
    }

    public function test_todos_los_perfiles_sembrados_reciben_la_zona_de_entrenamiento(): void
    {
        $this->seedProfiles();

        foreach (array_keys(AccessProfileSeeder::MATRIX) as $slug) {
            $this->assertTrue(
                ViewAccess::allows($this->userWith($slug), 'menu.entrenamiento'),
                "El perfil {$slug} se quedó sin acceso a su propio manual",
            );
        }
    }

    public function test_el_seeder_repone_entrenamiento_a_un_perfil_ya_ajustado_sin_pisarle_lo_demas(): void
    {
        // Los perfiles de este árbol se sembraron ANTES de que existiera la zona. El respaldo
        // del seeder es lo único que evita que se queden sin manual para siempre.
        $this->seedProfiles();

        $almacen = AccessProfile::where('slug', 'almacen')->firstOrFail();
        $almacen->capabilities()->where('view_key', 'menu.entrenamiento')->delete();
        $almacen->capabilities()->where('view_key', 'menu.inventarios')->delete();
        $almacen->update(['name' => 'Compras y almacén']);

        $this->seed(AccessProfileSeeder::class);
        ViewAccess::flush();

        // Entrenamiento vuelve (excepción consciente y documentada en el seeder)…
        $this->assertSame(1, $almacen->capabilities()->where('view_key', 'menu.entrenamiento')->count());
        // …y lo que la clínica ajustó de verdad sigue como lo dejó.
        $this->assertSame(0, $almacen->capabilities()->where('view_key', 'menu.inventarios')->count());
        $this->assertSame('Compras y almacén', $almacen->fresh()->name);
        $this->assertSame(7, AccessProfile::count());
    }

    // ── 1. Cada perfil ve lo suyo ────────────────────────────────────────────────────────

    public function test_cada_perfil_ve_sus_manuales_y_ninguno_ajeno(): void
    {
        $this->seedProfiles();

        foreach ($this->perfilesNoAdmin() as $slug) {
            $user = $this->userWith($slug);

            foreach (ManualLibrary::visibleFor($user) as $m) {
                $this->assertTrue(
                    $m->esTransversal() || in_array($slug, $m->perfiles, true),
                    "El perfil {$slug} alcanza el manual ajeno {$m->slug}",
                );
            }
        }

        // Y el caso concreto que hoy existe en el repo: el manual de Admisión.
        $admision = $this->userWith('admision');
        $medico = $this->userWith('medico');

        $this->assertContains('admision', array_map(
            fn (Manual $m) => $m->slug, ManualLibrary::visibleFor($admision),
        ));
        $this->assertNotContains('admision', array_map(
            fn (Manual $m) => $m->slug, ManualLibrary::visibleFor($medico),
        ));

        $this->actingAs($admision)->get('/entrenamiento/admision')->assertStatus(200);
        $this->actingAs($medico)->get('/entrenamiento/admision')->assertStatus(403);
        $this->actingAs($medico)->get('/entrenamiento/admision/pdf')->assertStatus(403);
        // Ni siquiera la captura: es material de un puesto que no es el suyo.
        $this->actingAs($medico)
            ->get('/entrenamiento/admision/captura/07-lista-trabajo.jpg')
            ->assertStatus(403);
    }

    public function test_el_administrador_ve_todos_los_manuales(): void
    {
        $this->seedProfiles();
        $admin = $this->userWith('admin');

        $todos = array_keys(ManualLibrary::all());
        $suyos = array_map(fn (Manual $m) => $m->slug, ManualLibrary::visibleFor($admin));

        sort($todos);
        sort($suyos);
        $this->assertSame($todos, $suyos, 'El administrador debe ver la lista completa');

        $this->actingAs($admin)->get('/entrenamiento')
            ->assertStatus(200)
            ->assertInertia(fn ($page) => $page
                ->component('Training', false)
                ->has('manuals', count($todos))
                ->where('isAdmin', true)
                ->has('profileName'));
    }

    // ── 2. La hojita del checador ────────────────────────────────────────────────────────

    public function test_la_hojita_del_checador_la_ve_cualquier_usuario_autenticado(): void
    {
        $this->seedProfiles();
        $this->usarManualesDeLaboratorio();

        foreach (array_keys(AccessProfileSeeder::MATRIX) as $slug) {
            $user = $this->userWith($slug);
            $this->actingAs($user)->get('/entrenamiento/checador-kiosco')->assertStatus(200);
            $this->actingAs($user)->get('/entrenamiento/checador-kiosco/pdf')->assertStatus(200);
        }

        // Incluso quien NO tiene la zona: la hojita no cuelga de `menu.entrenamiento`. Si
        // colgara, quitarle «Entrenamiento» a un perfil le quitaría el «cómo checo».
        $medico = $this->userWith('medico');
        AccessProfileCapability::where('access_profile_id', $medico->access_profile_id)
            ->where('view_key', 'menu.entrenamiento')->delete();
        ViewAccess::flush();

        $sinZona = $medico->fresh();
        $this->assertFalse(ViewAccess::allows($sinZona, 'menu.entrenamiento'));
        $this->actingAs($sinZona)->get('/entrenamiento/checador-kiosco')->assertStatus(200);
    }

    public function test_sin_sesion_no_se_alcanza_ni_la_hojita_transversal(): void
    {
        // «Todos» significa todo el personal, no todo internet. El invitado sale al acceso
        // (que en este árbol es la raíz, no `/login`: ver la ruta con nombre `login`).
        $this->get('/entrenamiento/checador-kiosco')->assertRedirect(route('login'));
        $this->get('/entrenamiento/checador-kiosco/pdf')->assertRedirect(route('login'));
        $this->get('/entrenamiento')->assertRedirect(route('login'));
    }

    // ── PDF ──────────────────────────────────────────────────────────────────────────────

    public function test_el_pdf_del_manual_se_descarga(): void
    {
        $this->seedProfiles();
        $this->usarManualesDeLaboratorio();
        $admision = $this->userWith('admision');

        $res = $this->actingAs($admision)->get('/entrenamiento/admision/pdf');

        $res->assertStatus(200);
        $res->assertHeader('content-type', 'application/pdf');
        $this->assertStringContainsString(
            'MANUAL-admision.pdf',
            (string) $res->headers->get('content-disposition'),
        );

        // Y es un PDF de verdad, no un HTML con el encabezado cambiado.
        $this->assertStringStartsWith('%PDF', substr($res->streamedContent(), 0, 4));
    }

    public function test_el_pdf_sale_del_mismo_repo_que_la_version_web(): void
    {
        // Las dos formas del manual (plan §0.2) son un solo contenido con dos salidas: el
        // PDF se genera del mismo `manual.json` que pinta la pantalla. Si el PDF viviera en
        // otro lado, se desincronizarían y la regla «el manual se actualiza con cada cambio»
        // dejaría de ser comprobable en el diff.
        // El generador vive junto a los manuales del repo…
        $gen = resource_path('manuales/generar-manual.py');

        // …y el PDF que genera queda en la carpeta del propio manual, al lado de su manual.json.
        $this->usarManualesDeLaboratorio();
        $m = ManualLibrary::find('admision');
        $this->assertTrue($m->pdfExists());
        $this->assertStringStartsWith(ManualLibrary::basePath(), $m->pdfPath());
        $this->assertSame(dirname($m->pdfPath()).'/manual.json', ManualLibrary::basePath().'/admision/manual.json');

        // El generador es el método de la casa, reusado y no reinventado.
        $this->assertFileExists($gen);
        $py = (string) file_get_contents($gen);
        $this->assertStringContainsString('--print-to-pdf', $py, 'El PDF debe salir de Chrome headless');
        $this->assertStringContainsString('manual.json', $py, 'El generador debe leer el mismo manual.json');
    }

    // ── Capturas ─────────────────────────────────────────────────────────────────────────

    public function test_las_capturas_se_sirven_con_permiso_y_solo_las_declaradas(): void
    {
        $this->seedProfiles();
        $this->usarManualesDeLaboratorio();
        $admision = $this->userWith('admision');

        $this->actingAs($admision)
            ->get('/entrenamiento/admision/captura/07-lista-trabajo.png')
            ->assertStatus(200)
            ->assertHeader('content-type', 'image/png');

        // Un archivo que existe en el repo pero NO está declarado en manual.json no se
        // entrega: la resolución es lista blanca, no concatenación de rutas.
        $this->actingAs($admision)
            ->get('/entrenamiento/admision/captura/manual.json')
            ->assertStatus(404);

        // Y la travesía de directorios ni siquiera llega al controlador: la ruta no acepta
        // esos caracteres. Se comprueba también contra el objeto, por si la ruta cambiara.
        $m = ManualLibrary::find('admision');
        $this->assertNull($m->capturaPath('../manual.json'));
        $this->assertNull($m->capturaPath('../../../.env'));
        $this->assertNull($m->capturaPath(''));
    }

    // ── Buscador ─────────────────────────────────────────────────────────────────────────

    public function test_el_buscador_encuentra_el_texto_y_dice_en_que_capitulo_esta(): void
    {
        $this->seedProfiles();
        $admision = $this->userWith('admision');

        $res = $this->actingAs($admision)->getJson('/entrenamiento/buscar?q=duplicados');

        $res->assertStatus(200);
        $datos = $res->json();
        $this->assertGreaterThan(0, $datos['total'], 'El buscador no encontró una palabra que sí está');

        $hit = collect($datos['results'])->firstWhere('manual_slug', 'admision');
        $this->assertNotNull($hit, 'No encontró la palabra en el manual de Admisión');

        // Lo que hace útil al buscador para quien tiene poco nivel de informática: decir EN
        // QUÉ CAPÍTULO está, no solo en qué manual.
        $this->assertSame(1, $hit['capitulo_numero']);
        $this->assertSame('Dar de alta a un paciente', $hit['capitulo_titulo']);
        $this->assertStringContainsString('#cap-01', $hit['url']);
        $this->assertNotSame('', $hit['fragmento']);
    }

    public function test_el_buscador_encuentra_frases_de_varias_palabras(): void
    {
        // Defecto encontrado usando el buscador ya desplegado (01-sep-2026): «puntos» daba 5
        // resultados y «cobrar puntos» daba CERO, porque buscaba la frase literal. Quien tiene
        // poco nivel de informática escribe lo que necesita hacer, no una palabra suelta.
        $this->seedProfiles();
        $admision = $this->userWith('admision');

        $unaPalabra = $this->actingAs($admision)->getJson('/entrenamiento/buscar?q=puntos')->json('total');
        $this->assertGreaterThan(0, $unaPalabra);

        $dosPalabras = $this->actingAs($admision)
            ->getJson('/entrenamiento/buscar?q=cobrar puntos')->json('results');
        $this->assertNotEmpty($dosPalabras, 'Dos palabras que sí están, cada una, no devolvieron nada');

        // Es Y, no O. Se comprueba por contención: todo capítulo que devuelve «cobrar puntos»
        // tiene que estar también entre los que devuelve «puntos» a secas. Con O aparecerían
        // capítulos que sólo hablan de cobrar, y una lista larga es tan inútil como la vacía.
        $soloPuntos = $this->actingAs($admision)
            ->getJson('/entrenamiento/buscar?q=puntos')->json('results');
        $clave = fn (array $r) => $r['manual_slug'] . '#' . $r['capitulo_id'];
        $universo = array_map($clave, $soloPuntos);

        foreach ($dosPalabras as $r) {
            $this->assertContains(
                $clave($r),
                $universo,
                'Un capítulo que no contiene «puntos» se coló: el buscador está usando O en vez de Y',
            );
        }
        $this->assertLessThanOrEqual(
            $unaPalabra,
            count($dosPalabras),
            'Añadir una palabra debe ACOTAR la búsqueda, no ampliarla',
        );

        // Y una palabra que no está en ningún lado descarta el resultado completo.
        $imposible = $this->actingAs($admision)
            ->getJson('/entrenamiento/buscar?q=cobrar rinoceronte')->json('total');
        $this->assertSame(0, $imposible);
    }

    public function test_el_buscador_ignora_acentos_y_mayusculas(): void
    {
        $this->seedProfiles();
        $admision = $this->userWith('admision');

        // «Catálogos» está con acento en el manual; quien busca escribe «CATALOGOS».
        // La URL va CODIFICADA, como la manda un navegador: en PHP 8.5 el
        // Request::create() de Symfony destroza los bytes no ASCII crudos
        // («CATÁLOGOS» llegaba como «CAT\xC3_LOGOS») y la prueba fallaba por el arnés.
        $conAcento = $this->actingAs($admision)->getJson('/entrenamiento/buscar?q='.rawurlencode('CATÁLOGOS'))->json('total');
        $sinAcento = $this->actingAs($admision)->getJson('/entrenamiento/buscar?q=CATALOGOS')->json('total');

        $this->assertGreaterThan(0, $sinAcento);
        $this->assertSame($conAcento, $sinAcento);

        // Una sola letra no busca: devolvería el manual entero y no ayudaría a nadie.
        $this->assertSame(0, $this->actingAs($admision)->getJson('/entrenamiento/buscar?q=a')->json('total'));
    }

    public function test_el_buscador_no_asoma_manuales_ajenos(): void
    {
        $this->seedProfiles();
        $medico = $this->userWith('medico');

        // «Servicio» aparece en el manual de Admisión, que el médico no puede abrir.
        $resultados = $this->actingAs($medico)->getJson('/entrenamiento/buscar?q=servicio')->json('results');

        foreach ($resultados as $r) {
            $this->assertNotSame(
                'admision', $r['manual_slug'],
                'El buscador delató el contenido de un manual que esta persona no puede abrir',
            );
        }

        // Lo transversal sí lo encuentra: es suyo.
        $suyos = $this->actingAs($medico)->getJson('/entrenamiento/buscar?q=checar')->json('results');
        $this->assertNotEmpty($suyos);
        $this->assertSame('checador-kiosco', $suyos[0]['manual_slug']);
    }

    // ── Usuarios sin perfil (camino de rol legado) ───────────────────────────────────────

    public function test_quien_todavia_no_tiene_perfil_alcanza_el_manual_de_su_rol(): void
    {
        // Nadie debe quedarse sin manual por un detalle de implementación que no le consta.
        $recepcion = User::factory()->create([
            'access_profile_id' => null, 'role' => UserRole::RECEPCION, 'active' => true,
        ]);

        $this->assertSame('admision', ManualLibrary::profileSlugFor($recepcion));
        $this->actingAs($recepcion)->get('/entrenamiento/admision')->assertStatus(200);

        $medico = User::factory()->create([
            'access_profile_id' => null, 'role' => UserRole::MEDICO, 'active' => true,
        ]);
        $this->assertSame('medico', ManualLibrary::profileSlugFor($medico));
        $this->actingAs($medico)->get('/entrenamiento/admision')->assertStatus(403);
        $this->actingAs($medico)->get('/entrenamiento/checador-kiosco')->assertStatus(200);
    }

    public function test_un_manual_inexistente_da_404(): void
    {
        $this->seedProfiles();
        $this->actingAs($this->userWith('admin'))->get('/entrenamiento/no-existe')->assertStatus(404);
    }

    // ── 5. Las pantallas ─────────────────────────────────────────────────────────────────

    public function test_las_pantallas_declaran_los_props_y_las_funciones_que_sus_plantillas_usan(): void
    {
        // Lección cara: el backend responde perfecto mientras la pantalla está rota porque la
        // plantilla llama a algo que el script no declara. Ninguna prueba HTTP ve eso.
        $index = file_get_contents(resource_path('js/Pages/Training.vue'));
        $this->assertNotFalse($index, 'Falta resources/js/Pages/Training.vue');

        foreach (['manuals', 'profileName', 'isAdmin', 'searchUrl'] as $prop) {
            $this->assertStringContainsString("{$prop}:", $index, "Training.vue no declara el prop {$prop}");
        }
        foreach (['buscar', 'limpiar', 'abrir', 'irAResultado', 'transversales', 'propios'] as $fn) {
            $this->assertStringContainsString("const {$fn} = ", $index, "Training.vue no define {$fn}, que su plantilla invoca");
        }

        $lector = file_get_contents(resource_path('js/Pages/TrainingManual.vue'));
        $this->assertNotFalse($lector, 'Falta resources/js/Pages/TrainingManual.vue');

        foreach (['manual', 'pdfAvailable'] as $prop) {
            $this->assertStringContainsString("{$prop}:", $lector, "TrainingManual.vue no declara el prop {$prop}");
        }
        foreach (['normaliza', 'textoDe', 'capitulos', 'visibles', 'totalCoincidencias', 'limpiar', 'irACapitulo', 'volver'] as $fn) {
            $this->assertStringContainsString("const {$fn} = ", $lector, "TrainingManual.vue no define {$fn}, que su plantilla invoca");
        }

        // El buscador tiene que ser una CAJA evidente, no un icono escondido: se comprueba
        // que exista el campo con su etiqueta, porque el público es de bajo nivel informático.
        $this->assertStringContainsString('id="buscador-manuales"', $index);
        $this->assertStringContainsString('id="buscador-manual"', $lector);
        // Y que el resultado diga el capítulo, que es el punto entero del buscador.
        $this->assertStringContainsString('capitulo_numero', $index);
        $this->assertStringContainsString('capitulo_titulo', $index);
    }

    public function test_la_entrada_de_menu_entro_en_el_mismo_commit_que_la_pantalla(): void
    {
        $layout = file_get_contents(resource_path('js/Layouts/AppLayout.vue'));

        $this->assertStringContainsString("path: '/entrenamiento'", $layout);
        $this->assertStringContainsString("view: 'menu.entrenamiento'", $layout);

        // Y va ARRIBA A LA IZQUIERDA (decisión de producto, plan §0.2): se pinta anclada
        // bajo la marca y fuera de los grupos del menú, no perdida entre «Más».
        $this->assertStringContainsString('trainingItem', $layout);
        $this->assertMatchesRegularExpression(
            '/i\.path !== TRAINING_PATH/',
            $layout,
            'Entrenamiento debe quedar fuera de los grupos del menú para poder anclarse arriba',
        );
        $this->assertLessThan(
            strpos($layout, '<!-- Navegación seccionada -->'),
            strpos($layout, 'v-if="trainingItem"'),
            'El bloque de Entrenamiento debe pintarse ANTES de la navegación, arriba a la izquierda',
        );
    }
}
