<?php

namespace Tests\Feature;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Http\Controllers\ResultPortalController;
use App\Mail\InterpretationResultMail;
use App\Models\Branch;
use App\Models\Interpretation;
use App\Models\IssuedDocument;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Study;
use App\Models\StudyType;
use App\Models\User;
use App\Services\QrCodeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Los otros cinco enlaces al portal de resultados tampoco toman el host de la petición
 * (mismo hueco que LIS).
 *
 * M-012 puso `PublicUrl` en siete sitios, pero solo dos tenían prueba (`PublicLinkHostTest`).
 * El auditor devolvió los otros cinco a `route(...)` y la suite siguió en verde. Cada caso de
 * aquí manda `X-Forwarded-Host: evil.example` (en pruebas `trustHosts()` no filtra y
 * `trustProxies('*')` sí acepta la cabecera, así que sin `PublicUrl` el enlace sale con ese
 * host) y exige que el enlace empiece por `APP_URL`. Los cinco llevan un token del portal
 * con PHI: el QR impreso, el correo y el enlace que el personal manda por WhatsApp.
 */
class PublicUrlLinksHostTest extends TestCase
{
    use RefreshDatabase;

    private const APP_URL = 'https://hospital.example';

    private const HOST_AJENO = 'evil.example';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => self::APP_URL]);
        $this->admin = User::factory()->create(['role' => UserRole::ADMIN, 'active' => true]);
    }

    /** Estudio aprobado, con reporte vigente aprobado y paciente con correo. */
    private function estudioAprobado(): array
    {
        $study = Study::create([
            'patient_id' => Patient::factory()->create(['email' => 'paciente@ejemplo.test'])->id,
            'branch_id' => Branch::factory()->create()->id,
            'payer_id' => Payer::factory()->create()->id,
            'study_date' => now(),
            'status' => StudyStatus::APROBADO,
        ]);
        $tipo = StudyType::factory()->create();
        $study->studyTypes()->attach($tipo->id);

        $interpretacion = Interpretation::create([
            'study_id' => $study->id,
            'study_type_id' => $tipo->id,
            'user_id' => $this->admin->id,
            'text' => 'Postoperatorio sin complicaciones.',
            'status' => 11,
            'is_current' => true,
            'version' => 1,
            'approved_at' => now(),
            'approved_by' => $this->admin->id,
        ]);

        return [$study, $interpretacion];
    }

    private function assertEnlacePublico(?string $url, string $sitio): void
    {
        $this->assertNotNull($url, "{$sitio}: no se generó enlace");
        $this->assertStringNotContainsString(self::HOST_AJENO, $url, "{$sitio}: el enlace tomó el host de la petición");
        $this->assertStringStartsWith(self::APP_URL.'/resultados/ver/', $url, "{$sitio}: el enlace no sale de APP_URL");
    }

    private function assertCorreoConEnlacePublico(string $sitio): void
    {
        Mail::assertSent(InterpretationResultMail::class, function (InterpretationResultMail $mail) use ($sitio) {
            $this->assertEnlacePublico($mail->portalUrl, $sitio);

            return true;
        });
    }

    public function test_el_qr_del_pdf_de_resultados_ignora_x_forwarded_host(): void
    {
        // InterpretationPdfService.php:53 — el QR impreso en el documento que se le entrega a
        // la paciente. Se espía lo que de verdad se codifica en el QR, no el texto de la vista.
        [, $interpretacion] = $this->estudioAprobado();
        $espia = new class extends QrCodeService
        {
            public array $contenidos = [];

            public function dataUri(string $contenido, int $tamano = 220): string
            {
                $this->contenidos[] = $contenido;

                return parent::dataUri($contenido, $tamano);
            }
        };
        $this->app->instance(QrCodeService::class, $espia);

        $this->actingAs($this->admin)
            ->withHeader('X-Forwarded-Host', self::HOST_AJENO)
            ->get("/interpretations/{$interpretacion->id}/pdf")
            ->assertOk();

        $this->assertCount(1, $espia->contenidos, 'El PDF debe llevar exactamente un QR del portal');
        $this->assertEnlacePublico($espia->contenidos[0], 'QR del PDF');
    }

    public function test_el_enlace_que_genera_el_personal_ignora_x_forwarded_host(): void
    {
        // ResultPortalController.php:396 — `generateToken()` no tiene ruta hoy (route:list del
        // 2026-11-17). Se le monta una de prueba con el mismo pipeline `web` para que, si un día
        // vuelve a tener botón, no regrese con el host de la petición.
        Route::middleware('web')->get('/_prueba/m013/generar-enlace/{studyId}', [ResultPortalController::class, 'generateToken']);
        [$study] = $this->estudioAprobado();

        $respuesta = $this->actingAs($this->admin)
            ->withHeader('X-Forwarded-Host', self::HOST_AJENO)
            ->getJson("/_prueba/m013/generar-enlace/{$study->id}")
            ->assertOk();

        $this->assertEnlacePublico($respuesta->json('url'), 'Enlace del personal');
    }

    public function test_el_correo_de_resultados_ignora_x_forwarded_host(): void
    {
        // InterpretationController.php:608 — «Enviar por correo» desde la interpretación.
        Mail::fake();
        [, $interpretacion] = $this->estudioAprobado();

        $this->actingAs($this->admin)
            ->withHeader('X-Forwarded-Host', self::HOST_AJENO)
            ->post("/interpretations/{$interpretacion->id}/email")
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertCorreoConEnlacePublico('Correo de resultados');
    }

    public function test_la_entrega_por_correo_de_la_worklist_ignora_x_forwarded_host(): void
    {
        // WorklistController.php:673 — entrega de resultados con canal «email».
        Mail::fake();
        [$study] = $this->estudioAprobado();

        $this->actingAs($this->admin)
            ->withHeader('X-Forwarded-Host', self::HOST_AJENO)
            ->post("/studies/{$study->id}/deliver", ['delivered_to' => 'La paciente', 'channel' => 'email'])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertCorreoConEnlacePublico('Entrega por correo (worklist)');
    }

    public function test_el_enlace_para_whatsapp_de_la_worklist_ignora_x_forwarded_host(): void
    {
        // WorklistController.php:715 — el enlace que recepción manda por WhatsApp.
        [$study] = $this->estudioAprobado();

        $respuesta = $this->actingAs($this->admin)
            ->withHeader('X-Forwarded-Host', self::HOST_AJENO)
            ->getJson("/studies/{$study->id}/result-link")
            ->assertOk();

        $this->assertEnlacePublico($respuesta->json('url'), 'Enlace para WhatsApp (worklist)');
    }

    // ── Criterio 3: los dos QR impresos que no llevan token ─────────────────────

    public function test_el_qr_de_verificacion_del_documento_firmado_ignora_x_forwarded_host(): void
    {
        // IssuedDocument::verificationUrl() — sin SIGNING_VERIFY_URL caía en `url('/v')`, es
        // decir, en el host de la petición. Va impresa en el sello del documento firmado y en
        // su QR (IssuedDocumentRenderer), y un impreso no caduca. Se llama dentro de una
        // petición real con la cabecera, que es donde `url()` tomaría el host ajeno.
        config(['signing.verify_url' => null]);
        Route::middleware('web')->get('/_prueba/m013/verificacion', fn () => response()->json([
            'url' => (new IssuedDocument)->forceFill(['verification_token' => 'TOKEN-DE-PRUEBA'])->verificationUrl(),
        ]));

        $url = $this->withHeader('X-Forwarded-Host', self::HOST_AJENO)
            ->getJson('/_prueba/m013/verificacion')
            ->assertOk()
            ->json('url');

        $this->assertStringNotContainsString(self::HOST_AJENO, $url, 'QR de verificación: tomó el host de la petición');
        $this->assertSame(self::APP_URL.'/v/TOKEN-DE-PRUEBA', $url, 'QR de verificación: no sale de APP_URL');
    }

    public function test_el_qr_de_verificacion_respeta_signing_verify_url(): void
    {
        // Si la instalación fija SIGNING_VERIFY_URL (marca blanca con dominio propio de
        // verificación), esa manda sobre APP_URL.
        config(['signing.verify_url' => 'https://verifica.example/v/']);

        $url = (new IssuedDocument)->forceFill(['verification_token' => 'ABC'])->verificationUrl();

        $this->assertSame('https://verifica.example/v/ABC', $url);
    }

    public function test_el_qr_de_la_tarjeta_al_portal_ignora_x_forwarded_host(): void
    {
        // ExpedienteController::printLoyaltyCard() — QR y texto impresos en el plástico al portal
        // público (sin token). Se espía lo que se codifica en el QR y se revisa el texto.
        $paciente = Patient::factory()->create();
        $espia = new class extends QrCodeService
        {
            public array $contenidos = [];

            public function dataUri(string $contenido, int $tamano = 220): string
            {
                $this->contenidos[] = $contenido;

                return parent::dataUri($contenido, $tamano);
            }
        };
        $this->app->instance(QrCodeService::class, $espia);

        $respuesta = $this->actingAs($this->admin)
            ->withHeader('X-Forwarded-Host', self::HOST_AJENO)
            ->get("/patients/{$paciente->id}/loyalty-card/print")
            ->assertOk();

        $this->assertSame([self::APP_URL.'/resultados'], $espia->contenidos, 'QR de la tarjeta: no apunta a APP_URL/resultados');
        $this->assertSame(self::APP_URL.'/resultados', $respuesta->viewData('portalUrl'), 'Texto de la tarjeta: no sale de APP_URL');
    }
}
