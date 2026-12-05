<?php

namespace Tests\Feature\Security;

use App\Models\AuditLog;
use App\Models\Interpretation;
use App\Models\Patient;
use App\Models\ResultToken;
use App\Models\Study;
use App\Models\StudyType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * M6 (revisión de seguridad 2026-11-23): EL SEGUNDO FACTOR DEL PORTAL NO SE REINICIA AL REABRIR EL
 * ENLACE.
 *
 * Los intentos fallidos de la fecha de nacimiento vivían en la sesión y `accessByToken` los ponía
 * en cero: con el enlace en la mano, cinco intentos cada vez que se abría. El diseño del enlace es
 * reutilizable dentro de su vigencia (QR impreso, correo que cita la caducidad, `issueFor` que
 * reutiliza el vigente) y eso se conserva para la paciente; lo que cambia es que el contador vive
 * en el enlace y, al agotarse, el enlace deja de servir.
 */
class ResultPortalAttemptsTest extends TestCase
{
    use RefreshDatabase;

    private const NACIMIENTO = '1990-05-04';

    private function estudioAprobado(): Study
    {
        $study = Study::factory()
            ->for(Patient::factory()->state(['birth_date' => self::NACIMIENTO, 'email' => 'paciente@ejemplo.test']))
            ->create(['status' => 11]);

        $medico = User::factory()->create(['active' => true]);
        Interpretation::create([
            'study_id' => $study->id,
            'study_type_id' => StudyType::factory()->create()->id,
            'user_id' => $medico->id,
            'text' => 'Hallazgos ficticios.', 'is_current' => true, 'version' => 1,
            'status' => 11, 'approved_at' => now(), 'approved_by' => $medico->id,
        ]);

        return $study->fresh();
    }

    private function fallar(int $veces): void
    {
        for ($i = 0; $i < $veces; $i++) {
            $this->post('/resultados/verificar', ['birth_date' => '1980-01-01']);
        }
    }

    public function test_reabrir_el_enlace_no_da_intentos_nuevos(): void
    {
        $token = ResultToken::issueFor($this->estudioAprobado());

        $this->get("/resultados/ver/{$token->token}")->assertRedirect('/resultados/verificar');
        $this->fallar(3);

        // Se vuelve a abrir el mismo enlace (otra pestaña, o el QR otra vez).
        $this->get("/resultados/ver/{$token->token}")->assertRedirect('/resultados/verificar');
        $this->fallar(1);
        // El quinto fallo en total agota el enlace aunque en esta «apertura» sea el segundo.
        $this->post('/resultados/verificar', ['birth_date' => '1980-01-01'])->assertRedirect('/resultados');

        $this->assertSame(5, $token->fresh()->failed_attempts);
        $this->assertNotNull($token->fresh()->used_at);
        $this->assertTrue(AuditLog::where('action', 'PATIENT_PORTAL_TOKEN_LOCKED')->exists());

        // Agotado: ni reabriéndolo, ni con la fecha correcta.
        $this->get("/resultados/ver/{$token->token}")->assertRedirect('/resultados');
        $this->post('/resultados/verificar', ['birth_date' => self::NACIMIENTO])->assertRedirect('/resultados');
        $this->assertFalse(session()->has('patient_auth_id'));
    }

    public function test_una_sesion_nueva_tampoco_reinicia_el_contador(): void
    {
        $token = ResultToken::issueFor($this->estudioAprobado());

        $this->get("/resultados/ver/{$token->token}");
        $this->fallar(4);

        $this->flushSession(); // otro navegador
        $this->get("/resultados/ver/{$token->token}")->assertRedirect('/resultados/verificar');
        $this->post('/resultados/verificar', ['birth_date' => '1980-01-01'])->assertRedirect('/resultados');

        $this->assertFalse($token->fresh()->isValid());
    }

    public function test_la_paciente_vuelve_a_abrir_su_enlace_dentro_de_la_vigencia(): void
    {
        $token = ResultToken::issueFor($this->estudioAprobado());

        $this->get("/resultados/ver/{$token->token}");
        $this->fallar(2); // se equivocó dos veces
        $this->post('/resultados/verificar', ['birth_date' => self::NACIMIENTO])->assertRedirect('/resultados/dashboard');
        $this->post('/resultados/logout');

        // Al día siguiente, el mismo QR o el mismo correo.
        $this->flushSession();
        $this->get("/resultados/ver/{$token->token}")->assertRedirect('/resultados/verificar');
        $this->post('/resultados/verificar', ['birth_date' => self::NACIMIENTO])->assertRedirect('/resultados/dashboard');
        $this->get('/resultados/dashboard')->assertOk();
    }

    public function test_tras_agotarse_hay_enlace_nuevo_que_si_sirve(): void
    {
        $study = $this->estudioAprobado();
        $viejo = ResultToken::issueFor($study);
        $this->get("/resultados/ver/{$viejo->token}");
        $this->fallar(5);

        // El personal reenvía o la paciente pide otro: `issueFor` ya no reutiliza el agotado.
        $nuevo = ResultToken::issueFor($study);
        $this->assertNotSame($viejo->id, $nuevo->id);

        $this->flushSession();
        $this->get("/resultados/ver/{$nuevo->token}")->assertRedirect('/resultados/verificar');
        $this->post('/resultados/verificar', ['birth_date' => self::NACIMIENTO])->assertRedirect('/resultados/dashboard');
    }
}
