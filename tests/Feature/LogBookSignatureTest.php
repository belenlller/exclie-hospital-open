<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AccessProfile;
use App\Models\AuditLog;
use App\Models\LogArea;
use App\Models\LogEntry;
use App\Models\LogEntryNote;
use App\Models\LogEntrySignature;
use App\Models\Setting;
use App\Models\User;
use App\Models\UserViewOverride;
use App\Support\ProfileGates;
use App\Support\ViewRegistry;
use Database\Seeders\AccessProfileSeeder;
use Database\Seeders\LogAreaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * BITÁCORAS — CATÁLOGO COMPLETO, REVISIÓN DE LA JEFATURA Y FIRMA DIGITAL.
 *
 * Decisiones del responsable del producto del 2026-08-29 que este archivo amarra, en el orden en que se
 * romperían si alguien las reinterpreta:
 *
 *  1. TODA bitácora se captura A CRITERIO de quien la llena. No hay obligación por turno.
 *     Aquí eso se prueba EN NEGATIVO: una bitácora sin revisar, sin firmar y sin complementar
 *     se guarda, se lista y se imprime igual. Si algún día alguien mete un candado de
 *     «turno pendiente», estos casos lo delatan.
 *  2. La JEFATURA revisa y COMPLEMENTA. Complementar es AGREGAR: el texto del capturista
 *     tiene que seguir ahí, palabra por palabra, y tiene que verse quién agregó qué y cuándo.
 *  3. La firma es de MÉDICO y JEFATURA, DIGITAL, y registra QUIÉN, CUÁNDO y SOBRE QUÉ. Lo
 *     que hace que valga algo es lo último: si alguien modifica la bitácora después, la firma
 *     queda marcada NO VIGENTE — y NO se borra. Corregir se hace agregando una nota posterior,
 *     el mismo criterio de inmutabilidad de las checadas de personal y de la NOM-004.
 *  4. El impreso sale con el membrete de la casa (`ClinicIdentity`, fuente única) y las
 *     firmas al pie. Sin renglones para rubricar a mano: la firma es digital y ya va dentro.
 */
class LogBookSignatureTest extends TestCase
{
    use RefreshDatabase;

    private static int $seq = 0;

    private int $branchId;

    private LogArea $quirofano;

