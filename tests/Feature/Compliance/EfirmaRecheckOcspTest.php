<?php

namespace Tests\Feature\Compliance;

use App\Models\SigningCertificate;
use App\Models\SigningEvent;
use App\Models\SigningUnlock;
use App\Notifications\SigningCertificateAlertNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** Re-chequeo OCSP diario de la e.firma en custodia y avisos de vencimiento (signing:recheck). */
class EfirmaRecheckOcspTest extends TestCase
{
    use EfirmaTestContext;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpEfirma();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function recheck(): void
    {
        $this->artisan('signing:recheck')->assertSuccessful();
    }

    public function test_revocada_se_bloquea_cierra_la_ventana_y_avisa(): void
    {
        $cookie = $this->unlock();
        Notification::fake();

        $this->ocspResult = 'revoked';
        $this->recheck();

        $cert = SigningCertificate::sole();
        $this->assertSame(SigningCertificate::STATUS_REVOKED, $cert->status);
        $this->assertFalse($cert->isUsable());
        $this->assertNotNull(SigningUnlock::sole()->revoked_at);
        Notification::assertSentTo($this->doctor, SigningCertificateAlertNotification::class, fn ($n) => $n->kind === 'revoked');

        $rx = $this->prescription([$this->rx('Paracetamol')]);
        $this->signing($cookie)->postJson(route('signed-documents.sign', ['receta', $rx->id]))->assertStatus(423);

        // Ya revocada: no se vuelve a revisar ni a avisar.
        $this->recheck();
        Notification::assertSentToTimes($this->doctor, SigningCertificateAlertNotification::class, 1);
    }

    public function test_sin_respuesta_mas_alla_de_la_gracia_bloquea_y_se_rehabilita_sola(): void
    {
        config(['signing.ocsp_unknown_grace_hours' => 72]);
        $this->upload()->assertSessionHasNoErrors();
        Notification::fake();

        $this->ocspResult = 'unknown';
        $this->recheck();
        $cert = SigningCertificate::sole();
        $this->assertSame('active', $cert->status);
        $this->assertNotNull($cert->revocation_unknown_since);

        Carbon::setTestNow(now()->addHours(48));
        $this->recheck();
        $this->assertSame('active', $cert->fresh()->status);

        Carbon::setTestNow(now()->addHours(30));
        $this->recheck();
        $this->assertSame(SigningCertificate::STATUS_BLOCKED, $cert->fresh()->status);
        Notification::assertSentTo($this->doctor, SigningCertificateAlertNotification::class, fn ($n) => $n->kind === 'blocked_unknown');

        $this->ocspResult = 'good';
        $this->recheck();
        $cert->refresh();
        $this->assertSame('active', $cert->status);
        $this->assertNull($cert->revocation_unknown_since);
        $this->assertTrue($cert->isUsable());
        Notification::assertSentTo($this->doctor, SigningCertificateAlertNotification::class, fn ($n) => $n->kind === 'restored');
    }

    public function test_aviso_de_vencimiento_a_30_y_7_dias_una_vez_cada_uno(): void
    {
        $this->upload()->assertSessionHasNoErrors();
        Notification::fake();
        $validTo = SigningCertificate::sole()->valid_to;

        Carbon::setTestNow($validTo->copy()->subDays(40));
        $this->recheck();
        Notification::assertNothingSent();

        Carbon::setTestNow($validTo->copy()->subDays(25));
        $this->recheck();
        $this->recheck();
        Notification::assertSentToTimes($this->doctor, SigningCertificateAlertNotification::class, 1);

        Carbon::setTestNow($validTo->copy()->subDays(6));
        $this->recheck();
        Notification::assertSentToTimes($this->doctor, SigningCertificateAlertNotification::class, 2);
        Notification::assertSentTo($this->doctor, SigningCertificateAlertNotification::class, fn ($n) => $n->kind === 'expiring' && $n->days === 6);
        $this->assertSame(2, SigningEvent::where('event', 'expiry_notice')->count());
    }

    public function test_dry_run_no_cambia_nada(): void
    {
        $this->upload()->assertSessionHasNoErrors();
        Notification::fake();
        $this->ocspResult = 'revoked';
        $this->artisan('signing:recheck --dry-run')->assertSuccessful();
        $this->assertSame('active', SigningCertificate::sole()->status);
        Notification::assertNothingSent();
    }
}
