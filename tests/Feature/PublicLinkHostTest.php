<?php

namespace Tests\Feature;

use App\Mail\PortalAccessLinkMail;
use App\Models\Interpretation;
use App\Models\Patient;
use App\Models\Study;
use App\Models\StudyType;
use App\Models\User;
use App\Notifications\ResetPasswordNotification;
use App\Support\Institution;
use App\Support\PublicUrl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use RuntimeException;
use Tests\TestCase;

/**
 * Los enlaces que salen del sistema hacia una persona no toman el host de la petición
 * (mismo patrón que LIS).
 *
 * Sonda del auditor (ciclo 116): con `trustProxies('*')`, `POST /forgot-password` con
 * `X-Forwarded-Host: evil.example` producía un correo legítimo del hospital con
 * `http://evil.example/reset-password/<token>`. Quien controlara ese dominio cambiaba la
 * contraseña de la cuenta —también la del Admin— en cuanto la víctima abría el enlace.
 * Lo mismo aplica al magic-link del portal de resultados (PHI).
 */
class PublicLinkHostTest extends TestCase
{
    use RefreshDatabase;

    private const APP_URL = 'https://hospital.example';

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => self::APP_URL]);
    }

    private function estudioAprobado(): Study
    {
        $study = Study::factory()
            ->for(Patient::factory()->state([
                'birth_date' => '1990-05-04',
                'email' => 'paciente@ejemplo.test',
            ]))
            ->create(['status' => 11]);

        $medico = User::factory()->create(['active' => true]);
        Interpretation::create([
            'study_id' => $study->id,
            'study_type_id' => StudyType::factory()->create()->id,
            'user_id' => $medico->id,
            'text' => 'Hallazgos.', 'is_current' => true, 'version' => 1,
            'status' => 11, 'approved_at' => now(), 'approved_by' => $medico->id,
        ]);

        return $study->fresh();
    }

    public function test_reset_de_contrasena_ignora_x_forwarded_host(): void
    {
        Notification::fake();
        $user = User::factory()->create(['active' => true, 'email' => 'admin@hospital.example']);

        $this->withHeader('X-Forwarded-Host', 'evil.example')
            ->post('/forgot-password', ['email' => $user->email])
            ->assertRedirect();

        Notification::assertSentTo($user, ResetPasswordNotification::class, function ($n) use ($user) {
            $url = $n->toMail($user)->actionUrl;

            $this->assertStringNotContainsString('evil.example', $url);
            $this->assertStringStartsWith(self::APP_URL.'/reset-password/', $url);

            return true;
        });
    }

    public function test_magic_link_del_portal_ignora_x_forwarded_host(): void
    {
        Mail::fake();
        $this->estudioAprobado();

        $this->withHeader('X-Forwarded-Host', 'evil.example')
            ->post('/resultados/solicitar-enlace', ['email' => 'paciente@ejemplo.test'])
            ->assertRedirect();

        Mail::assertSent(PortalAccessLinkMail::class, function (PortalAccessLinkMail $mail) {
            $this->assertStringNotContainsString('evil.example', $mail->portalUrl);
            $this->assertStringStartsWith(self::APP_URL.'/resultados/ver/', $mail->portalUrl);

            return true;
        });
    }

    public function test_el_correo_de_reset_firma_con_la_institucion_y_no_con_otro_sistema(): void
    {
        // Salía firmado con el nombre de otra clínica.
        $user = User::factory()->create(['active' => true]);
        $mail = (new ResetPasswordNotification('token-de-prueba'))->toMail($user);
        $institucion = Institution::displayName();

        $this->assertSame([], \Tests\Support\ClientTraces::find($mail->subject));
        $this->assertSame([], \Tests\Support\ClientTraces::find((string) $mail->salutation));
        $this->assertStringContainsString($institucion, $mail->subject);
        $this->assertStringContainsString($institucion, (string) $mail->salutation);
    }

    public function test_sin_app_url_valido_no_se_arma_el_enlace(): void
    {
        // Mejor fallar en voz alta que volver a tomar el host de la petición.
        config(['app.url' => '']);

        $this->expectException(RuntimeException::class);
        PublicUrl::route('password.reset', ['token' => 'x']);
    }

    public function test_en_produccion_la_raiz_publica_va_en_https(): void
    {
        config(['app.url' => 'http://hospital.example/', 'app.env' => 'production']);

        $this->assertSame('https://hospital.example', PublicUrl::root());
    }
}
