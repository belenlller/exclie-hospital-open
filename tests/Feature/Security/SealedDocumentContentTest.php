<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\AdmissionRecord;
use App\Models\Patient;
use App\Models\Setting;
use App\Models\Study;
use App\Models\SurgicalNote;
use App\Models\User;
use App\Services\DocumentSealService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * `seals:verify` compara cada documento sellado con lo que dice HOY.
 *
 * Antes solo revisaba la cadena de sellos: un UPDATE directo a una nota quirúrgica finalizada
 * dejaba la cadena intacta y pasaba sin ruido (NOM-004: integridad del expediente).
 */
class SealedDocumentContentTest extends TestCase
{
    use RefreshDatabase;

    private Study $study;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setValue(null, null);

        $branchId = DB::table('branches')->insertGetId(['name' => 'Unidad', 'created_at' => now(), 'updated_at' => now()]);
        $payerId = DB::table('payers')->insertGetId(['name' => 'Particular', 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $patient = Patient::forceCreate([
            'first_name' => 'Ana', 'paternal_last_name' => 'Pérez', 'gender' => 'Femenino', 'birth_date' => '1985-02-26',
            'municipality' => 'Chihuahua', 'phone_primary' => '6141234567',
        ]);
        $this->study = Study::forceCreate([
            'patient_id' => $patient->id, 'branch_id' => $branchId, 'payer_id' => $payerId,
            'study_date' => now(), 'status' => 1,
        ]);
        $this->admin = User::forceCreate([
            'name' => 'Dra. Sello', 'email' => 'sello@test.local', 'password' => bcrypt('secret'),
            'role' => UserRole::ADMIN, 'active' => true, 'branch_id' => $branchId,
        ]);
    }

    /** Finaliza una nota quirúrgica por la ruta real, sin mandar tabaquismo/alcoholismo. */
    private function finalizeSurgicalNote(): SurgicalNote
    {
        $this->actingAs($this->admin)->put("/studies/{$this->study->id}/surgical-note", [
            'findings' => 'Implante íntegro', 'surgery_time' => '95', 'bleeding_ml' => '120',
            'finalize' => true,
        ])->assertSessionHasNoErrors();

        return SurgicalNote::firstOrFail();
    }

    public function test_documentos_finalizados_por_la_ruta_real_cuadran_con_su_sello(): void
    {
        $this->finalizeSurgicalNote();
        $this->actingAs($this->admin)->put("/studies/{$this->study->id}/admission", [
            'responsible_name' => 'Pedro Pérez', 'finalize' => true,
        ])->assertSessionHasNoErrors();
        $this->assertNotNull(AdmissionRecord::firstOrFail()->finalized_at);

        $this->artisan('seals:verify')
            ->expectsOutputToContain('2 documento(s) coinciden con su sello')
            ->assertExitCode(0);
    }

    public function test_alterar_por_fuera_una_nota_finalizada_se_detecta(): void
    {
        $note = $this->finalizeSurgicalNote();

        // La cadena de sellos queda intacta: solo cambia el documento.
        DB::table('surgical_notes')->where('id', $note->id)->update(['findings' => 'Texto reescrito']);

        $this->artisan('seals:verify')
            ->expectsOutputToContain('contenido_alterado')
            ->assertExitCode(1);
    }

    public function test_borrar_un_documento_sellado_se_detecta(): void
    {
        $note = $this->finalizeSurgicalNote();
        DB::table('surgical_notes')->where('id', $note->id)->delete();

        $this->artisan('seals:verify')
            ->expectsOutputToContain('documento_ausente')
            ->assertExitCode(1);
    }

    public function test_un_sello_viejo_con_booleanos_nulos_sigue_cuadrando_y_no_tapa_otros_cambios(): void
    {
        // Así sellaba el controlador antes de sealDocument(): el modelo en memoria, con
        // smoking/alcoholism en null aunque la BD los guarde como false.
        $this->actingAs($this->admin);
        $note = new SurgicalNote(['study_id' => $this->study->id, 'findings' => 'Sin incidentes']);
        $note->finalized_at = now();
        $note->save();
        $this->assertNull($note->smoking);
        app(DocumentSealService::class)->seal($note, $note->sealPayload());
        $this->assertFalse($note->fresh()->smoking);

        $this->artisan('seals:verify')->assertExitCode(0);

        DB::table('surgical_notes')->where('id', $note->id)->update(['smoking' => true]);
        $this->artisan('seals:verify')->expectsOutputToContain('contenido_alterado')->assertExitCode(1);
    }
}
