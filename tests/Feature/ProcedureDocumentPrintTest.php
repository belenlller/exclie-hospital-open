<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Patient;
use App\Models\Prescription;
use App\Models\RoleViewSetting;
use App\Models\Setting;
use App\Models\Study;
use App\Models\SurgicalChecklist;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * M3 (paquete 22-ago-2026) — el menú Imprimir de la estación médica.
 *
 * Tres cosas que este archivo fija y que antes nadie sostenía:
 *
 *  1. **Cirugía Segura imprime.** Es el formato que una revisión normativa pide primero
 *     (la lista de verificación se firma y se archiva) y su ausencia era el hallazgo
 *     explícito del cliente. Se prueba con captura Y sin captura: el uso más frecuente en
 *     quirófano es imprimir el formato EN BLANCO para llenarlo a mano; un impreso que
 *     revienta con el registro vacío es un impreso inútil.
 *  2. **El impreso es PHI y lleva la guardia de SU pestaña.** Hasta este paquete las rutas
 *     `studies/{id}/print/*` del HIS base colgaban SOLO de `can:ver-interpretaciones`: quien
 *     entraba a Procedimientos alcanzaba el kárdex, la receta o el checklist de cualquier
 *     folio escribiendo la URL, aunque su perfil no mostrara esas pestañas.
 *  3. **El menú del front y las rutas del back no se separan.** El menú vive en
 *     `Interpretations.vue` (constante `PRINT_DOCS`) y se filtra por pestaña visible; si
 *     alguien agrega un renglón sin ruta, cambia el `view:` de una ruta sin actualizar el
 *     menú, o vuelve a meter los consentimientos al menú, aquí truena.
 */
class ProcedureDocumentPrintTest extends TestCase
{
    use RefreshDatabase;

