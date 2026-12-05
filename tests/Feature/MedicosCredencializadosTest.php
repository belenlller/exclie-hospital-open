<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Doctor;
use App\Models\DoctorDocument;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * MÉDICOS CREDENCIALIZADOS (§3 de la spec de la clínica).
 *
 * Lo que se prueba aquí no es que la pantalla funcione, sino DÓNDE se detiene: detrás de este
 * módulo hay datos personales de terceros —CLABE, RFC, domicilio fiscal, cédula profesional— y
 * el documento de la clínica reparte el apartado en tres niveles distintos (quien mira, quien
 * edita, quien puede ver a qué cuenta se le paga al médico).
 *
 * El caso que da miedo es el silencioso: agregar columnas bancarias a `doctors` y que empiecen
 * a viajar solas por las pantallas que YA serializaban el modelo completo (la Lista de Trabajo
 * manda `Doctor::active()->get()` al navegador de recepción desde antes de este módulo). Por
 * eso hay una prueba dedicada a que el modelo no las suelte, además de las de permisos.
 */
class MedicosCredencializadosTest extends TestCase
{
    use RefreshDatabase;

    private Branch $unidad;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(config('filesystems.uploads_disk'));

        $this->unidad = Branch::create(['name' => 'Unidad Principal']);
    }

    private function usuario(UserRole $rol): User
    {
        return User::factory()->create([
            'role' => $rol,
            'active' => true,
            'branch_id' => $this->unidad->id,
        ]);
    }

    /**
     * Médico de prueba. Las "cédulas" son marcadores de prueba, no números de nadie:
     * una cédula profesional identifica a una persona real.
     */
    private function medico(string $nombre, string $tipo, array $extra = []): Doctor
    {
        return Doctor::create(array_merge([
            'name' => $nombre,
            'doctor_type' => $tipo,
            'active' => true,
            'professional_id' => 'FICTICIA-TEST',
        ], $extra));
    }

    private function conBancarios(string $nombre = 'Dra. Con Cuenta'): Doctor
    {
        return $this->medico($nombre, 'especialista', [
            'bank_name' => 'Banco de Prueba',
            'bank_clabe' => '000000000000000000',
            'bank_account' => '00000000',
            'bank_holder' => 'Titular de Prueba',
            'rfc' => 'XAXX010101000',
            'curp' => 'XAXX010101HDFRRR09',
            'razon_social' => 'Razón Social de Prueba',
            'regimen_fiscal' => '612',
            'cp_fiscal' => '00000',
        ]);
    }

    /** Payload mínimo válido de alta/edición. */
    private function payload(array $extra = []): array
    {
        return array_merge([
            'name' => 'Dra. Nueva Credencializada',
            'doctor_type' => 'especialista',
            'active' => true,
        ], $extra);
    }

    // ── Lista y clasificación ────────────────────────────────────────────────

    public function test_la_lista_clasifica_a_los_medicos_en_las_tres_opciones_del_documento(): void
    {
        $this->medico('Dra. Especialista', 'especialista');
        $this->medico('Dr. General', 'general');
        $this->medico('Dr. Anestesiólogo', 'anestesiologo');

        $r = $this->actingAs($this->usuario(UserRole::ADMIN))->get('/medicos');

        $r->assertOk();
        $props = $r->viewData('page')['props'];

        $this->assertSame(['especialista', 'general', 'anestesiologo'], array_column($props['tipos'], 'value'));
        $this->assertSame(1, $props['conteos']['especialista']);
        $this->assertSame(1, $props['conteos']['general']);
        $this->assertSame(1, $props['conteos']['anestesiologo']);
        $this->assertCount(3, $props['medicos']);
    }

    public function test_cada_una_de_las_tres_clasificaciones_filtra_la_lista(): void
    {
        $this->medico('Dra. Especialista', 'especialista');
        $this->medico('Dr. General', 'general');
        $this->medico('Dr. Anestesiólogo', 'anestesiologo');
        $admin = $this->usuario(UserRole::ADMIN);

        foreach (['especialista' => 'Dra. Especialista', 'general' => 'Dr. General', 'anestesiologo' => 'Dr. Anestesiólogo'] as $tipo => $esperado) {
            $props = $this->actingAs($admin)->get("/medicos?tipo={$tipo}")->viewData('page')['props'];

            $this->assertCount(1, $props['medicos'], "El filtro {$tipo} debe devolver exactamente uno.");
            $this->assertSame($esperado, $props['medicos'][0]['name']);
            $this->assertSame($tipo, $props['medicos'][0]['doctor_type']);
        }
    }

    public function test_un_tipo_inventado_en_la_url_no_vacia_la_lista_ni_revienta(): void
    {
        $this->medico('Dra. Especialista', 'especialista');

        $props = $this->actingAs($this->usuario(UserRole::ADMIN))
            ->get('/medicos?tipo=jefe-supremo')->viewData('page')['props'];

        $this->assertNull($props['filtros']['tipo']);
        $this->assertCount(1, $props['medicos']);
    }

    // ── Alta y edición con permisos ──────────────────────────────────────────

    public function test_admision_da_de_alta_y_edita_medicos(): void
    {
        $admision = $this->usuario(UserRole::RECEPCION);

        $this->actingAs($admision)->post('/medicos', $this->payload([
            'doctor_type' => 'anestesiologo',
            'specialty' => 'Anestesiología',
        ]))->assertRedirect();

        $medico = Doctor::where('name', 'Dra. Nueva Credencializada')->firstOrFail();
        $this->assertSame('anestesiologo', $medico->doctor_type);

        $this->actingAs($admision)->put("/medicos/{$medico->id}", $this->payload([
            'name' => 'Dra. Nueva Credencializada',
            'doctor_type' => 'general',
            'university' => 'UACH',
        ]))->assertRedirect();

        $this->assertSame('general', $medico->fresh()->doctor_type);
        $this->assertSame('UACH', $medico->fresh()->university);
    }

    public function test_enfermeria_ve_la_lista_pero_no_puede_dar_de_alta_ni_editar(): void
    {
        $medico = $this->medico('Dr. Existente', 'especialista');
        $enfermeria = $this->usuario(UserRole::ENFERMERIA);

        // La matriz del documento le da «visualiza: datos de médicos» — necesita saber a
        // quién llamar.
        $this->actingAs($enfermeria)->get('/medicos')->assertOk();

        // …y NADA más. Sin el gate `gestionar-medicos`, el baseline de `editar` (todos menos
        // capturista y dependencia) le habría dejado reescribir la ficha del médico.
        $this->actingAs($enfermeria)->post('/medicos', $this->payload())->assertForbidden();
        $this->actingAs($enfermeria)->put("/medicos/{$medico->id}", $this->payload())->assertForbidden();

        $this->assertDatabaseMissing('doctors', ['name' => 'Dra. Nueva Credencializada']);
    }

    public function test_un_rol_ajeno_al_modulo_no_entra_siquiera_a_la_lista(): void
    {
        $this->actingAs($this->usuario(UserRole::DEPENDENCIA))->get('/medicos')->assertForbidden();
    }

    public function test_el_capturista_agrega_pero_no_edita(): void
    {
        $medico = $this->medico('Dr. Existente', 'especialista');
        $capturista = $this->usuario(UserRole::CAPTURISTA);

        $this->actingAs($capturista)->post('/medicos', $this->payload())->assertRedirect();
        // Su perfil es "solo-agregar": la capacidad `editar` no lo alcanza.
        $this->actingAs($capturista)->put("/medicos/{$medico->id}", $this->payload())->assertForbidden();
    }

    public function test_la_clasificacion_es_obligatoria_y_acotada(): void
    {
        $admin = $this->usuario(UserRole::ADMIN);

        $this->actingAs($admin)
            ->post('/medicos', ['name' => 'Dr. Sin Tipo', 'active' => true])
            ->assertSessionHasErrors('doctor_type');

        $this->actingAs($admin)
            ->post('/medicos', $this->payload(['doctor_type' => 'brujo']))
            ->assertSessionHasErrors('doctor_type');
    }

    // ── Datos bancarios y fiscales ───────────────────────────────────────────

    public function test_los_datos_bancarios_no_viajan_a_quien_no_tiene_permiso(): void
    {
        $medico = $this->conBancarios();

        $sinPermiso = $this->actingAs($this->usuario(UserRole::RECEPCION))
            ->getJson("/medicos/{$medico->id}")->assertOk()->json('medico');

        foreach (Doctor::CAMPOS_SENSIBLES as $campo) {
            $this->assertArrayNotHasKey($campo, $sinPermiso, "«{$campo}» no debe viajar a quien no tiene el permiso.");
        }
        // Lo profesional sí: es a lo que la matriz sí le da acceso.
        $this->assertSame('FICTICIA-TEST', $sinPermiso['professional_id']);

        $conPermiso = $this->actingAs($this->usuario(UserRole::ADMIN))
            ->getJson("/medicos/{$medico->id}")->assertOk()->json('medico');

        $this->assertSame('000000000000000000', $conPermiso['bank_clabe']);
        $this->assertSame('XAXX010101000', $conPermiso['rfc']);
        $this->assertSame('XAXX010101HDFRRR09', $conPermiso['curp'], 'La CURP debe verse con la misma vista que el RFC.');
    }

    public function test_la_lista_nunca_lleva_datos_bancarios_ni_para_el_administrador(): void
    {
        $this->conBancarios();

        $props = $this->actingAs($this->usuario(UserRole::ADMIN))->get('/medicos')->viewData('page')['props'];

        foreach ($props['medicos'] as $fila) {
            foreach (Doctor::CAMPOS_SENSIBLES as $campo) {
                $this->assertArrayNotHasKey($campo, $fila, 'La lista no es la ficha: los datos de pago no se reparten en un listado.');
            }
        }
    }

    public function test_una_edicion_sin_permiso_bancario_no_borra_los_datos_que_ya_estaban(): void
    {
        $medico = $this->conBancarios();

        // Admisión edita la ficha con un formulario que NUNCA recibió los campos bancarios.
        $this->actingAs($this->usuario(UserRole::RECEPCION))
            ->put("/medicos/{$medico->id}", $this->payload(['name' => 'Dra. Con Cuenta', 'phone' => '6141234567']))
            ->assertRedirect();

        $fresco = $medico->fresh();
        $this->assertSame('6141234567', $fresco->phone);
        $this->assertSame('000000000000000000', $fresco->bank_clabe, 'Editar sin permiso bancario no puede BORRAR lo bancario.');
        $this->assertSame('XAXX010101000', $fresco->rfc);
    }

    public function test_una_edicion_sin_permiso_bancario_tampoco_puede_inyectarlos(): void
    {
        $medico = $this->medico('Dr. Sin Cuenta', 'general');

        $this->actingAs($this->usuario(UserRole::RECEPCION))
            ->put("/medicos/{$medico->id}", $this->payload([
                'name' => 'Dr. Sin Cuenta',
                'doctor_type' => 'general',
                'bank_clabe' => '111111111111111111',
                'rfc' => 'AAAA010101AAA',
            ]))
            ->assertRedirect();

        $this->assertNull($medico->fresh()->bank_clabe, 'Quien no puede VER lo bancario tampoco puede escribirlo.');
        $this->assertNull($medico->fresh()->rfc);
    }

    /**
     * La regresión que motivó `$hidden`: pantallas anteriores a este módulo mandan el modelo
     * COMPLETO al navegador. Si mañana alguien agrega un campo de pago y olvida la lista de
     * sensibles, esta prueba lo caza antes de que la CLABE llegue al mostrador.
     */
    public function test_el_modelo_no_suelta_los_campos_sensibles_al_serializarse(): void
    {
        $serializado = $this->conBancarios()->fresh()->toArray();

        foreach (Doctor::CAMPOS_SENSIBLES as $campo) {
            $this->assertArrayNotHasKey($campo, $serializado, "«{$campo}» debe estar en \$hidden del modelo Doctor.");
        }
        $this->assertArrayHasKey('specialty', $serializado);
    }

    public function test_la_lista_de_trabajo_no_arrastra_los_datos_bancarios_del_medico(): void
    {
        $this->conBancarios();

        $r = $this->actingAs($this->usuario(UserRole::RECEPCION))->get('/main');
        $r->assertOk();

        $this->assertStringNotContainsString('000000000000000000', $r->getContent());
        $this->assertStringNotContainsString('XAXX010101000', $r->getContent());
    }

    // ── Documentos ───────────────────────────────────────────────────────────

    public function test_los_documentos_se_suben_se_listan_y_se_descargan(): void
    {
        $medico = $this->medico('Dra. Documentada', 'especialista');
        $admin = $this->usuario(UserRole::ADMIN);

        $this->actingAs($admin)->post("/medicos/{$medico->id}/documentos", [
            'type' => 'titulo',
            'name' => 'Título profesional',
            'file' => UploadedFile::fake()->create('titulo.pdf', 40, 'application/pdf'),
            'expires_on' => now()->addYear()->format('Y-m-d'),
        ])->assertRedirect();

        $doc = DoctorDocument::where('doctor_id', $medico->id)->firstOrFail();
        Storage::disk(config('filesystems.uploads_disk'))->assertExists($doc->file_path);

        $listados = $this->actingAs($admin)->getJson("/medicos/{$medico->id}")->assertOk()->json('documentos');
        $this->assertCount(1, $listados);
        $this->assertSame('Título profesional', $listados[0]['name']);
        $this->assertSame('Título', $listados[0]['type_label']);
        $this->assertFalse($listados[0]['vencido']);

        $this->actingAs($admin)
            ->get("/medicos/{$medico->id}/documentos/{$doc->id}")
            ->assertOk()
            ->assertDownload('titulo.pdf');

        // Y la lista los cuenta, que es lo que se ve sin abrir al médico.
        $props = $this->actingAs($admin)->get('/medicos')->viewData('page')['props'];
        $this->assertSame(1, $props['medicos'][0]['documentos']);
    }

    public function test_una_imagen_tambien_es_documento_valido(): void
    {
        $medico = $this->medico('Dra. Documentada', 'especialista');

        $this->actingAs($this->usuario(UserRole::ADMIN))->post("/medicos/{$medico->id}/documentos", [
            'type' => 'identificacion',
            'name' => 'INE',
            'file' => UploadedFile::fake()->image('ine.jpg'),
        ])->assertRedirect();

        $this->assertDatabaseHas('doctor_documents', ['doctor_id' => $medico->id, 'type' => 'identificacion']);
    }

    public function test_los_documentos_con_datos_de_pago_ni_se_listan_ni_se_descargan_sin_permiso(): void
    {
        $medico = $this->medico('Dra. Documentada', 'especialista');
        $admin = $this->usuario(UserRole::ADMIN);

        $this->actingAs($admin)->post("/medicos/{$medico->id}/documentos", [
            'type' => 'bancario',
            'name' => 'Carátula bancaria',
            'file' => UploadedFile::fake()->create('caratula.pdf', 20, 'application/pdf'),
        ])->assertRedirect();
        $this->actingAs($admin)->post("/medicos/{$medico->id}/documentos", [
            'type' => 'cedula',
            'name' => 'Cédula profesional',
            'file' => UploadedFile::fake()->create('cedula.pdf', 20, 'application/pdf'),
        ])->assertRedirect();

        $bancario = DoctorDocument::where('type', 'bancario')->firstOrFail();
        $admision = $this->usuario(UserRole::RECEPCION);

        $listados = $this->actingAs($admision)->getJson("/medicos/{$medico->id}")->assertOk()->json('documentos');
        $this->assertCount(1, $listados, 'La carátula bancaria no debe ni aparecer en la lista.');
        $this->assertSame('cedula', $listados[0]['type']);

        // Aunque adivine el id, la descarga se detiene: un documento no puede ser más
        // público que el campo que contiene.
        $this->actingAs($admision)->get("/medicos/{$medico->id}/documentos/{$bancario->id}")->assertForbidden();
        $this->actingAs($admin)->get("/medicos/{$medico->id}/documentos/{$bancario->id}")->assertOk();
    }

    public function test_quien_no_ve_lo_bancario_tampoco_puede_subir_un_documento_bancario(): void
    {
        $medico = $this->medico('Dra. Documentada', 'especialista');

        $this->actingAs($this->usuario(UserRole::RECEPCION))
            ->post("/medicos/{$medico->id}/documentos", [
                'type' => 'bancario',
                'name' => 'Carátula',
                'file' => UploadedFile::fake()->create('caratula.pdf', 20, 'application/pdf'),
            ])
            ->assertSessionHasErrors('type');

        $this->assertDatabaseCount('doctor_documents', 0);
    }

    public function test_el_documento_de_otro_medico_no_se_descarga_por_la_ruta_de_este(): void
    {
        $unoMedico = $this->medico('Dra. Uno', 'especialista');
        $otroMedico = $this->medico('Dr. Dos', 'general');
        $admin = $this->usuario(UserRole::ADMIN);

        $this->actingAs($admin)->post("/medicos/{$otroMedico->id}/documentos", [
            'type' => 'cedula',
            'name' => 'Cédula de Dos',
            'file' => UploadedFile::fake()->create('cedula.pdf', 20, 'application/pdf'),
        ])->assertRedirect();

        $ajeno = DoctorDocument::where('doctor_id', $otroMedico->id)->firstOrFail();

        // IDOR: el permiso es sobre el módulo, pero el objeto tiene dueño.
        $this->actingAs($admin)->get("/medicos/{$unoMedico->id}/documentos/{$ajeno->id}")->assertNotFound();
        $this->actingAs($admin)->delete("/medicos/{$unoMedico->id}/documentos/{$ajeno->id}")->assertNotFound();
    }

    public function test_la_baja_del_documento_borra_el_archivo(): void
    {
        $medico = $this->medico('Dra. Documentada', 'especialista');
        $admin = $this->usuario(UserRole::ADMIN);

        $this->actingAs($admin)->post("/medicos/{$medico->id}/documentos", [
            'type' => 'cedula',
            'name' => 'Cédula profesional',
            'file' => UploadedFile::fake()->create('cedula.pdf', 20, 'application/pdf'),
        ])->assertRedirect();

        $doc = DoctorDocument::firstOrFail();
        $ruta = $doc->file_path;

        $this->actingAs($admin)->delete("/medicos/{$medico->id}/documentos/{$doc->id}")->assertRedirect();

        $this->assertDatabaseCount('doctor_documents', 0);
        Storage::disk(config('filesystems.uploads_disk'))->assertMissing($ruta);
    }

    public function test_dar_de_baja_al_medico_se_lleva_sus_documentos(): void
    {
        $medico = $this->medico('Dra. Documentada', 'especialista');

        $this->actingAs($this->usuario(UserRole::ADMIN))->post("/medicos/{$medico->id}/documentos", [
            'type' => 'cedula',
            'name' => 'Cédula profesional',
            'file' => UploadedFile::fake()->create('cedula.pdf', 20, 'application/pdf'),
        ])->assertRedirect();

        $medico->delete();

        $this->assertDatabaseCount('doctor_documents', 0);
    }

    // ── Bitácora ─────────────────────────────────────────────────────────────

    public function test_la_bitacora_registra_quien_toco_el_expediente_pero_nunca_los_datos_de_pago(): void
    {
        $admin = $this->usuario(UserRole::ADMIN);

        $this->actingAs($admin)->post('/medicos', $this->payload([
            'bank_clabe' => '999999999999999999',
            'rfc' => 'BBBB020202BBB',
        ]))->assertRedirect();

        $registro = AuditLog::where('action', 'medico_alta')->firstOrFail();
        $this->assertSame($admin->id, $registro->user_id);
        $this->assertStringContainsString('Dra. Nueva Credencializada', $registro->description);

        $todo = json_encode($registro->toArray(), JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('999999999999999999', $todo, 'Una bitácora con la CLABE dentro es el mismo problema, movido de tabla.');
        $this->assertStringNotContainsString('BBBB020202BBB', $todo);
    }

    // ── La pantalla ──────────────────────────────────────────────────────────

    /**
     * El backend puede responder perfecto mientras la pantalla está muda: si el .vue no
     * declara un prop que el servidor manda, Vue lo descarta sin decir nada. Esta prueba lee
     * el archivo y compara ambos lados.
     */
    public function test_la_pantalla_declara_todos_los_props_que_manda_el_controlador(): void
    {
        $vue = file_get_contents(resource_path('js/Pages/Medicos.vue'));
        $this->assertNotFalse($vue, 'Falta resources/js/Pages/Medicos.vue');

        $props = $this->actingAs($this->usuario(UserRole::ADMIN))->get('/medicos')->viewData('page')['props'];

        foreach (['medicos', 'filtros', 'tipos', 'tiposDocumento', 'puedeVerBancarios', 'conteos'] as $prop) {
            $this->assertArrayHasKey($prop, $props, "El controlador dejó de mandar «{$prop}».");
            $this->assertMatchesRegularExpression(
                '/\b'.preg_quote($prop, '/').'\s*:\s*\{/',
                $vue,
                "La pantalla no declara el prop «{$prop}»: el servidor lo manda y Vue lo tira."
            );
        }
    }

    /** Cada función que la plantilla invoca tiene que existir en el script. */
    public function test_la_pantalla_no_llama_a_funciones_que_no_existen(): void
    {
        $vue = file_get_contents(resource_path('js/Pages/Medicos.vue'));

        foreach (['aplicarFiltros', 'filtrarPorTipo', 'abrirAlta', 'abrir', 'guardar', 'elegirArchivo', 'subirDocumento', 'borrarDocumento', 'urlDescarga', 'pesoLegible'] as $fn) {
            $this->assertMatchesRegularExpression(
                '/const\s+'.preg_quote($fn, '/').'\s*=/',
                $vue,
                "La plantilla usa «{$fn}» pero el script no la define."
            );
        }
    }

    /** Pantalla nueva ⇒ entrada de menú en el mismo cambio, o nadie la encuentra. */
    public function test_el_modulo_tiene_su_entrada_en_el_menu(): void
    {
        $layout = file_get_contents(resource_path('js/Layouts/AppLayout.vue'));

        $this->assertStringContainsString("path: '/medicos'", $layout);
        $this->assertStringContainsString("view: 'menu.medicos'", $layout);
        $this->assertContains('menu.medicos', \App\Support\ViewRegistry::keys());
        $this->assertContains('medicos.bancarios', \App\Support\ViewRegistry::keys());
    }

    /** El menú se pinta para quien la matriz dice, y no para los demás. */
    public function test_el_menu_aparece_para_enfermeria_y_no_para_dependencia(): void
    {
        $this->assertTrue(\App\Support\ViewAccess::allows($this->usuario(UserRole::ENFERMERIA), 'menu.medicos'));
        $this->assertFalse(\App\Support\ViewAccess::allows($this->usuario(UserRole::DEPENDENCIA), 'menu.medicos'));

        // El permiso bancario es otra cosa: ni enfermería ni admisión lo alcanzan.
        $this->assertFalse(\App\Support\ViewAccess::allows($this->usuario(UserRole::ENFERMERIA), 'medicos.bancarios'));
        $this->assertFalse(\App\Support\ViewAccess::allows($this->usuario(UserRole::RECEPCION), 'medicos.bancarios'));
        $this->assertTrue(\App\Support\ViewAccess::allows($this->usuario(UserRole::ADMIN), 'medicos.bancarios'));
    }

    /** El seeder demo no puede sembrar ni un dato de pago, ni siquiera falso. */
    public function test_el_seeder_demo_marca_las_cedulas_como_ficticias_y_no_siembra_datos_de_pago(): void
    {
        $this->seed(\Database\Seeders\DoctorCredentialingDemoSeeder::class);
        // Idempotente por línea: correrlo dos veces no duplica.
        $this->seed(\Database\Seeders\DoctorCredentialingDemoSeeder::class);

        $medicos = Doctor::all();
        $this->assertCount(3, $medicos);
        $this->assertEqualsCanonicalizing(
            ['especialista', 'general', 'anestesiologo'],
            $medicos->pluck('doctor_type')->all()
        );

        foreach ($medicos as $m) {
            $this->assertStringStartsWith('FICTICIA-', (string) $m->professional_id);
            foreach (Doctor::CAMPOS_SENSIBLES as $campo) {
                $this->assertNull($m->getAttribute($campo), "El demo no siembra «{$campo}»: un dato de pago falso acaba usándose de verdad.");
            }
        }
    }
}
