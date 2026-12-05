<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Anesthesiologist;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\CredentialRequest;
use App\Models\Doctor;
use App\Models\DoctorDocument;
use App\Models\Nurse;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * EL REGISTRO PÚBLICO DEJA UNA SOLICITUD, NO UN MÉDICO.
 *
 * ── DE DÓNDE SALE ────────────────────────────────────────────────────────────────────
 * el responsable del producto (08-sep-2026): botón «Registro» en el login de los tres sistemas, con formularios
 * para médicos, anestesiólogos y enfermería, sobre la base de la carta de credencialización
 * de Enalta. Lo que aquí se prueba es la cerradura de esa puerta:
 *
 *  · Lo que entra queda PENDIENTE. No hay médico en el catálogo ni cuenta de acceso hasta que
 *    administración aprueba. Un formulario abierto a internet que creara cirujanos activos es
 *    una puerta sin cerradura.
 *  · Los documentos van al disco privado, y los sensibles (carátula bancaria, RFC) no se ven ni
 *    se descargan sin la vista `medicos.bancarios` — igual que en el expediente del médico.
 *  · Aprobar exige lo mínimo (título, cédula, identificación, foto) y NO duplica: si ya hay un
 *    médico con esa cédula federal, se completa ese expediente.
 *  · Rechazar exige motivo: la persona tiene derecho a saber por qué.
 *  · El campo trampa y el ritmo por IP frenan a los robots.
 */
class PublicCredentialRegistrationTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['filesystems.uploads_disk' => 'local']);

        $this->branch = Branch::factory()->create(['name' => 'Unidad Principal']);
        $this->admin = User::factory()->create(['role' => UserRole::ADMIN, 'branch_id' => $this->branch->id]);
    }

    /** @return array<string, mixed> */
    private function solicitudMedico(array $extra = []): array
    {
        return array_merge([
            'name' => 'Dr. Sergio Prueba Soto',
            'email' => 'sergio@ejemplo.test',
            'specialty' => 'Cirugía plástica',
            'cedula_federal' => '1234567',
            'cedula_especialidad_federal' => '7654321',
            'curp' => 'PESS800101HCHRTR09',
            'rfc' => 'PESS800101AB1',
            'insurance_coverage' => 5000000,
            'bank_clabe' => '012345678901234567',
            'acepta_aviso' => '1',
            'documentos' => [
                ['type' => 'titulo_medicina', 'side' => 'frente', 'file' => UploadedFile::fake()->create('titulo-f.pdf', 120, 'application/pdf')],
                ['type' => 'titulo_medicina', 'side' => 'reverso', 'file' => UploadedFile::fake()->create('titulo-r.pdf', 120, 'application/pdf')],
                ['type' => 'cedula_federal_profesional', 'side' => 'frente', 'file' => UploadedFile::fake()->image('cedula.jpg')],
                ['type' => 'identificacion', 'side' => 'frente', 'file' => UploadedFile::fake()->image('ine.jpg')],
                ['type' => 'fotografia', 'side' => null, 'file' => UploadedFile::fake()->image('foto.jpg')],
                ['type' => 'caratula_bancaria', 'side' => null, 'file' => UploadedFile::fake()->create('banco.pdf', 50, 'application/pdf')],
            ],
        ], $extra);
    }

    // ── La puerta ─────────────────────────────────────────────────────────────

    public function test_las_pantallas_publicas_abren_sin_sesion(): void
    {
        $this->get('/registro')->assertOk();
        $this->get('/registro/medico')->assertOk();
        $this->get('/registro/anestesiologo')->assertOk();
        $this->get('/registro/enfermeria')->assertOk();
        $this->get('/registro/plomero')->assertNotFound();
    }

    public function test_el_selector_de_archivos_ofrece_exactamente_lo_que_el_servidor_acepta(): void
    {
        // Si el selector dijera «image/*», dejaría elegir un HEIC de iPhone que el servidor rechaza
        // después con un mensaje de formato. El selector es la guía; la regla es el servidor, y
        // esta prueba impide que se separen.
        $vista = file_get_contents(resource_path('js/Pages/Registro/Formulario.vue'));
        $controlador = file_get_contents(app_path('Http/Controllers/RegistroController.php'));

        preg_match('/mimes:([a-z,]+)/', $controlador, $m);
        $servidor = collect(explode(',', $m[1] ?? ''))->sort()->values()->all();

        preg_match('/accept="([^"]+)"/', $vista, $a);
        $selector = collect(explode(',', $a[1] ?? ''))->map(fn ($e) => ltrim($e, '.'))->sort()->values()->all();

        $this->assertSame($servidor, $selector, 'El selector de archivos y la regla del servidor no coinciden.');
        $this->assertStringNotContainsString('image/*', $vista);
    }

    public function test_la_pantalla_pinta_los_errores_de_cada_documento(): void
    {
        // El primer médico real que llenó el formulario lo envió cuatro veces: el servidor
        // rechazaba un documento (422 → 302 de vuelta) y la pantalla sólo pintaba
        // `form.errors.documentos`, nunca `documentos.3.file`. Veía la misma página, sin aviso.
        $vista = file_get_contents(resource_path('js/Pages/Registro/Formulario.vue'));

        $this->assertStringContainsString('erroresDelDocumento', $vista, 'Los errores por documento no se pintan en su fila.');
        $this->assertStringContainsString('listaDeErrores', $vista, 'No hay resumen de errores arriba del formulario.');
        $this->assertStringContainsString('scrollIntoView', $vista, 'Al rechazo no se sube hasta el aviso.');
    }

    public function test_un_rechazo_deja_constancia_de_que_fallo_sin_datos_personales(): void
    {
        \Illuminate\Support\Facades\Log::spy();

        $this->post('/registro/medico', $this->solicitudMedico(['documentos' => [
            ['type' => 'curriculum', 'side' => null, 'file' => UploadedFile::fake()->create('cv.exe', 10, 'application/octet-stream')],
        ]]))->assertSessionHasErrors('documentos.0.file');

        \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')->withArgs(function ($msg, $ctx) {
            return $msg === 'Registro público rechazado'
                && in_array('documentos.0.file', $ctx['campos'], true)
                && ! str_contains(json_encode($ctx), 'cv.exe');
        })->once();
    }

    public function test_el_login_ofrece_el_registro(): void
    {
        $this->assertStringContainsString('href="/registro"', file_get_contents(resource_path('js/Pages/Auth/Login.vue')));
    }

    public function test_registrarse_deja_una_solicitud_pendiente_y_ningun_medico(): void
    {
        $r = $this->post('/registro/medico', $this->solicitudMedico());

        $solicitud = CredentialRequest::first();
        $this->assertNotNull($solicitud);
        $r->assertRedirect("/registro/recibido/{$solicitud->id}");

        $this->assertSame('pendiente', $solicitud->status);
        $this->assertSame('medico', $solicitud->kind);
        $this->assertSame(6, $solicitud->documents()->count());

        // La cerradura: nada en el catálogo, ninguna cuenta.
        $this->assertSame(0, Doctor::count(), 'El registro público creó un médico activo en el catálogo.');
        $this->assertSame(1, User::count(), 'El registro público creó una cuenta de acceso.');

        // Los archivos viven en el disco privado, en la carpeta de la solicitud.
        foreach ($solicitud->documents as $d) {
            Storage::disk('local')->assertExists($d->file_path);
            $this->assertStringStartsWith("credential-requests/{$solicitud->id}/", $d->file_path);
        }

        $this->assertTrue(AuditLog::where('action', 'CREDENTIAL_REQUEST_SUBMITTED')->exists());
    }

    public function test_los_medicos_deben_dar_cedula_federal_y_aceptar_el_aviso(): void
    {
        $this->post('/registro/medico', $this->solicitudMedico(['cedula_federal' => '', 'acepta_aviso' => '']))
            ->assertSessionHasErrors(['cedula_federal', 'acepta_aviso']);

        $this->assertSame(0, CredentialRequest::count());
    }

    public function test_solo_pdf_e_imagenes_y_solo_los_tipos_de_la_carta(): void
    {
        $this->post('/registro/medico', $this->solicitudMedico(['documentos' => [
            ['type' => 'titulo_medicina', 'side' => 'frente', 'file' => UploadedFile::fake()->create('virus.exe', 10, 'application/octet-stream')],
        ]]))->assertSessionHasErrors('documentos.0.file');

        $this->post('/registro/medico', $this->solicitudMedico(['documentos' => [
            ['type' => 'lo_que_sea', 'side' => null, 'file' => UploadedFile::fake()->create('x.pdf', 10, 'application/pdf')],
        ]]))->assertSessionHasErrors('documentos.0.type');

        // Enfermería no tiene «título de medicina» en su lista.
        $this->post('/registro/enfermeria', $this->solicitudMedico(['documentos' => [
            ['type' => 'titulo_medicina', 'side' => 'frente', 'file' => UploadedFile::fake()->create('x.pdf', 10, 'application/pdf')],
        ]]))->assertSessionHasErrors('documentos.0.type');
    }

    public function test_el_campo_trampa_descarta_al_robot_sin_avisarle(): void
    {
        $this->post('/registro/medico', $this->solicitudMedico(['sitio_web' => 'http://spam.example']))
            ->assertRedirect('/registro/recibido/0');

        $this->assertSame(0, CredentialRequest::count());
    }

    public function test_el_ritmo_por_ip_frena_los_envios_en_rafaga(): void
    {
        // 6 por 10 minutos. El séptimo se rechaza con 429.
        for ($i = 0; $i < 6; $i++) {
            $this->post('/registro/enfermeria', ['name' => "E$i", 'email' => "e$i@x.test", 'acepta_aviso' => '1']);
        }

        $this->post('/registro/enfermeria', ['name' => 'E7', 'email' => 'e7@x.test', 'acepta_aviso' => '1'])
            ->assertStatus(429);
    }

    // ── un archivo por petición ─────────────────────────────────────────

    private function token(): string
    {
        return (string) \Illuminate\Support\Str::uuid();
    }

    public function test_cada_archivo_se_sube_solo_y_queda_como_borrador(): void
    {
        $token = $this->token();

        $r = $this->postJson('/registro/medico/adjunto', [
            'token' => $token, 'type' => 'titulo_medicina', 'side' => 'frente',
            'file' => UploadedFile::fake()->create('titulo.pdf', 300, 'application/pdf'),
        ]);

        $r->assertCreated()->assertJsonPath('type', 'titulo_medicina')->assertJsonPath('side', 'frente');
        $this->assertArrayNotHasKey('file_path', $r->json(), 'La ruta del archivo no viaja al navegador.');

        $borrador = \App\Models\CredentialRequestUpload::first();
        $this->assertSame($token, $borrador->token);
        Storage::disk('local')->assertExists($borrador->file_path);
        $this->assertSame(0, CredentialRequest::count(), 'Subir un archivo no crea ninguna solicitud.');
    }

    public function test_un_archivo_malo_se_rechaza_en_el_momento_con_un_mensaje_legible(): void
    {
        $r = $this->postJson('/registro/medico/adjunto', [
            'token' => $this->token(), 'type' => 'curriculum',
            'file' => UploadedFile::fake()->create('cv.exe', 10, 'application/octet-stream'),
        ])->assertStatus(422);
        $this->assertStringContainsString('PDF, Word (DOC/DOCX) o una imagen', json_decode($r->getContent(), true)['errors']['file'][0]);

        // el responsable del producto (10-sep): se acepta Word además de PDF e imágenes. Un .doc real empieza con la
        // cabecera OLE; con eso el servidor lo reconoce por CONTENIDO, no por el nombre.
        $ole = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1".str_repeat("\0", 600);
        $this->postJson('/registro/medico/adjunto', [
            'token' => $this->token(), 'type' => 'curriculum',
            'file' => UploadedFile::fake()->createWithContent('cv.doc', $ole),
        ])->assertCreated();

        // El tope sale de config/subidas.php (1 GB desde el 05-nov-2026); el aviso dice el que rija.
        config(['subidas.max_mb' => 10]);
        $r = $this->postJson('/registro/medico/adjunto', [
            'token' => $this->token(), 'type' => 'fotografia',
            'file' => UploadedFile::fake()->create('foto.jpg', 11 * 1024, 'image/jpeg'),
        ])->assertStatus(422);
        $this->assertStringContainsString('10 MB', json_decode($r->getContent(), true)['errors']['file'][0]);
    }

    public function test_volver_a_elegir_reemplaza_el_borrador_del_mismo_tipo_y_lado(): void
    {
        $token = $this->token();
        foreach (['uno.pdf', 'dos.pdf'] as $n) {
            $this->postJson('/registro/medico/adjunto', [
                'token' => $token, 'type' => 'fotografia',
                'file' => UploadedFile::fake()->create($n, 10, 'application/pdf'),
            ])->assertCreated();
        }

        $this->assertSame(1, \App\Models\CredentialRequestUpload::count(), 'Elegir otra vez es corregir, no duplicar.');
        $this->assertSame('dos.pdf', \App\Models\CredentialRequestUpload::first()->original_name);
    }

    public function test_el_envio_final_sin_archivos_consume_los_borradores_del_token(): void
    {
        $token = $this->token();
        foreach ([
            ['titulo_medicina', 'frente'], ['cedula_federal_profesional', 'frente'],
            ['identificacion', 'frente'], ['fotografia', null],
        ] as [$type, $side]) {
            $this->postJson('/registro/medico/adjunto', [
                'token' => $token, 'type' => $type, 'side' => $side,
                'file' => UploadedFile::fake()->create("$type.pdf", 10, 'application/pdf'),
            ])->assertCreated();
        }

        // El envío final es chico: datos + token. Cero archivos.
        $this->post('/registro/medico', $this->solicitudMedico(['token' => $token, 'documentos' => []]))
            ->assertSessionHasNoErrors();

        $solicitud = CredentialRequest::first();
        $this->assertSame(4, $solicitud->documents()->count());
        $this->assertSame(0, \App\Models\CredentialRequestUpload::count(), 'Los borradores consumidos se retiran.');
        $this->assertSame([], $solicitud->faltantesParaAprobar());
    }

    public function test_los_borradores_de_otro_token_no_se_cuelan(): void
    {
        $ajeno = $this->token();
        $this->postJson('/registro/medico/adjunto', [
            'token' => $ajeno, 'type' => 'fotografia',
            'file' => UploadedFile::fake()->create('ajena.jpg', 10, 'image/jpeg'),
        ])->assertCreated();

        $this->post('/registro/medico', $this->solicitudMedico(['token' => $this->token(), 'documentos' => []]));

        $this->assertSame(0, CredentialRequest::first()->documents()->count());
        $this->assertSame(1, \App\Models\CredentialRequestUpload::count(), 'El borrador ajeno sigue intacto.');
    }

    public function test_quitar_un_borrador_exige_su_token(): void
    {
        $token = $this->token();
        $id = $this->postJson('/registro/medico/adjunto', [
            'token' => $token, 'type' => 'fotografia',
            'file' => UploadedFile::fake()->create('f.jpg', 10, 'image/jpeg'),
        ])->json('id');

        $this->deleteJson("/registro/medico/adjunto/{$id}", ['token' => $this->token()])->assertNotFound();
        $this->deleteJson("/registro/medico/adjunto/{$id}", ['token' => $token])->assertOk();
        $this->assertSame(0, \App\Models\CredentialRequestUpload::count());
    }

    public function test_los_borradores_abandonados_se_retiran_con_su_archivo(): void
    {
        $this->postJson('/registro/medico/adjunto', [
            'token' => $this->token(), 'type' => 'fotografia',
            'file' => UploadedFile::fake()->create('vieja.jpg', 10, 'image/jpeg'),
        ])->assertCreated();
        $viejo = \App\Models\CredentialRequestUpload::first();
        $viejo->forceFill(['created_at' => now()->subDays(3)])->save();

        $this->artisan('registro:limpiar-borradores')->assertSuccessful();

        $this->assertSame(0, \App\Models\CredentialRequestUpload::count());
        Storage::disk('local')->assertMissing($viejo->file_path);
    }

    public function test_la_pantalla_sube_cada_archivo_al_elegirlo_y_no_en_el_envio_final(): void
    {
        $vista = file_get_contents(resource_path('js/Pages/Registro/Formulario.vue'));

        $this->assertStringContainsString('/adjunto`', $vista, 'La pantalla no sube los archivos uno por uno.');
        $this->assertStringContainsString('crypto.randomUUID', $vista);
        $this->assertFalse((bool) preg_match('~forceFormData~', $vista),
            'El envío final sigue mandando archivos: con 22 documentos el balanceador lo corta a 32 MB.');
    }

    // ── La cerradura ──────────────────────────────────────────────────────────

    public function test_aprobar_crea_el_expediente_y_copia_los_documentos(): void
    {
        $this->post('/registro/medico', $this->solicitudMedico());
        $solicitud = CredentialRequest::first();

        $this->actingAs($this->admin)
            ->post("/medicos/solicitudes/{$solicitud->id}/aprobar")
            ->assertSessionHasNoErrors();

        $solicitud->refresh();
        $this->assertSame('aprobada', $solicitud->status);
        $this->assertSame($this->admin->id, $solicitud->reviewed_by);

        $doctor = Doctor::first();
        $this->assertNotNull($doctor, 'Aprobar no creó el expediente.');
        $this->assertSame($doctor->id, $solicitud->doctor_id);
        $this->assertSame('1234567', $doctor->professional_id);
        $this->assertSame('7654321', $doctor->specialty_license);
        $this->assertSame('PESS800101HCHRTR09', $doctor->curp);
        $this->assertSame('especialista', $doctor->doctor_type);
        $this->assertTrue((bool) $doctor->active);

        // Los seis documentos pasaron al expediente, con el tipo equivalente del catálogo.
        $this->assertSame(6, $doctor->documents()->count());
        $this->assertSame('titulo', DoctorDocument::where('doctor_id', $doctor->id)->where('name', 'like', 'Título de Medicina%')->first()->type);
        $this->assertSame('bancario', DoctorDocument::where('doctor_id', $doctor->id)->where('name', 'like', 'Carátula%')->first()->type);

        // Y sigue sin haber cuenta: eso lo da el administrador aparte.
        $this->assertSame(1, User::count());
    }

    public function test_aprobar_a_un_anestesiologo_lo_mete_al_equipo_quirurgico(): void
    {
        $this->post('/registro/anestesiologo', $this->solicitudMedico(['name' => 'Dra. Renata Prueba', 'specialty' => 'Anestesiología', 'cedula_federal' => '0000002']));
        $solicitud = CredentialRequest::first();

        $this->actingAs($this->admin)->post("/medicos/solicitudes/{$solicitud->id}/aprobar")->assertSessionHasNoErrors();

        $doctor = Doctor::first();
        $this->assertSame('anestesiologo', $doctor->doctor_type, 'El contador de /medicos diría «Anestesiólogo · 0».');

        $miembro = Anesthesiologist::where('professional_id', '0000002')->first();
        $this->assertNotNull($miembro, 'No entró al catálogo del equipo quirúrgico.');
        $this->assertSame($doctor->id, $miembro->doctor_id, 'El anestesiólogo de la agenda no apunta a su expediente.');
    }

    /**
     * Tras aprobar, la misma pantalla recibe la solicitud ya resuelta (estado, quién y su ficha).
     * Medicos/Solicitud.vue la lee con `computed`: con una copia fija se quedaba en «pendiente» y
     * sin el enlace a la ficha hasta recargar. Aquí se cubre la mitad del servidor; la reactividad
     * del componente no tiene pruebas de frontend en este repo.
     */
    public function test_despues_de_aprobar_la_pantalla_recibe_la_solicitud_resuelta(): void
    {
        $this->post('/registro/medico', $this->solicitudMedico());
        $solicitud = CredentialRequest::first();

        $this->actingAs($this->admin)->get("/medicos/solicitudes/{$solicitud->id}")
            ->assertInertia(fn ($p) => $p->component('Medicos/Solicitud', false)
                ->where('solicitud.status', 'pendiente')->where('solicitud.doctor', null));

        $this->actingAs($this->admin)->followingRedirects()
            ->post("/medicos/solicitudes/{$solicitud->id}/aprobar")
            ->assertOk()
            ->assertInertia(fn ($p) => $p->component('Medicos/Solicitud', false)
                ->where('solicitud.id', $solicitud->id)
                ->where('solicitud.status', 'aprobada')
                ->where('solicitud.reviewer.name', $this->admin->name)
                ->where('solicitud.doctor.id', $solicitud->fresh()->doctor_id));
    }

    public function test_aprobar_a_enfermeria_no_crea_expediente_de_medico(): void
    {
        $this->post('/registro/enfermeria', [
            'name' => 'Enf. Marisol Prueba', 'email' => 'm@x.test', 'cedula_federal' => '0000003', 'acepta_aviso' => '1',
            'documentos' => [
                ['type' => 'titulo_enfermeria', 'side' => 'frente', 'file' => UploadedFile::fake()->create('t.pdf', 10, 'application/pdf')],
                ['type' => 'cedula_federal_profesional', 'side' => 'frente', 'file' => UploadedFile::fake()->create('c.pdf', 10, 'application/pdf')],
                ['type' => 'identificacion', 'side' => 'frente', 'file' => UploadedFile::fake()->image('i.jpg')],
                ['type' => 'fotografia', 'side' => null, 'file' => UploadedFile::fake()->image('f.jpg')],
            ],
        ]);
        $solicitud = CredentialRequest::first();

        $this->actingAs($this->admin)->post("/medicos/solicitudes/{$solicitud->id}/aprobar")->assertSessionHasNoErrors();

        $this->assertSame(0, Doctor::count(), 'Enfermería no lleva expediente de médico credencializado.');
        $this->assertSame(1, Nurse::count());
        $this->assertSame(Nurse::first()->id, $solicitud->fresh()->nurse_id);

        // Sus documentos se quedan en la solicitud: el catálogo de Enfermería lleva a ella
        // (botón «Documentos de su registro», 05-nov).
        \App\Models\Setting::set('quirofano_enabled', true);
        $this->actingAs($this->admin)->get('/catalogs')->assertOk()
            ->assertInertia(fn ($p) => $p->where('nurses.0.credential_request_id', $solicitud->id));
    }

    public function test_no_se_aprueba_sin_los_documentos_minimos(): void
    {
        $this->post('/registro/medico', $this->solicitudMedico(['documentos' => [
            ['type' => 'fotografia', 'side' => null, 'file' => UploadedFile::fake()->image('foto.jpg')],
        ]]));
        $solicitud = CredentialRequest::first();

        $this->actingAs($this->admin)
            ->post("/medicos/solicitudes/{$solicitud->id}/aprobar")
            ->assertSessionHasErrors('aprobar');

        $this->assertSame('pendiente', $solicitud->fresh()->status);
        $this->assertSame(0, Doctor::count(), 'Se dio de alta a alguien de quien no se vio ni la cédula.');
    }

    public function test_aprobar_no_duplica_a_un_medico_que_ya_esta_por_cedula(): void
    {
        $existente = Doctor::create(['name' => 'Dr. Sergio Prueba Soto', 'professional_id' => '1234567', 'specialty' => 'Cirugía', 'active' => true]);

        $this->post('/registro/medico', $this->solicitudMedico());
        $solicitud = CredentialRequest::first();

        $this->actingAs($this->admin)->post("/medicos/solicitudes/{$solicitud->id}/aprobar")->assertSessionHasNoErrors();

        $this->assertSame(1, Doctor::count(), 'La misma persona dos veces en el catálogo.');
        $this->assertSame($existente->id, $solicitud->fresh()->doctor_id);
        // Lo que estaba vacío se completó; lo que la clínica ya había escrito no se pisó.
        $this->assertSame('Cirugía', $existente->fresh()->specialty);
        $this->assertSame('PESS800101HCHRTR09', $existente->fresh()->curp);
    }

    public function test_rechazar_exige_motivo_y_no_toca_el_catalogo(): void
    {
        $this->post('/registro/medico', $this->solicitudMedico());
        $solicitud = CredentialRequest::first();

        $this->actingAs($this->admin)
            ->post("/medicos/solicitudes/{$solicitud->id}/rechazar", ['review_notes' => ''])
            ->assertSessionHasErrors('review_notes');

        $this->actingAs($this->admin)
            ->post("/medicos/solicitudes/{$solicitud->id}/rechazar", ['review_notes' => 'La cédula no coincide con el nombre.'])
            ->assertSessionHasNoErrors();

        $this->assertSame('rechazada', $solicitud->fresh()->status);
        $this->assertSame(0, Doctor::count());
        $this->assertTrue(AuditLog::where('action', 'CREDENTIAL_REQUEST_REJECTED')->exists());
    }

    public function test_una_solicitud_resuelta_no_se_vuelve_a_resolver(): void
    {
        $this->post('/registro/medico', $this->solicitudMedico());
        $solicitud = CredentialRequest::first();
        $this->actingAs($this->admin)->post("/medicos/solicitudes/{$solicitud->id}/aprobar");

        $this->actingAs($this->admin)
            ->post("/medicos/solicitudes/{$solicitud->id}/rechazar", ['review_notes' => 'Cambio de opinión'])
            ->assertStatus(422);

        $this->assertSame('aprobada', $solicitud->fresh()->status);
    }

    // ── Lo sensible ───────────────────────────────────────────────────────────

    public function test_los_datos_bancarios_no_viajan_sin_la_vista_correspondiente(): void
    {
        $this->post('/registro/medico', $this->solicitudMedico());
        $solicitud = CredentialRequest::first();

        // Un perfil que ve médicos pero NO tiene `medicos.bancarios`.
        $enfermeria = User::factory()->create(['role' => UserRole::ENFERMERIA, 'branch_id' => $this->branch->id]);

        $this->actingAs($enfermeria)->get("/medicos/solicitudes/{$solicitud->id}")
            ->assertOk()
            ->assertInertia(function ($page) {
                $s = $page->toArray()['props']['solicitud'];
                $this->assertArrayNotHasKey('bank_clabe', $s, 'La CLABE viaja a quien no debe verla.');
                $this->assertArrayNotHasKey('rfc', $s);
                $docs = collect($page->toArray()['props']['documentos'])->pluck('type');
                $this->assertFalse($docs->contains('caratula_bancaria'), 'La carátula bancaria se lista a quien no debe verla.');
            });

        $caratula = $solicitud->documents()->where('type', 'caratula_bancaria')->first();
        $this->actingAs($enfermeria)->get("/medicos/solicitudes/{$solicitud->id}/documentos/{$caratula->id}")->assertForbidden();
    }

    public function test_sin_sesion_no_se_ve_ninguna_solicitud(): void
    {
        $this->post('/registro/medico', $this->solicitudMedico());
        $solicitud = CredentialRequest::first();

        $this->get('/medicos/solicitudes')->assertRedirect();
        $this->get("/medicos/solicitudes/{$solicitud->id}")->assertRedirect();
    }

    // ── Listados (25-sep-2026): lo aprobado aparece donde se usa, sin duplicar ──────────

    public function test_aprobar_a_un_medico_lo_mete_al_catalogo_de_cirujanos(): void
    {
        $this->post('/registro/medico', $this->solicitudMedico());
        $solicitud = CredentialRequest::first();

        $this->actingAs($this->admin)->post("/medicos/solicitudes/{$solicitud->id}/aprobar")->assertSessionHasNoErrors();

        $doctor = Doctor::first();
        $cirujano = \App\Models\Surgeon::where('doctor_id', $doctor->id)->first();
        $this->assertNotNull($cirujano, 'El médico aprobado no aparece en Cirujanos (AgendaQX, notas Qx).');
        $this->assertSame('1234567', $cirujano->professional_id);
        $this->assertTrue((bool) $cirujano->active);
    }

    /**
     * Un médico que el catálogo ya tenía (capturado a mano o por un directorio) SIN cédula y con
     * otro formato de nombre. Datos ficticios.
     */
    private function medicoDelDirectorio(string $nombre, string $telefono): Doctor
    {
        $doctor = Doctor::create([
            'name' => $nombre, 'doctor_type' => 'especialista', 'specialty' => 'Cirugía plástica',
            'phone' => $telefono, 'active' => true,
        ]);
        \App\Models\Surgeon::create(['name' => $nombre, 'doctor_id' => $doctor->id, 'specialty' => 'Cirugía plástica', 'active' => true]);

        return $doctor;
    }

    public function test_aprobar_a_alguien_del_directorio_completa_su_expediente_sin_duplicarlo(): void
    {
        // El directorio de la clínica ya lo dio de alta SIN cédula y con otro formato de nombre.
        $this->medicoDelDirectorio('Mónica Pérez Ficticia', '555 000 1234');
        $antes = Doctor::count();
        $this->post('/registro/medico', $this->solicitudMedico(['name' => 'Dra. Monica Perez Ficticia', 'cedula_federal' => '0000011']));
        $solicitud = CredentialRequest::first();

        $this->actingAs($this->admin)->post("/medicos/solicitudes/{$solicitud->id}/aprobar")->assertSessionHasNoErrors();

        $this->assertSame($antes, Doctor::count(), 'Aprobar duplicó a una médica que ya estaba por el directorio.');
        $medica = Doctor::where('name', 'Mónica Pérez Ficticia')->firstOrFail();
        $this->assertSame('0000011', $medica->professional_id, 'La cédula de la solicitud completa el expediente.');
        $this->assertSame('555 000 1234', $medica->phone, 'Lo capturado por el directorio no se pisa.');
        $this->assertSame(1, \App\Models\Surgeon::where('doctor_id', $medica->id)->count());
    }

    public function test_un_patologo_aprobado_va_al_catalogo_de_patologos_no_al_de_cirujanos(): void
    {
        // El catálogo de patólogos ya lo tenía con el nombre corto (ficticio).
        \App\Models\Pathologist::create(['name' => 'Luis Arturo Ejemplo', 'phone' => '555 000 5678', 'active' => true]);
        $patologosAntes = \App\Models\Pathologist::count();
        $this->post('/registro/medico', $this->solicitudMedico([
            'name' => 'Luis Arturo Ejemplo Ficticio', 'specialty' => 'Anatomía patológica', 'cedula_federal' => '0000012',
        ]));
        $solicitud = CredentialRequest::first();

        $this->actingAs($this->admin)->post("/medicos/solicitudes/{$solicitud->id}/aprobar")->assertSessionHasNoErrors();

        $this->assertSame($patologosAntes, \App\Models\Pathologist::count(), 'Ya estaba como «Luis Arturo Ejemplo»: no se duplica.');
        $this->assertSame(0, \App\Models\Surgeon::where('name', 'like', '%Ejemplo Ficticio%')->count(), 'Un patólogo no opera.');
    }
}
