<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\AccessProfile;
use App\Models\Emisor;
use App\Models\LegalDocument;
use App\Models\MarketingPage;
use App\Models\Setting;
use App\Models\User;
use Database\Seeders\AccessProfileSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Revisión 2026-11-25 (cierre de abiertos, punto 6, marca blanca): la landing pública de campañas
 * decía «Clínica X» (marca de OTRA clínica, heredada) y mandaba a un WhatsApp de
 * ejemplo; los textos legales iniciales llevaban el nombre del hospital escrito en el código. El
 * mismo código tiene que servir a otro hospital cambiando datos, no código.
 *
 * Datos ficticios.
 */
class WhiteLabelTextsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setValue(null, null);
        Emisor::query()->delete();
        Emisor::forceCreate(['name' => 'Hospital Ficticio Uno', 'razon_social' => 'Hospital Ficticio Uno SA de CV',
            'telefono' => '614 111 2233', 'active' => true]);
    }

    public function test_la_landing_publica_lleva_el_nombre_y_el_telefono_de_la_clinica(): void
    {
        MarketingPage::forceCreate(['title' => 'Promoción ficticia', 'slug' => 'promo-ficticia', 'content' => 'Texto ficticio', 'active' => true]);

        $this->get('/mk/ver/promo-ficticia')->assertOk()->assertInertia(fn ($p) => $p
            ->component('MarketingPublic')
            ->where('clinica', fn ($n) => str_contains($n, 'Hospital Ficticio Uno'))
            ->where('whatsapp', '526141112233'));
        $this->assertSame([], \Tests\Support\ClientTraces::find((string) file_get_contents(resource_path('js/Pages/MarketingPublic.vue'))));
    }

    public function test_los_textos_legales_iniciales_llevan_el_nombre_de_la_clinica(): void
    {
        $this->seed(AccessProfileSeeder::class);
        $admin = User::factory()->create(['role' => UserRole::ADMIN, 'active' => true,
            'access_profile_id' => AccessProfile::where('slug', 'admin')->value('id')]);

        $this->actingAs($admin)->get('/documentoslegales')->assertOk();

        $aviso = (string) LegalDocument::where('code', 'privacy_notice')->value('content');
        $this->assertStringContainsString('Hospital Ficticio Uno', $aviso);
        $this->assertSame([], \Tests\Support\ClientTraces::find($aviso));
        $this->assertSame([], \Tests\Support\ClientTraces::find((string) LegalDocument::where('code', 'terms_conditions')->value('content')));
    }
}