    private static int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        // Setting memoiza la tabla por PROCESO (propiedad static): con RefreshDatabase la BD
        // se revierte pero el cache no, y el flag del expediente quedaría pegado entre casos.
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setAccessible(true);
        $prop->setValue(null, null);
        // Las pestañas proc.kardex / proc.recetas / proc.implantes… cuelgan del flag global
        // del Expediente Quirúrgico; en producción lo prende una migración.
        Setting::set('expediente_qx_enabled', true);
    }

    private function user(UserRole $role, ?int $branchId = null): User
    {
        // Directo (sin factory): `users` no tiene `email_verified_at` (ver PhiPrintRouteGatesTest).
        // `branch_id` importa: StudyPolicy::view corta por unidad a quien no ve todas, así que
        // el rol clínico de prueba tiene que vivir en la misma unidad del estudio.
        return User::forceCreate([
            'name' => 'Test '.$role->name,
            'email' => 'print'.(++self::$seq).'@test.local',
            'password' => bcrypt('secret'),
            'role' => $role,
            'branch_id' => $branchId,
            'active' => true,
        ]);
    }

    /** Estudio mínimo con sus dependencias duras (branch, payer, patient). */
    private function study(): Study
    {
        $branchId = DB::table('branches')->insertGetId([
            'name' => 'Unidad Prueba', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $payerId = DB::table('payers')->insertGetId([
            'name' => 'Particular', 'active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $patient = Patient::forceCreate([
            'first_name' => 'Ana', 'paternal_last_name' => 'Pérez', 'maternal_last_name' => 'Ruiz',
            // La columna es `gender` (NO `sex`): la cabecera de la estación leía `sex` y
            // por eso imprimía «Femenino» a todo el mundo. Aquí se siembra masculino a
            // propósito para que cualquier regreso a `sex` se note.
            'gender' => 'Masculino',
            'birth_date' => '1977-02-26', 'municipality' => 'Chihuahua', 'phone_primary' => '6141234567',
        ]);

        return Study::forceCreate([
            'patient_id' => $patient->id,
            'branch_id' => $branchId,
            'payer_id' => $payerId,
            'study_date' => now(),
            'status' => 1,
        ]);
    }

    // --- 1. Cirugía segura imprime -------------------------------------------------

    public function test_cirugia_segura_imprime_el_formato_en_blanco_sin_captura(): void
    {
        $study = $this->study();

        $this->actingAs($this->user(UserRole::ADMIN))
            ->get("/studies/{$study->id}/print/cirugia-segura")
            ->assertOk()
            ->assertSee('Lista de Verificación de Cirugía Segura')
            // Las tres fases del checklist de la OMS salen con sus renglones vacíos.
            ->assertSee('Entrada (antes de la anestesia)')
            ->assertSee('Tiempo fuera (antes de la incisión)')
            ->assertSee('Salida (antes de salir de quirófano)');
    }

    public function test_cirugia_segura_imprime_lo_capturado(): void
    {
        $study = $this->study();
        $phaseKey = array_key_first(SurgicalChecklist::ITEMS['sign_in']);
        SurgicalChecklist::forceCreate([
            'study_id' => $study->id,
            'sign_in' => [$phaseKey => ['answer' => 'si', 'by' => 'Enf. Prueba', 'at' => now()->toIso8601String()]],
            'time_out' => [],
            'sign_out' => [],
        ]);

        $this->actingAs($this->user(UserRole::ADMIN))
            ->get("/studies/{$study->id}/print/cirugia-segura")
            ->assertOk()
            ->assertSee('Lista de Verificación de Cirugía Segura')
            ->assertSee(SurgicalChecklist::ITEMS['sign_in'][$phaseKey], false);
    }

    public function test_quien_no_ve_la_pestana_de_cirugia_segura_no_alcanza_su_impreso_por_url(): void
    {
        $study = $this->study();

        // Se usa CIRUJANO a propósito: NO está en los roles que StudyPolicy limita a "sus
        // asignados" (esos son MEDICO / DOCTOR_EXTERNO / RADIOLOGO_*), y vive en la unidad del
        // estudio. Así el ÚNICO motivo posible del 404 de abajo es la guardia de pestaña.
        $cirujano = $this->user(UserRole::CIRUJANO, $study->branch_id);

        // Primero se demuestra que sin restricción SÍ entra: si esto fallara, el 404 siguiente
        // sería un falso verde (policy, unidad o gate de rol, no la guardia que se quiere probar).
        $this->actingAs($cirujano)
            ->get("/studies/{$study->id}/print/cirugia-segura")
            ->assertOk();

        // Ahora la plantilla del rol apaga la pestaña Cirugía segura. Sigue pasando el gate de
        // rol `can:ver-interpretaciones`; lo corta `view:proc.checklist` con 404.
        RoleViewSetting::create([
            'role' => UserRole::CIRUJANO->value,
            'view_key' => 'proc.checklist',
            'capability' => 'ver',
            'enabled' => false,
        ]);

        $this->actingAs($cirujano)
            ->get("/studies/{$study->id}/print/cirugia-segura")
            ->assertNotFound();

        // Y apagar el checklist NO le quita los demás impresos: la guardia es por pestaña,
        // no un interruptor general de impresión.
        $this->actingAs($cirujano)
            ->get("/studies/{$study->id}/print/nota-quirurgica")
            ->assertOk();
    }

    public function test_el_kardex_de_otro_folio_no_se_alcanza_sin_la_pestana(): void
    {
        // Mismo agujero, otra pestaña: el kárdex es la orden de ministración y era alcanzable
        // por URL con solo el gate de rol.
        $study = $this->study();
        $cirujano = $this->user(UserRole::CIRUJANO, $study->branch_id);

        $this->actingAs($cirujano)->get("/studies/{$study->id}/print/kardex")->assertOk();

        RoleViewSetting::create([
            'role' => UserRole::CIRUJANO->value,
            'view_key' => 'proc.kardex',
            'capability' => 'ver',
            'enabled' => false,
        ]);

        $this->actingAs($cirujano)->get("/studies/{$study->id}/print/kardex")->assertNotFound();
    }

    // --- 2. La receta imprime la DIETA ---------------------------------------------

    public function test_la_receta_imprime_la_dieta_de_las_indicaciones_al_alta(): void
    {
        $study = $this->study();
        Prescription::forceCreate([
            'patient_id' => $study->patient_id,
            'study_id' => $study->id,
            'items' => [['medication' => 'Paracetamol', 'dose' => '500 mg']],
            // En este hospital la Hoja de Indicaciones al Alta solo se imprime con el botón
            // «Alta» (`is_discharge`, 2026-08-13); durante el internamiento no aplica.
            'is_discharge' => true,
            'discharge_instructions' => [
                'diet' => 'Dieta blanda por 48 horas, evitar irritantes',
                'activity' => 'Reposo relativo una semana',
            ],
            'note_group' => (string) Str::uuid(),
            'is_current' => true,
            'version' => 1,
        ]);

        $this->actingAs($this->user(UserRole::ADMIN))
            ->get("/studies/{$study->id}/print/receta")
            ->assertOk()
            ->assertSee('Hoja de Indicaciones al Alta')
            // La DIETA es lo primero que el paciente pregunta al salir; antes se escribía
            // suelto en «indicaciones generales», donde después nadie la encontraba.
            ->assertSee('Dieta')
            ->assertSee('Dieta blanda por 48 horas, evitar irritantes');
    }

    public function test_la_receta_imprime_en_blanco_cuando_no_hay_captura(): void
    {
        $study = $this->study();

        $this->actingAs($this->user(UserRole::ADMIN))
            ->get("/studies/{$study->id}/print/receta")
            ->assertOk();
    }

    // --- 3. El menú del front y las rutas del back no se separan --------------------

    // --- 4. Que TODOS rendericen y quepan en la hoja --------------------------------

    /**
     * TODO impreso del menú abre, con el expediente vacío.
     *
     * Origen (02-sep-2026): el recorrido de la clínica abrió los 27 impresos uno por uno
     * y encontró dos rotos. Este archivo ya probaba tres formatos a fondo; los otros veinticuatro
     * no los abría nadie. El caso que importa es el expediente EN BLANCO: en quirófano el uso más
     * frecuente es imprimir el formato para llenarlo a mano, y es el que más revienta.
     */
    public function test_todos_los_impresos_del_menu_abren_con_el_expediente_vacio(): void
    {
        $study = $this->study();
        $admin = $this->user(UserRole::ADMIN, $study->branch_id);

        $rotos = [];
        foreach ($this->rutasDeImpreso() as $nombre => $url) {
            $res = $this->actingAs($admin)->get($url);
            if ($res->getStatusCode() !== 200) {
                $rotos[] = "{$nombre} → HTTP {$res->getStatusCode()}";
            }
        }

        $this->assertSame([], $rotos, "Impresos que no abren:\n".implode("\n", $rotos));
    }

    /**
     * Ningún impreso se sale de la hoja carta.
     *
     * Origen (02-sep-2026): «Hoja de ingreso» y «Consentimiento» salían con el encabezado
     * cortado y el texto truncado. La causa NO estaba en el HTML de esas vistas: estaba en el
     * layout, `.sig-line { width:260px }`, y esas dos son las únicas hojas que ponen TRES firmas
     * en una fila — 3 × 260 px + rellenos contra los ~740 px útiles de la carta.
     *
     * Por eso la regla mide lo que de verdad rompe: **la suma de los anchos FIJOS que caen en una
     * misma fila**, contando las clases del CSS del propio documento, no sólo los `style=` sueltos.
     * Un primer intento midió «ancho fijo > 370 px» y pasaba con el defecto puesto — un umbral
     * sobre un elemento suelto no ve el problema, que es la repetición.
     *
     * Lo que esta prueba NO hace: renderizar. No mide tipografías ni saltos de línea; para eso
     * haría falta Chrome, y encadenar el CI a un navegador es un precio que no vale este chequeo.
     */
    public function test_ningun_impreso_suma_anchos_fijos_que_desbordan_la_hoja(): void
    {
        // Carta 21.59 cm ≈ 816 px a 96 dpi, menos los márgenes del layout ≈ 740 px útiles.
        $utilesPx = 740;

        $study = $this->study();
        $admin = $this->user(UserRole::ADMIN, $study->branch_id);

        $problemas = [];
        foreach ($this->rutasDeImpreso() as $nombre => $url) {
            $html = (string) $this->actingAs($admin)->get($url)->getContent();

            // 1. Clases del CSS del documento con ancho FIJO. `max-width` es el arreglo, no el defecto.
            $anchoDeClase = [];
            preg_match_all('/\.([a-z][\w-]*)\s*\{[^}]*?(?<!max-)(?<!min-)width:\s*(\d+)px/i', $html, $css, PREG_SET_ORDER);
            foreach ($css as $regla) {
                $anchoDeClase[$regla[1]] = (int) $regla[2];
            }

            // 2. Por cada fila, sumar los anchos fijos que caen dentro (por clase y en línea).
            preg_match_all('/<tr\b.*?<\/tr>/is', $html, $filas);
            foreach ($filas[0] as $fila) {
                $suma = 0;
                $detalle = [];

                foreach ($anchoDeClase as $clase => $px) {
                    $veces = preg_match_all('/class="[^"]*\b'.preg_quote($clase, '/').'\b[^"]*"/i', $fila);
                    if ($veces > 0) {
                        $suma += $veces * $px;
                        $detalle[] = "{$veces}× .{$clase}({$px}px)";
                    }
                }
                preg_match_all('/(?<!max-)(?<!min-)width:\s*(\d{2,})px/i', $fila, $enLinea);
                foreach ($enLinea[1] as $px) {
                    $suma += (int) $px;
                    $detalle[] = "{$px}px en línea";
                }

                if ($suma > $utilesPx) {
                    $problemas[] = "{$nombre}: una fila suma {$suma}px (".implode(' + ', $detalle).')';
                    break; // un renglón por impreso basta para señalarlo
                }
            }
        }

        $this->assertSame([], $problemas, implode("\n", array_merge(
            ['Filas cuyos anchos FIJOS suman más que la hoja carta (~740px útiles).',
             'Usa `width:100%; max-width:NNNpx` para que el elemento encoja dentro de su celda:'],
            $problemas,
        )));
    }

    /**
     * Las URL de todos los impresos del menú, ya resueltas.
     *
     * @return array<string, string>
     */
    private function rutasDeImpreso(): array
    {
        $study = Study::firstOrFail();
        $urls = [];

        foreach (array_keys($this->printMenu()) as $slug) {
            $nombre = 'proc.print.'.$slug;
            if (! \Illuminate\Support\Facades\Route::has($nombre)) {
                continue; // la coherencia menú↔rutas ya la fija test_cada_impreso_del_menu_tiene_su_ruta_registrada
            }
            $ruta = \Illuminate\Support\Facades\Route::getRoutes()->getByName($nombre);
            $params = ['id' => $study->id];
            // Los impresos parametrizados (documento legal) necesitan su parámetro extra.
            if (in_array('code', $ruta->parameterNames(), true)) {
                $params['code'] = 'privacy_notice';
            }
            if (in_array('pathologyStudy', $ruta->parameterNames(), true)) {
                continue; // exige un estudio de patología capturado: lo cubre PathologyTest
            }
            $urls[$slug] = route($nombre, $params);
        }

        $this->assertGreaterThan(15, count($urls), 'Se resolvieron muy pocos impresos: el menú se leyó mal');

        return $urls;
    }

    /**
     * Lee la constante `PRINT_DOCS` de Interpretations.vue: [slug => [tabs]].
     * El menú es la fuente de verdad de lo que el usuario puede pedir desde la UI; si se lee
     * mal, los tests de abajo fallan ruidosamente en vez de pasar vacíos (se afirma el conteo).
     *
     * @return array<string, array<int, string>>
     */
    private function printMenu(): array
    {
        $path = resource_path('js/Pages/Interpretations.vue');
        $this->assertFileExists($path);
        $vue = file_get_contents($path);

        $start = strpos($vue, 'const PRINT_DOCS = [');
        $this->assertNotFalse($start, 'La constante PRINT_DOCS desapareció de Interpretations.vue.');
        $end = strpos($vue, "\n];", $start);
        $this->assertNotFalse($end, 'No se encontró el cierre de PRINT_DOCS.');
        $block = substr($vue, $start, $end - $start);

        // NOTE_TABS es el alias del grupo de notas clínicas; se resuelve leyendo su declaración.
        preg_match('/const NOTE_TABS = \[([^\]]*)\];/', $vue, $m);
        $this->assertNotEmpty($m, 'La constante NOTE_TABS desapareció de Interpretations.vue.');
        $noteTabs = $this->parseTabList($m[1]);

        preg_match_all(
            "/\{\s*slug:\s*'([^']+)'.*?tabs:\s*(NOTE_TABS|\[[^\]]*\])\s*\}/s",
            $block,
            $rows,
            PREG_SET_ORDER
        );
        $this->assertNotEmpty($rows, 'No se pudo leer ningún renglón de PRINT_DOCS.');

        $menu = [];
        foreach ($rows as $row) {
            $menu[$row[1]] = $row[2] === 'NOTE_TABS' ? $noteTabs : $this->parseTabList(trim($row[2], '[]'));
        }

        // Piso anti-falso-verde: si el regex deja de casar (por un cambio de formato del
        // renglón), los tests de abajo iterarían sobre una lista casi vacía y pasarían sin
        // probar nada. El menú de la estación no baja de ~25 formatos.
        $this->assertGreaterThanOrEqual(
            25,
            count($menu),
            'Solo se leyeron '.count($menu).' renglones de PRINT_DOCS: el lector del menú se rompió.'
        );

        return $menu;
    }

    /** @return array<int, string> */
    private function parseTabList(string $raw): array
    {
        preg_match_all("/'([^']+)'/", $raw, $m);

        return $m[1];
    }

    public function test_cada_impreso_del_menu_tiene_su_ruta_registrada(): void
    {
        foreach (array_keys($this->printMenu()) as $slug) {
            // `notas-clinicas?type=evolucion` y `legal/privacy_notice` son la MISMA ruta con
            // parámetro; el nombre de ruta es la primera partícula del slug.
            $name = strtok(strtok($slug, '?'), '/');
            $this->assertNotNull(
                Route::getRoutes()->getByName("proc.print.{$name}"),
                "El menú Imprimir ofrece '{$slug}' pero no existe la ruta 'proc.print.{$name}'."
            );
        }
    }

    public function test_cirugia_segura_sigue_en_el_menu_imprimir(): void
    {
        // El cliente lo pidió por su nombre y una revisión lo pide primero: no se saca del menú.
        $this->assertArrayHasKey(
            'cirugia-segura',
            $this->printMenu(),
            'Cirugía segura debe seguir en el menú Imprimir (crítico en normas).'
        );
    }

    public function test_los_consentimientos_no_estan_en_el_menu_imprimir(): void
    {
        // 22-ago-2026: «en el menú no pongas los consentimientos porque sería un menú muy
        // extenso». Se imprimen desde su pestaña, donde se elige plantilla y se firma —
        // por eso la RUTA sigue existiendo aunque el renglón del menú no.
        $this->assertArrayNotHasKey('consentimiento', $this->printMenu());
        $this->assertNotNull(Route::getRoutes()->getByName('proc.print.consentimiento'));
    }

    public function test_las_pestanas_del_menu_espejan_el_view_de_cada_ruta(): void
    {
        foreach ($this->printMenu() as $slug => $tabs) {
            $name = strtok(strtok($slug, '?'), '/');
            $route = Route::getRoutes()->getByName("proc.print.{$name}");
            $this->assertNotNull($route, "Ruta 'proc.print.{$name}' ausente.");

            // Llaves proc.* que exige la ruta. Las llaves menu.* (otras pantallas que exponen
            // el mismo endpoint) no son pestañas de esta estación y no filtran el menú.
            $routeTabs = [];
            foreach ($route->gatherMiddleware() as $mw) {
                if (! is_string($mw) || ! str_starts_with($mw, 'view:')) {
                    continue;
                }
                foreach (explode(',', substr($mw, 5)) as $key) {
                    if (str_starts_with($key, 'proc.')) {
                        $routeTabs[] = substr($key, 5);
                    }
                }
            }

            sort($routeTabs);
            $menuTabs = $tabs;
            sort($menuTabs);

            $this->assertSame(
                $routeTabs,
                $menuTabs,
                "El renglón '{$slug}' del menú Imprimir declara pestañas [".implode(', ', $menuTabs)
                .'] pero su ruta exige ['.implode(', ', $routeTabs).']. '
                .'El menú debe listar solo lo que el perfil realmente puede abrir.'
            );
        }
    }

    public function test_toda_ruta_de_impreso_del_procedimiento_lleva_guardia_de_pestana(): void
    {
        // Candado estructural del agujero que cerró este paquete: en el HIS base las rutas
        // `proc.print.*` colgaban SOLO de `can:ver-interpretaciones`. Si alguien agrega un
        // impreso nuevo y olvida su `view:`, aquí truena.
        // Excepciones declaradas: no salen de la captura de ninguna pestaña.
        $sinPestana = ['proc.print.ficha-identificacion', 'proc.print.legal'];

        foreach (Route::getRoutes() as $route) {
            $name = $route->getName();
            if (! $name || ! str_starts_with($name, 'proc.print.') || in_array($name, $sinPestana, true)) {
                continue;
            }

            $tieneView = collect($route->gatherMiddleware())
                ->contains(fn ($mw) => is_string($mw) && str_starts_with($mw, 'view:'));

            $this->assertTrue(
                $tieneView,
                "La ruta '{$name}' imprime PHI y no lleva guardia `view:` de su pestaña: "
                .'cualquiera con el gate de rol la alcanza por URL.'
            );
        }
    }
}
