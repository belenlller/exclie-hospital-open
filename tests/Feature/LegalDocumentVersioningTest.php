<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AdmissionRecord;
use App\Models\LegalDocument;
use App\Models\LegalDocumentVersion;
use App\Models\Patient;
use App\Models\Setting;
use App\Models\Study;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\TestCase;

/**
 * M-010 (LFPDPPP) — el Aviso de Privacidad se versiona sin destruir lo que la paciente recibió.
 *
 * Antes, editar el documento sobrescribía `legal_documents.content`: quedaba «v3» pero no qué
 * decía la v2 que alguien firmó. Aquí se fija que (1) editar publica una versión nueva y la
 * anterior sigue íntegra, (2) las versiones no se editan ni se borran, (3) la Hoja de Ingreso
 * queda ligada a la versión entregada y (4) el reimpreso sale con ESA versión y su huella.
 */
class LegalDocumentVersioningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setAccessible(true);
        $prop->setValue(null, null);
        Setting::set('expediente_qx_enabled', true);
    }

    private function admin(): User
    {
        return User::forceCreate([
            'name' => 'Admin', 'email' => 'legal-admin@test.local', 'password' => bcrypt('secret'),
            'role' => UserRole::ADMIN, 'active' => true,
        ]);
    }

    private function study(): Study
    {
        $branchId = DB::table('branches')->insertGetId(['name' => 'Unidad', 'created_at' => now(), 'updated_at' => now()]);
        $payerId = DB::table('payers')->insertGetId(['name' => 'Particular', 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $patient = Patient::forceCreate([
            'first_name' => 'Ana', 'paternal_last_name' => 'Pérez', 'gender' => 'Femenino', 'birth_date' => '1980-01-01', 'municipality' => 'Chihuahua', 'phone_primary' => '6141234567',
        ]);

        return Study::forceCreate([
            'patient_id' => $patient->id, 'branch_id' => $branchId, 'payer_id' => $payerId,
            'study_date' => now(), 'status' => 1,
        ]);
    }

    private function aviso(string $texto = 'Aviso v1: texto original.'): LegalDocument
    {
        return LegalDocument::create([
            'code' => 'privacy_notice', 'title' => 'Aviso de Privacidad', 'content' => $texto,
            'version' => 1, 'active' => true,
        ]);
    }

    public function test_editar_el_aviso_publica_version_nueva_y_conserva_la_anterior(): void
    {
        $doc = $this->aviso();
        $this->assertSame(1, $doc->versions()->count(), 'el documento nace con su v1 congelada');

        $this->actingAs($this->admin())
            ->post("/documentoslegales/{$doc->id}", ['title' => 'Aviso de Privacidad', 'content' => 'Aviso v2: texto nuevo.', 'active' => true])
            ->assertRedirect();

        $doc->refresh();
        $this->assertSame(2, $doc->version);
        $this->assertSame('Aviso v2: texto nuevo.', $doc->content);

        $v1 = $doc->versions()->where('version', 1)->first();
        $this->assertSame('Aviso v1: texto original.', $v1->content, 'la versión anterior NO se destruye');
        $this->assertSame(hash('sha256', 'Aviso v1: texto original.'), $v1->content_hash);
        $this->assertSame('Aviso v2: texto nuevo.', $doc->currentVersion()->content);
    }

    public function test_guardar_sin_cambiar_el_texto_no_crea_version(): void
    {
        $doc = $this->aviso();

        $this->actingAs($this->admin())
            ->post("/documentoslegales/{$doc->id}", ['title' => 'Aviso (título nuevo)', 'content' => 'Aviso v1: texto original.', 'active' => true]);

        $this->assertSame(1, $doc->fresh()->version);
        $this->assertSame(1, $doc->versions()->count());
    }

    public function test_una_version_no_se_edita_ni_se_borra(): void
    {
        $v1 = $this->aviso()->currentVersion();

        try {
            $v1->update(['content' => 'reescrito']);
            $this->fail('se pudo editar una versión publicada');
        } catch (LogicException) {
        }
        try {
            $v1->delete();
            $this->fail('se pudo borrar una versión publicada');
        } catch (LogicException) {
        }

        $this->assertSame('Aviso v1: texto original.', LegalDocumentVersion::find($v1->id)->content);
    }

    public function test_la_hoja_de_ingreso_queda_ligada_a_la_version_entregada_y_se_reimprime_esa(): void
    {
        $doc = $this->aviso();
        $v1 = $doc->currentVersion();
        $study = $this->study();
        $admin = $this->admin();

        $this->actingAs($admin)
            ->put("/studies/{$study->id}/admission", ['privacy_notice_given' => true])
            ->assertRedirect();

        $record = AdmissionRecord::where('study_id', $study->id)->firstOrFail();
        $this->assertSame($v1->id, $record->privacy_notice_version_id);
        $this->assertNull($record->rights_card_version_id, 'la Carta no se marcó como entregada');

        // El aviso cambia DESPUÉS de la entrega.
        $this->actingAs($admin)
            ->post("/documentoslegales/{$doc->id}", ['title' => 'Aviso de Privacidad', 'content' => 'Aviso v2: texto nuevo.', 'active' => true]);

        // Volver a guardar la hoja no mueve la versión aceptada.
        $this->actingAs($admin)->put("/studies/{$study->id}/admission", ['privacy_notice_given' => true]);
        $this->assertSame($v1->id, $record->fresh()->privacy_notice_version_id);

        // El reimpreso sale con la versión entregada y su huella, no con la vigente.
        $this->actingAs($admin)
            ->get("/studies/{$study->id}/print/legal/privacy_notice?format=html")
            ->assertOk()
            ->assertSee('Aviso v1: texto original.')
            ->assertDontSee('Aviso v2: texto nuevo.')
            ->assertSee('Versión 1 · Huella '.$v1->fingerprint(), false);
    }
}
