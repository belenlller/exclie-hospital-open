<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\Patient;
use App\Models\PrintedDocument;
use App\Models\Setting;
use App\Models\Study;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * todo impreso membretado sale con folio OPACO y un QR que lo verifica.
 *
 * Lo que se fija: (1) el folio viaja en la hoja y en el QR, y queda registrado con quién lo
 * emitió y la huella del cuerpo; (2) dos impresiones del mismo procedimiento NO comparten
 * folio ni lo derivan del id (eso era la trazabilidad débil de `#$study->id`); (3) la página
 * pública confirma el folio SIN mostrar el nombre de la paciente; (4) un folio inventado no
 * verifica; (5) la emisión no se reescribe ni se borra.
 */
class PrintTraceabilityTest extends TestCase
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
            'name' => 'Admin Folio', 'email' => 'folio@test.local', 'password' => bcrypt('secret'),
            'role' => UserRole::ADMIN, 'active' => true,
        ]);
    }

    private function study(): Study
    {
        $branchId = DB::table('branches')->insertGetId(['name' => 'Unidad', 'created_at' => now(), 'updated_at' => now()]);
        $payerId = DB::table('payers')->insertGetId(['name' => 'Particular', 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $patient = Patient::forceCreate([
            'first_name' => 'Zulema', 'paternal_last_name' => 'Trazabilidad', 'maternal_last_name' => 'Ruiz',
            'gender' => 'Femenino', 'birth_date' => '1980-01-01', 'municipality' => 'Chihuahua', 'phone_primary' => '6141234567',
        ]);

        return Study::forceCreate([
            'patient_id' => $patient->id, 'branch_id' => $branchId, 'payer_id' => $payerId,
            'study_date' => now(), 'status' => 1,
        ]);
    }

    public function test_el_impreso_lleva_folio_opaco_registrado_y_qr(): void
    {
        $study = $this->study();
        $admin = $this->admin();

        $res = $this->actingAs($admin)->get("/studies/{$study->id}/print/cirugia-segura")->assertOk();

        $doc = PrintedDocument::sole();
        $this->assertMatchesRegularExpression('/^[2-9A-HJKMNP-Z]{12}$/', $doc->code);
        $this->assertSame($admin->id, $doc->issued_by);
        $this->assertSame("/studies/{$study->id}/print/cirugia-segura", $doc->path);
        $this->assertSame(64, strlen($doc->content_hash));
        $res->assertSee($doc->displayCode())
            ->assertSee('data-print-code="'.$doc->code.'"', false)
            ->assertSee('data:image/svg+xml;base64,', false);
    }

    public function test_cada_impresion_tiene_su_folio_y_no_deriva_del_id(): void
    {
        $study = $this->study();
        $admin = $this->admin();

        $this->actingAs($admin)->get("/studies/{$study->id}/print/cirugia-segura")->assertOk();
        $this->actingAs($admin)->get("/studies/{$study->id}/print/cirugia-segura")->assertOk();

        $codes = PrintedDocument::pluck('code');
        $this->assertCount(2, $codes->unique());
        $codes->each(fn ($c) => $this->assertStringNotContainsString((string) $study->id, $c));
    }

    public function test_la_verificacion_publica_confirma_el_folio_sin_phi(): void
    {
        $study = $this->study();
        $this->actingAs($this->admin())->get("/studies/{$study->id}/print/cirugia-segura")->assertOk();
        $doc = PrintedDocument::sole();

        auth()->logout();

        // Como se lee en papel: con guiones y en minúsculas.
        $this->get('/impreso/'.strtolower($doc->displayCode()))
            ->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive, nosnippet')
            ->assertSee('Documento emitido por el sistema')
            ->assertSee($doc->displayCode())
            ->assertSee($doc->document_type)
            ->assertDontSee('Zulema')
            ->assertDontSee('Trazabilidad')
            ->assertDontSee('Admin Folio');
    }

    public function test_un_folio_inventado_no_verifica(): void
    {
        $this->get('/impreso/ABCD-EFGH-JKMN')->assertNotFound()->assertSee('Folio no encontrado');
    }

    public function test_la_emision_es_append_only(): void
    {
        $study = $this->study();
        $this->actingAs($this->admin())->get("/studies/{$study->id}/print/cirugia-segura")->assertOk();
        $doc = PrintedDocument::sole();

        try {
            $doc->update(['document_type' => 'Otro']);
            $this->fail('Se pudo modificar una emisión.');
        } catch (\RuntimeException) {
        }

        try {
            $doc->delete();
            $this->fail('Se pudo borrar una emisión.');
        } catch (\RuntimeException) {
        }

        $this->assertSame(1, PrintedDocument::count());
    }
}
