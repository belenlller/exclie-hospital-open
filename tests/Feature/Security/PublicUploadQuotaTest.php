<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\CredentialRequestUpload;
use App\Models\FormDraft;
use App\Models\User;
use App\Support\SubidaReservada;
use App\Support\Subidas;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Revisión de seguridad 2026-11-25 (cierre de abiertos, punto 2): SUBIDAS PÚBLICAS Y BORRADORES.
 *
 *  · La cuota se MIRABA antes de guardar y se ANOTABA después: subidas en paralelo de la misma
 *    IP o del mismo pre-registro veían la cuota vacía y pasaban todas. Ahora se revisa y se aparta
 *    en un paso (`Subidas::reservar`), y lo apartado cuenta para la siguiente aunque el primer
 *    archivo no termine de escribirse.
 *  · No había tope GLOBAL: con muchas IP se llenaba el disco hasta el piso. Ahora hay un tope
 *    diario para todas las puertas públicas juntas (`subidas.mb_por_dia_publico`).
 *  · Los borradores de formularios (autoguardado del personal y datos del pre-registro del portal)
 *    no tenían tope de tamaño ni de cantidad.
 *
 * Datos ficticios.
 */
class PublicUploadQuotaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['filesystems.uploads_disk' => 'local', 'subidas.min_libre_gb' => 0]);
    }

    private function pdf(string $nombre, int $mb): UploadedFile
    {
        return UploadedFile::fake()->create($nombre, $mb * 1024, 'application/pdf');
    }

    private function adjuntar(string $token, string $type, ?string $side, UploadedFile $file, string $ip = '10.0.0.1')
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->postJson('/registro/medico/adjunto', array_filter([
            'token' => $token, 'type' => $type, 'side' => $side, 'file' => $file,
        ], fn ($v) => $v !== null));
    }

    private function cuentaDelPortal(string $email = 'paciente@ejemplo.test'): void
    {
        $this->post('/portal/registro', [
            'first_name' => 'Paciente', 'paternal_last_name' => 'Ficticia', 'birth_date' => '1990-05-10',
            'phone_primary' => '6140000001', 'email' => $email, 'password' => 'secreta123', 'password_confirmation' => 'secreta123',
            'acepta_aviso' => true, 'acepta_datos_sensibles' => true,
        ])->assertRedirect(route('portal.home'));
    }

    // ── Reserva: lo que está «en vuelo» cuenta ──────────────────────────────────────────

    public function test_una_subida_en_vuelo_del_mismo_token_cuenta_para_la_cuota_de_la_solicitud(): void
    {
        config(['subidas.mb_por_solicitud' => 10]);
        $token = (string) Str::uuid();
        // Otra petición con el mismo token ya pasó la revisión y está escribiendo 6 MB.
        $enVuelo = Subidas::reservar($this->pdf('ine.pdf', 6), '10.0.0.2', 0, "registro:{$token}");
        $this->assertInstanceOf(SubidaReservada::class, $enVuelo);

        $r = $this->adjuntar($token, 'curriculum', null, $this->pdf('cv.pdf', 6))->assertStatus(422);
        $this->assertStringContainsString('máximo', $r->json('errors.file.0'));

        // Si la primera no se guardó, devuelve lo apartado y la siguiente ya cabe.
        $enVuelo->cancelar();
        $this->adjuntar($token, 'curriculum', null, $this->pdf('cv.pdf', 6))->assertCreated();
    }

    public function test_la_cuota_por_ip_se_aparta_antes_de_guardar(): void
    {
        config(['subidas.mb_por_ip_hora' => 10]);
        $enVuelo = Subidas::reservar($this->pdf('a.pdf', 6), '10.0.0.7');
        $this->assertInstanceOf(SubidaReservada::class, $enVuelo);

        $this->adjuntar((string) Str::uuid(), 'curriculum', null, $this->pdf('b.pdf', 6), '10.0.0.7')->assertStatus(422);
        $this->assertSame(0, CredentialRequestUpload::count());
    }

    public function test_los_bytes_en_vuelo_cuentan_para_el_piso_de_disco(): void
    {
        $libre = (int) disk_free_space(Storage::disk('local')->path(''));
        $pisoGb = max(0, intdiv($libre, 1024 ** 3) - 3);
        config(['subidas.min_libre_gb' => $pisoGb, 'subidas.mb_por_ip_hora' => 100_000, 'subidas.mb_por_dia_publico' => 100_000]);
        // Otra subida en vuelo llena el disco hasta 100 MB arriba del piso.
        $grande = new class(tempnam(sys_get_temp_dir(), 'vuelo'), 'grande.pdf') extends UploadedFile
        {
            public static int $bytes = 0;

            public function getSize(): int|false
            {
                return self::$bytes;
            }
        };
        $grande::$bytes = $libre - $pisoGb * 1024 ** 3 - 100 * 1024 ** 2;
        $this->assertInstanceOf(SubidaReservada::class, Subidas::reservar($grande, '10.0.0.3'));

        // 200 MB cabrían con el disco como está, pero no con lo que ya está en camino.
        $this->adjuntar((string) Str::uuid(), 'curriculum', null, $this->pdf('cv.pdf', 200))->assertStatus(422)
            ->assertJsonPath('errors.file.0', fn ($m) => str_contains($m, 'espacio'));
    }

    // ── Tope global diario ──────────────────────────────────────────────────────────────

    public function test_el_tope_diario_frena_a_quien_reparte_la_carga_entre_muchas_ip(): void
    {
        config(['subidas.mb_por_dia_publico' => 15, 'subidas.mb_por_ip_hora' => 100]);

        $this->adjuntar((string) Str::uuid(), 'curriculum', null, $this->pdf('a.pdf', 6), '10.1.0.1')->assertCreated();
        $this->adjuntar((string) Str::uuid(), 'curriculum', null, $this->pdf('b.pdf', 6), '10.1.0.2')->assertCreated();
        $r = $this->adjuntar((string) Str::uuid(), 'curriculum', null, $this->pdf('c.pdf', 6), '10.1.0.3')->assertStatus(422);

        $this->assertStringContainsString('Hoy ya se recibió el máximo', $r->json('errors.file.0'));
        $this->assertSame(2, CredentialRequestUpload::count());
        $this->assertCount(2, Storage::disk('local')->allFiles());
    }

    public function test_el_tope_diario_suma_el_portal_del_paciente(): void
    {
        config(['subidas.mb_por_dia_publico' => 10, 'subidas.mb_por_ip_hora' => 100]);
        $this->adjuntar((string) Str::uuid(), 'curriculum', null, $this->pdf('a.pdf', 6), '10.2.0.1')->assertCreated();
        $this->cuentaDelPortal();

        $this->withServerVariables(['REMOTE_ADDR' => '10.2.0.2'])
            ->post('/portal/estudios', ['kind' => 'imagen', 'title' => 'Ultrasonido', 'file' => $this->pdf('us.pdf', 6)], ['Accept' => 'application/json'])
            ->assertStatus(422);
    }

    public function test_sigue_trabajando_la_paciente_y_el_registro_normal(): void
    {
        $this->cuentaDelPortal();
        $this->post('/portal/estudios', ['kind' => 'imagen', 'title' => 'Mastografía', 'file' => $this->pdf('masto.pdf', 2)], ['Accept' => 'application/json'])
            ->assertCreated();

        $token = (string) Str::uuid();
        $this->adjuntar($token, 'curriculum', null, $this->pdf('cv.pdf', 2))->assertCreated();
        $this->post('/registro/medico', [
            'name' => 'Dra. Ficticia Registro', 'email' => 'ficticia@ejemplo.test', 'specialty' => 'Cirugía general',
            'cedula_federal' => 'FICT0001', 'acepta_aviso' => '1', 'token' => $token,
        ])->assertRedirect();
        $this->assertSame(1, \App\Models\CredentialRequest::count());
        $this->assertSame(1, \App\Models\CredentialRequestDocument::count());
    }

    // ── Borradores ──────────────────────────────────────────────────────────────────────

    public function test_un_borrador_del_personal_no_pasa_del_tope_de_tamano(): void
    {
        config(['subidas.borrador_max_kb' => 4]);
        $u = User::factory()->create(['role' => UserRole::MEDICO, 'active' => true]);

        $this->actingAs($u)->putJson('/drafts/expediente.nota.1', ['payload' => ['texto' => str_repeat('x', 6000)]])->assertStatus(413);
        $this->assertSame(0, FormDraft::count());

        // Sigue trabajando: el borrador normal se guarda.
        $this->actingAs($u)->putJson('/drafts/expediente.nota.1', ['payload' => ['texto' => 'Nota breve ficticia']])->assertOk();
        $this->assertSame(1, FormDraft::count());
    }

    public function test_cada_usuario_conserva_solo_sus_borradores_mas_recientes(): void
    {
        config(['subidas.borradores_por_usuario' => 3]);
        $u = User::factory()->create(['role' => UserRole::MEDICO, 'active' => true]);
        $otro = User::factory()->create(['role' => UserRole::MEDICO, 'active' => true]);
        FormDraft::create(['user_id' => $otro->id, 'form_key' => 'interpretacion', 'payload' => ['a' => 1]]);

        foreach ([1, 2, 3, 4, 5] as $i) {
            $this->travel(1)->minutes();
            $this->actingAs($u)->putJson("/drafts/expediente.nota.{$i}", ['payload' => ['n' => $i]])->assertOk();
        }

        $this->assertSame(['expediente.nota.3', 'expediente.nota.4', 'expediente.nota.5'],
            FormDraft::where('user_id', $u->id)->orderBy('form_key')->pluck('form_key')->all());
        $this->assertSame(1, FormDraft::where('user_id', $otro->id)->count(), 'el tope es por usuario');
    }

    public function test_la_clave_del_borrador_es_corta_y_de_formulario(): void
    {
        $u = User::factory()->create(['role' => UserRole::MEDICO, 'active' => true]);

        $this->actingAs($u)->putJson('/drafts/'.str_repeat('a', 300), ['payload' => ['n' => 1]])->assertNotFound();
        $this->assertSame(0, FormDraft::count());
    }

    public function test_el_cuestionario_del_portal_no_pasa_del_tope(): void
    {
        config(['subidas.borrador_max_kb' => 4]);
        $this->cuentaDelPortal();
        $campo = array_key_first(\App\Models\PatientRegistration::QUESTIONNAIRE);

        $this->put('/portal/mis-datos', ['questionnaire' => [$campo => str_repeat('x', 6000)]])->assertSessionHasErrors('questionnaire');
        $this->assertSame([], array_filter((array) \App\Models\PatientRegistration::first()->questionnaire));

        // Sigue trabajando: una respuesta normal se guarda.
        $this->put('/portal/mis-datos', ['questionnaire' => [$campo => 'Respuesta breve ficticia']])->assertSessionHasNoErrors();
    }
}