    protected function setUp(): void
    {
        parent::setUp();

        // `Setting` memoiza la tabla por PROCESO (propiedad static): con RefreshDatabase la
        // BD se revierte pero el cache no, y ViewAccess/ClinicIdentity partirían de otro caso.
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setAccessible(true);
        $prop->setValue(null, null);

        $this->branchId = DB::table('branches')->insertGetId([
            'name' => 'Unidad de Prueba', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->quirofano = LogArea::create(['name' => 'Quirófano', 'sort' => 10, 'active' => true, 'provisional' => true]);
    }

    private function user(UserRole $role): User
    {
        return User::forceCreate([
            'name' => 'Test '.$role->name.' '.(++self::$seq),
            'email' => 'firma'.self::$seq.'@test.local',
            'password' => bcrypt('secret'),
            'role' => $role,
            'branch_id' => $this->branchId,
            'active' => true,
        ]);
    }

    /** La JEFATURA: mismo rol ENFERMERIA + la capacidad `scope.bitacoras_todas` por persona. */
    private function jefatura(): User
    {
        $jefa = $this->user(UserRole::ENFERMERIA);
        UserViewOverride::create([
            'user_id' => $jefa->id, 'view_key' => 'scope.bitacoras_todas',
            'capability' => 'ver', 'enabled' => true,
        ]);

        return $jefa;
    }

    /** Bitácora ya capturada por enfermería, lista para revisar/firmar. */
    private function bitacora(array $extra = []): LogEntry
    {
        return LogEntry::create(array_merge([
            'log_area_id' => $this->quirofano->id,
            'logged_at' => '2026-08-29 07:30:00',
            'shift' => 'Matutino',
            'title' => 'Recepción de turno',
            'content' => 'Sala 1 lista. Se reporta fuga en la manguera de aspiración.',
            'created_by' => $this->user(UserRole::ENFERMERIA)->id,
        ], $extra));
    }

    private function firmar(User $quien, LogEntry $e, string $rol)
    {
        return $this->actingAs($quien)->post("/bitacoras/{$e->id}/firma", ['role' => $rol]);
    }

    // ── A. El catálogo completo de áreas ─────────────────────────────────────

    public function test_el_seeder_completa_el_catalogo_con_las_areas_que_faltaban(): void
    {
        LogArea::query()->delete();
        (new LogAreaSeeder)->run();

        // Las ocho que el responsable del producto pidió agregar el 2026-08-29, cada una con su POR QUÉ visible.
        $esperadas = [
            'Esterilización (CEYE)' => 'autoclave',
            'Limpieza y desinfección' => 'quirófano',
            'Farmacia / medicamentos controlados' => 'farmacia',
            'RPBI' => 'biológico-infecciosos',
            'Anestesia' => 'gases medicinales',
            'Temperaturas' => 'refrigeradores',
            'Incidentes y eventos adversos' => 'centinela',
            'Capacitación del personal' => 'constancias',
        ];

        foreach ($esperadas as $nombre => $pista) {
            $area = LogArea::where('name', $nombre)->first();
            $this->assertNotNull($area, "Falta el área «{$nombre}» en el catálogo.");
            $this->assertNotEmpty(
                $area->description,
                "El área «{$nombre}» no dice POR QUÉ existe: la descripción se ve en la pantalla.",
            );
            $this->assertStringContainsString($pista, mb_strtolower($area->description));
            // Provisional: la clasificación oficial la siguen dando enfermería y biomédica.
            $this->assertTrue($area->provisional, "«{$nombre}» debe nacer marcada como provisional.");
        }

        // Y las cinco del arranque siguen ahí: completar el catálogo no es rehacerlo.
        foreach (['Quirófano', 'Recuperación', 'Hospitalización', 'Almacén', 'Biomédica'] as $vieja) {
            $this->assertSame(1, LogArea::where('name', $vieja)->count());
        }

        $this->assertSame(13, LogArea::count());
    }

    public function test_el_seeder_no_pisa_un_renombre_de_las_areas_nuevas(): void
    {
        LogArea::query()->delete();
        (new LogAreaSeeder)->run();

        // La clínica confirma «RPBI» y la renombra como la nombra su gente.
        $rpbi = LogArea::where('name', 'RPBI')->firstOrFail();
        $rpbi->update([
            'name' => 'Manejo de RPBI',
            'description' => 'Lo que dice enfermería, no lo que supuso el sistema.',
            'provisional' => false,
        ]);

        // Y el seeder vuelve a correr (DatabaseSeeder lo llama sin condiciones).
        (new LogAreaSeeder)->run();

        $rpbi->refresh();
        $this->assertSame('Manejo de RPBI', $rpbi->name, 'El seeder pisó un renombre de la clínica.');
        $this->assertFalse($rpbi->provisional, 'El seeder revirtió una confirmación de enfermería.');
        $this->assertSame(
            'Lo que dice enfermería, no lo que supuso el sistema.',
            $rpbi->description,
            'El seeder pisó la descripción que capturó la clínica.',
        );
        // Idempotente POR LÍNEA: lo que no se tocó no se duplica.
        $this->assertSame(1, LogArea::where('name', 'Temperaturas')->count());
    }

    // ── B. Revisión y complementos: agregar, nunca borrar lo ajeno ───────────

    public function test_la_jefatura_complementa_sin_borrar_lo_del_capturista_y_queda_el_rastro_de_ambos(): void
    {
        $capturista = $this->user(UserRole::ENFERMERIA);
        $entrada = $this->bitacora(['created_by' => $capturista->id]);
        $textoOriginal = $entrada->content;

        $jefa = $this->jefatura();
        $this->actingAs($jefa)->post("/bitacoras/{$entrada->id}/complemento", [
            'body' => 'Se avisó a biomédica a las 08:10. Se sustituyó la manguera.',
        ])->assertRedirect();

        // 1. El texto del capturista sigue intacto, palabra por palabra.
        $this->assertSame($textoOriginal, $entrada->fresh()->content, 'Complementar PISÓ el texto del capturista.');

        // 2. Lo agregado es una fila aparte, con su autor y su hora.
        $nota = $entrada->fresh()->notes()->firstOrFail();
        $this->assertSame(LogEntryNote::KIND_COMPLEMENTO, $nota->kind);
        $this->assertSame($jefa->id, $nota->author_id);
        // El nombre se congela al escribir: el rastro sobrevive a la baja de la persona.
        $this->assertSame($jefa->name, $nota->author_name);
        $this->assertNotNull($nota->created_at);

        // 3. RASTRO DE AMBOS: la pantalla muestra quién capturó y quién agregó qué.
        $this->actingAs($jefa)->get('/bitacoras')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p
                ->component('LogBook', false)
                ->where('entries.data.0.author', $capturista->name)
                ->where('entries.data.0.content', $textoOriginal)
                ->has('entries.data.0.notes', 1)
                ->where('entries.data.0.notes.0.author', $jefa->name)
                ->where('entries.data.0.notes.0.body', 'Se avisó a biomédica a las 08:10. Se sustituyó la manguera.')
                ->where('entries.data.0.notes.0.kind', 'complemento')
            );

        // 4. Y el rastro es APPEND-ONLY: no hay ruta para editar ni borrar un complemento.
        //    Corregir se hace agregando, nunca reescribiendo (mismo criterio NOM-004).
        foreach (Route::getRoutes() as $r) {
            if (str_contains($r->uri(), 'complemento')) {
                $this->assertSame(
                    ['POST'],
                    array_values(array_diff($r->methods(), ['HEAD'])),
                    'Un complemento solo se agrega: '.$r->uri().' expone '.implode(',', $r->methods()),
                );
            }
        }
    }

    public function test_complementar_y_revisar_son_de_la_jefatura_no_de_quien_captura(): void
    {
        $entrada = $this->bitacora();

        // Enfermera CON ámbito en el área: captura ahí, pero no complementa ni revisa.
        $enfermera = $this->user(UserRole::ENFERMERIA);
        $enfermera->logAreas()->sync([$this->quirofano->id]);
        $this->assertTrue($enfermera->canWriteLogArea($this->quirofano));

        $this->actingAs($enfermera)->post("/bitacoras/{$entrada->id}/complemento", ['body' => 'Yo agrego'])
            ->assertForbidden();
        $this->actingAs($enfermera)->put("/bitacoras/{$entrada->id}/revision", ['reviewed' => true])
            ->assertForbidden();

        $this->assertSame(0, LogEntryNote::count());
        $this->assertNull($entrada->fresh()->reviewed_at);
    }

    public function test_la_revision_es_un_estado_y_no_un_candado(): void
    {
        $entrada = $this->bitacora();
        $jefa = $this->jefatura();

        // Sin revisar, la bitácora YA sirve: se lee y se imprime. Es la decisión 1 de
        // el responsable del producto — la captura es a criterio y nada queda bloqueado por no revisarse.
        $this->assertNull($entrada->reviewed_at);
        $this->actingAs($jefa)->get('/bitacoras')->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p->has('entries.data', 1));
        $this->actingAs($jefa)->get('/bitacoras/impreso')->assertOk();

        // Marcar revisada deja QUIÉN y CUÁNDO.
        $this->actingAs($jefa)->put("/bitacoras/{$entrada->id}/revision", ['reviewed' => true])->assertRedirect();
        $entrada->refresh();
        $this->assertNotNull($entrada->reviewed_at);
        $this->assertSame($jefa->id, $entrada->reviewed_by);

        // Y se puede quitar: marcarla por error no debería costar una nota jurada.
        $this->actingAs($jefa)->put("/bitacoras/{$entrada->id}/revision", ['reviewed' => false])->assertRedirect();
        $entrada->refresh();
        $this->assertNull($entrada->reviewed_at);
        $this->assertNull($entrada->reviewed_by);
    }

    // ── C. Firma digital: quién, cuándo y SOBRE QUÉ ─────────────────────────

    public function test_firmar_registra_quien_cuando_y_sobre_que_contenido(): void
    {
        $entrada = $this->bitacora();
        $jefa = $this->jefatura();

        $this->firmar($jefa, $entrada, LogEntrySignature::ROLE_JEFATURA)->assertRedirect();

        $firma = $entrada->fresh()->signatures()->firstOrFail();

        // QUIÉN — el usuario y su nombre congelado (sobrevive a una baja o a un renombre).
        $this->assertSame($jefa->id, $firma->user_id);
        $this->assertSame($jefa->name, $firma->signer_name);
        $this->assertSame(LogEntrySignature::ROLE_JEFATURA, $firma->role);

        // CUÁNDO.
        $this->assertNotNull($firma->signed_at);

        // SOBRE QUÉ — las dos salidas, y las dos importan:
        //  · el CONTENIDO congelado responde «¿qué decía?» (lo que se muestra en una revisión);
        //  · el HASH responde «¿sigue diciendo lo mismo?» sin tener que comparar textos.
        $this->assertSame($entrada->fresh()->canonicalContent(), $firma->signed_content);
        $this->assertSame(64, strlen($firma->content_hash), 'El hash debe ser un sha256 hexadecimal.');
        $this->assertSame(hash('sha256', $firma->signed_content), $firma->content_hash);
        $this->assertStringContainsString('Se reporta fuga en la manguera de aspiración.', $firma->signed_content);
        $this->assertTrue($firma->isCurrent($entrada->fresh()));

        // Y queda en la bitácora de auditoría: una firma es un acto, no un campo.
        $this->assertSame(1, AuditLog::where('action', 'LOGBOOK_SIGNED')->count());
    }

    public function test_modificar_una_bitacora_firmada_deja_la_firma_no_vigente_y_no_la_borra(): void
    {
        $entrada = $this->bitacora();
        $jefa = $this->jefatura();
        $medico = $this->user(UserRole::MEDICO);

        $this->firmar($jefa, $entrada, LogEntrySignature::ROLE_JEFATURA)->assertRedirect();
        $this->firmar($medico, $entrada, LogEntrySignature::ROLE_MEDICO)->assertRedirect();
        $this->assertSame(2, $entrada->fresh()->signatures()->count());

        // Alguien con permiso de edición y ámbito corrige el texto DESPUÉS de firmada.
        $admin = $this->user(UserRole::ADMIN);
        $this->actingAs($admin)->put("/bitacoras/{$entrada->id}", [
            'log_area_id' => $this->quirofano->id,
            'logged_at' => '2026-08-29T07:30',
            'shift' => 'Matutino',
            'title' => 'Recepción de turno',
            'content' => 'Sala 1 lista. SIN NOVEDADES.',
        ])->assertRedirect();

        // 1. LAS FIRMAS SIGUEN AHÍ. No se borran: son constancia de que ese día se firmó otra cosa.
        $entrada = $entrada->fresh();
        $this->assertSame(2, $entrada->signatures()->count(), 'Una firma NO se borra al editar.');

        // 2. Y quedan marcadas NO VIGENTES: el hash ya no cuadra con lo que la bitácora dice.
        foreach ($entrada->signatures as $firma) {
            $this->assertFalse($firma->isCurrent($entrada), 'La firma debió quedar NO VIGENTE.');
            // El texto firmado se conserva: es lo que hay que poder mostrar en una revisión.
            $this->assertStringContainsString('fuga en la manguera', $firma->signed_content);
        }

        // 3. La pantalla lo grita, no lo esconde.
        $this->actingAs($jefa)->get('/bitacoras')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p
                ->has('entries.data.0.signatures', 2)
                ->where('entries.data.0.signatures.0.current', false)
                ->where('entries.data.0.signatures.1.current', false)
                ->where('entries.data.0.signed', true)
            );

        // 4. Y el hecho queda en la bitácora de auditoría con quién lo hizo.
        $this->assertSame(1, AuditLog::where('action', 'LOGBOOK_SIGNED_ENTRY_EDITED')->where('user_id', $admin->id)->count());

        // 5. Se puede volver a firmar el texto NUEVO: eso agrega un renglón, no pisa el viejo.
        $this->firmar($jefa, $entrada, LogEntrySignature::ROLE_JEFATURA)->assertRedirect();
        $entrada = $entrada->fresh();
        $this->assertSame(3, $entrada->signatures()->count());
        $this->assertTrue($entrada->hasCurrentSignature(LogEntrySignature::ROLE_JEFATURA));
        // La primera sigue no vigente y sigue guardando lo que se firmó aquel día.
        $this->assertFalse($entrada->signatures->first()->isCurrent($entrada));
    }

    public function test_renombrar_el_area_no_invalida_las_firmas(): void
    {
        $entrada = $this->bitacora();
        $jefa = $this->jefatura();
        $this->firmar($jefa, $entrada, LogEntrySignature::ROLE_JEFATURA)->assertRedirect();

        // El catálogo de áreas es EDITABLE y provisional: que enfermería confirme el nombre
        // definitivo es el flujo previsto del módulo. Si eso invalidara todas las firmas de
        // la casa, la clínica no volvería a corregir un nombre nunca.
        $this->quirofano->update(['name' => 'Quirófano central', 'provisional' => false]);

        $this->assertTrue(
            $entrada->fresh()->hasCurrentSignature(LogEntrySignature::ROLE_JEFATURA),
            'Renombrar el ÁREA no cambia lo que la bitácora afirma: la firma sigue vigente.',
        );
    }

    public function test_una_nota_posterior_no_invalida_la_firma_y_queda_etiquetada_como_posterior(): void
    {
        $entrada = $this->bitacora();
        $jefa = $this->jefatura();
        $this->firmar($jefa, $entrada, LogEntrySignature::ROLE_JEFATURA)->assertRedirect();

        // «La firma no se borra, y si hay que corregir se agrega una nota posterior.» Si esa
        // nota invalidara la firma, el mecanismo de corrección de la casa sería inservible.
        $this->actingAs($jefa)->post("/bitacoras/{$entrada->id}/complemento", [
            'body' => 'Aclaración: la fuga fue en la manguera de la sala 2, no de la 1.',
        ])->assertRedirect();

        $entrada = $entrada->fresh();
        $this->assertTrue($entrada->hasCurrentSignature(LogEntrySignature::ROLE_JEFATURA));

        // Y el SERVIDOR la etiqueta como posterior a la firma: el `kind` no lo elige el
        // formulario, lo decide el hecho, así que la etiqueta no puede mentir.
        $nota = $entrada->notes()->firstOrFail();
        $this->assertSame(LogEntryNote::KIND_ACLARACION, $nota->kind);
        $this->assertTrue($nota->isAclaracion());
    }

    public function test_una_bitacora_firmada_no_se_borra_ni_pierde_adjuntos(): void
    {
        Storage::fake(config('filesystems.uploads_disk', 'local'));
        $admin = $this->user(UserRole::ADMIN);

        $this->actingAs($admin)->post('/bitacoras', [
            'log_area_id' => $this->quirofano->id,
            'logged_at' => '2026-08-29T07:30',
            'content' => 'Con evidencia adjunta.',
            'files' => [UploadedFile::fake()->create('reporte.pdf', 20, 'application/pdf')],
        ])->assertRedirect();

        $entrada = LogEntry::firstOrFail();
        $adjunto = $entrada->attachments()->firstOrFail();

        $this->firmar($this->jefatura(), $entrada, LogEntrySignature::ROLE_JEFATURA)->assertRedirect();

        // Ni el administrador borra una bitácora firmada: es registro con valor probatorio
        // ante verificación sanitaria. Si está mal, se agrega una nota posterior.
        $this->actingAs($admin)->delete("/bitacoras/{$entrada->id}")->assertForbidden();
        $this->assertNotNull(LogEntry::find($entrada->id));

        // Y sus adjuntos son parte de lo firmado: tampoco se retiran.
        $this->actingAs($admin)->delete("/bitacoras/adjuntos/{$adjunto->id}")->assertForbidden();
        $this->assertSame(1, $entrada->fresh()->attachments()->count());
        Storage::disk(config('filesystems.uploads_disk', 'local'))->assertExists($adjunto->file_path);
    }

    public function test_no_existe_ninguna_ruta_para_borrar_una_firma(): void
    {
        // ⚠️ Esta prueba defiende una AUSENCIA. La firma es el registro con valor probatorio
        // del módulo: si mañana alguien agrega un `destroy` «para corregir un error», el
        // mecanismo de corrección de la casa (agregar una nota posterior) deja de tener
        // sentido y el histórico se vuelve borrable.
        foreach (Route::getRoutes() as $r) {
            if (! str_contains($r->uri(), 'firma')) {
                continue;
            }
            // Ajustes de la e.firma del médico (datos profesionales y certificado), no firmas
            // emitidas: los documentos firmados son inmutables y los defiende tests/Feature/Compliance.
            if (str_starts_with($r->uri(), 'configuracion/efirma')) {
                continue;
            }
            $metodos = array_values(array_diff($r->methods(), ['HEAD']));
            $this->assertNotContains('DELETE', $metodos, 'Apareció una ruta para BORRAR firmas: '.$r->uri());
            $this->assertNotContains('PUT', $metodos, 'Apareció una ruta para REESCRIBIR firmas: '.$r->uri());
            $this->assertNotContains('PATCH', $metodos, 'Apareció una ruta para REESCRIBIR firmas: '.$r->uri());
        }
    }

    public function test_no_se_firma_dos_veces_lo_mismo(): void
    {
        $entrada = $this->bitacora();
        $jefa = $this->jefatura();

        $this->firmar($jefa, $entrada, LogEntrySignature::ROLE_JEFATURA)->assertRedirect();
        $this->firmar($jefa, $entrada, LogEntrySignature::ROLE_JEFATURA)
            ->assertSessionHasErrors('role');

        $this->assertSame(1, $entrada->fresh()->signatures()->count());
    }

    // ── D. Permisos por perfil: quién captura, quién complementa, quién firma ─

    public function test_los_tres_permisos_son_de_tres_personas_distintas(): void
    {
        $entrada = $this->bitacora();
        $jefa = $this->jefatura();
        $medico = $this->user(UserRole::MEDICO);

        // La JEFATURA firma por enfermería… y NO por el médico. Su capacidad es la jefatura.
        $this->assertTrue($jefa->canSignLogEntryAs(LogEntrySignature::ROLE_JEFATURA));
        $this->assertFalse($jefa->canSignLogEntryAs(LogEntrySignature::ROLE_MEDICO));
        $this->firmar($jefa, $entrada, LogEntrySignature::ROLE_MEDICO)->assertForbidden();

        // El MÉDICO firma su parte… y no la de enfermería, ni complementa, ni revisa: quien
        // lleva la bitácora del turno es enfermería.
        $this->assertTrue($medico->canSignLogEntryAs(LogEntrySignature::ROLE_MEDICO));
        $this->assertFalse($medico->canSignLogEntryAs(LogEntrySignature::ROLE_JEFATURA));
        $this->firmar($medico, $entrada, LogEntrySignature::ROLE_JEFATURA)->assertForbidden();
        $this->actingAs($medico)->post("/bitacoras/{$entrada->id}/complemento", ['body' => 'x'])->assertForbidden();
        $this->firmar($medico, $entrada, LogEntrySignature::ROLE_MEDICO)->assertRedirect();

        // Y quien CAPTURA no firma ninguna de las dos.
        $enfermera = $this->user(UserRole::ENFERMERIA);
        $enfermera->logAreas()->sync([$this->quirofano->id]);
        $otra = $this->bitacora();
        $this->firmar($enfermera, $otra, LogEntrySignature::ROLE_MEDICO)->assertForbidden();
        $this->firmar($enfermera, $otra, LogEntrySignature::ROLE_JEFATURA)->assertForbidden();

        $this->assertSame(1, LogEntrySignature::count());

        // Un rol inventado no firma nada: mundo cerrado.
        $this->assertFalse($jefa->canSignLogEntryAs('director'));
        $this->actingAs($jefa)->post("/bitacoras/{$otra->id}/firma", ['role' => 'director'])
            ->assertSessionHasErrors('role');
    }

    public function test_la_firma_del_medico_es_una_capacidad_del_perfil_no_un_rol_quemado(): void
    {
        // 1. Existe como llave del registro de vistas, y es de solo VER (firmar no se
        //    «crea» ni se «elimina»: se tiene o no se tiene).
        $this->assertContains('firma.bitacoras_medico', ViewRegistry::keys());
        $this->assertSame(['ver'], ViewRegistry::capsFor('firma.bitacoras_medico'));

        // 2. NO es `sensitive`: si lo fuera, el override no podría OTORGARLA y la clínica no
        //    podría decidir quién firma por la parte médica.
        $this->assertArrayNotHasKey('sensitive', ViewRegistry::byKey()['firma.bitacoras_medico']);

        // 3. Y el gate se responde por PERFIL, no por rol: si faltara en el mapa, el gate
        //    nacería huérfano y negaría para todo el que tiene perfil.
        $this->assertArrayHasKey('firmar-bitacora-medico', ProfileGates::MAP);
        $this->assertSame(['firma.bitacoras_medico', 'ver'], ProfileGates::MAP['firmar-bitacora-medico']);

        // 4. El perfil sembrado de MÉDICO la trae: es quien firma por la parte médica.
        $this->seed(AccessProfileSeeder::class);
        $perfilMedico = AccessProfile::where('slug', 'medico')->firstOrFail();
        $this->assertSame(
            1,
            $perfilMedico->capabilities()->where('view_key', 'firma.bitacoras_medico')->where('enabled', true)->count(),
        );

        $medicoConPerfil = $this->user(UserRole::MEDICO);
        $medicoConPerfil->update(['access_profile_id' => $perfilMedico->id]);
        $this->assertTrue($medicoConPerfil->fresh()->canSignLogEntryAs(LogEntrySignature::ROLE_MEDICO));

        // Y el de ADMISIÓN no: el mostrador no firma bitácoras de quirófano.
        $perfilAdmision = AccessProfile::where('slug', 'admision')->firstOrFail();
        $admision = $this->user(UserRole::RECEPCION);
        $admision->update(['access_profile_id' => $perfilAdmision->id]);
        $this->assertFalse($admision->fresh()->canSignLogEntryAs(LogEntrySignature::ROLE_MEDICO));
    }

    // ── E. El impreso: membretado y con las firmas al pie ───────────────────

    public function test_el_impreso_sale_membretado_con_las_firmas_al_pie(): void
    {
        // La identidad se captura en Configuración; ni un dato de marca en el código.
        Setting::set('company_name', 'Clínica de Prueba S.C.');
        Setting::set('company_license', 'LIC-TEST-0001');

        $entrada = $this->bitacora();
        $jefa = $this->jefatura();
        $medico = $this->user(UserRole::MEDICO);

        $this->actingAs($jefa)->post("/bitacoras/{$entrada->id}/complemento", [
            'body' => 'Complemento de la jefatura para el impreso.',
        ])->assertRedirect();
        $this->firmar($jefa, $entrada, LogEntrySignature::ROLE_JEFATURA)->assertRedirect();
        $this->firmar($medico, $entrada, LogEntrySignature::ROLE_MEDICO)->assertRedirect();

        $r = $this->actingAs($jefa)->get('/bitacoras/impreso?area='.$this->quirofano->id.'&from=2026-08-01&to=2026-08-31');
        $r->assertOk();
        $html = $r->getContent();

        // MEMBRETE de la casa (fuente única ClinicIdentity).
        $this->assertStringContainsString('Clínica de Prueba S.C.', $html);
        $this->assertStringContainsString('LIC-TEST-0001', $html);
        // Encabezado del documento: área y periodo.
        $this->assertStringContainsString('Quirófano', $html);
        $this->assertStringContainsString('01/08/2026', $html);
        $this->assertStringContainsString('31/08/2026', $html);
        // El contenido y el complemento, distinguibles.
        $this->assertStringContainsString('Se reporta fuga en la manguera de aspiración.', $html);
        $this->assertStringContainsString('Complemento de la jefatura para el impreso.', $html);
        // LAS FIRMAS AL PIE: quién, cuándo y con qué huella; y vigentes.
        $this->assertStringContainsString('Firmas del periodo', $html);
        $this->assertStringContainsString($jefa->name, $html);
        $this->assertStringContainsString($medico->name, $html);
        $this->assertStringContainsString('Jefatura de enfermería', $html);
        $this->assertStringContainsString('VIGENTE', $html);
        // Ninguna firma quedó desfasada: nadie tocó la bitácora después de firmarla.
        $this->assertStringNotContainsString('se modificó después de firmarse', $html);
        // La firma es DIGITAL: el impreso NO trae renglones para rubricar a mano
        // (`.sig-line` es la utilidad compartida de `print.layout` para eso).
        $this->assertStringNotContainsString('class="sig-line"', $html);

        // Imprimir es un documento que SALE del sistema: deja rastro.
        $this->assertSame(1, AuditLog::where('action', 'LOGBOOK_PRINT')->count());
    }

    public function test_el_impreso_delata_una_firma_que_ya_no_corresponde(): void
    {
        Setting::set('company_name', 'Clínica de Prueba S.C.');

        $entrada = $this->bitacora();
        $jefa = $this->jefatura();
        $this->firmar($jefa, $entrada, LogEntrySignature::ROLE_JEFATURA)->assertRedirect();

        $this->actingAs($this->user(UserRole::ADMIN))->put("/bitacoras/{$entrada->id}", [
            'log_area_id' => $this->quirofano->id,
            'logged_at' => '2026-08-29T07:30',
            'content' => 'Texto cambiado después de firmar.',
        ])->assertRedirect();

        $html = $this->actingAs($jefa)->get('/bitacoras/impreso?from=2026-08-01&to=2026-08-31')
            ->assertOk()->getContent();

        // El valor de este papel está en que diga la verdad sobre sí mismo.
        $this->assertStringContainsString('NO VIGENTE', $html);
        $this->assertStringContainsString('se modificó después de firmarse', $html);
    }

    public function test_el_impreso_respeta_el_ultimo_dia_del_periodo(): void
    {
        Setting::set('company_name', 'Clínica de Prueba S.C.');

        // `logged_at` es DATETIME: un `<=` contra la fecha pelada se come el último día.
        $this->bitacora(['logged_at' => '2026-08-31 23:45:00', 'content' => 'Cierre del mes']);
        $this->bitacora(['logged_at' => '2026-09-01 06:00:00', 'content' => 'Fuera del periodo']);

        $html = $this->actingAs($this->user(UserRole::ADMIN))
            ->get('/bitacoras/impreso?from=2026-08-01&to=2026-08-31')->assertOk()->getContent();

        $this->assertStringContainsString('Cierre del mes', $html);
        $this->assertStringNotContainsString('Fuera del periodo', $html);
    }

    // ── F. La pantalla y el backend no se separan ───────────────────────────

    public function test_la_pantalla_declara_y_usa_lo_nuevo(): void
    {
        // Lección cara de Inventarios: el backend responde perfecto mientras la pantalla
        // llama a funciones que no existen. Ninguna prueba de backend ve eso; ésta lee el .vue.
        $vue = file_get_contents(resource_path('js/Pages/LogBook.vue'));
        $corte = strpos($vue, '<template>');
        $this->assertNotFalse($corte);
        $script = substr($vue, 0, $corte);
        $template = substr($vue, $corte);

        foreach (['esJefatura', 'puedeFirmarMedico'] as $prop) {
            $this->assertMatchesRegularExpression(
                '/^\s{2}'.$prop.':\s*\{/m',
                $script,
                "LogBook.vue no declara el prop `{$prop}`: llega del backend y se tira.",
            );
        }

        foreach (['abrirComplemento', 'guardarComplemento', 'alternarRevision', 'firmar', 'firmaVigente', 'puedeFirmar', 'imprimir'] as $helper) {
            $this->assertStringContainsString($helper, $template, "La plantilla dejó de usar `{$helper}`.");
            $this->assertMatchesRegularExpression(
                '/^const '.$helper.'\s*=/m',
                $script,
                "LogBook.vue llama a `{$helper}` en la plantilla y no lo define en el script.",
            );
        }

        // El impreso se alcanza DESDE la pantalla: una salida sin puerta no se usa.
        $this->assertMatchesRegularExpression('/^const urlImpreso\s*=/m', $script);
        $this->assertStringContainsString('/bitacoras/impreso', $script);

        // La descripción de cada área se VE (por qué existe cada bitácora), no solo en un
        // `title` que hay que descubrir con el mouse.
        $this->assertStringContainsString('areaActual.description', $template);
        $this->assertStringContainsString('¿Qué se anota en cada área?', $template);

        // Y la pantalla distingue una firma vigente de una que ya no lo es.
        $this->assertStringContainsString('NO VIGENTE', $template);
    }
}
