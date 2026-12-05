<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\DocumentSeal;
use App\Models\Patient;
use App\Models\Setting;
use App\Models\Study;
use App\Models\SurgicalNote;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * la purga de datos de prueba y `seals:verify` tienen que entenderse.
 *
 * El 19-oct-2026 el arranque de PROD reportó «CADENA DE SELLOS ROTA: documento_ausente:
 * Interpretation #2». Borrar una paciente arrastra en cascada sus documentos sellados y el
 * sello se queda: sin constancia de qué se llevó la purga, una baja autorizada y una nota
 * borrada a mano se ven igual. Aquí se prueba que la purga nombre lo que se lleva, que el
 * verificador lo acepte por ese nombre, y que nada más quede tapado.
 */
class PurgedSealedDocumentsTest extends TestCase
{
    use RefreshDatabase;

    private int $branchId;

    private int $payerId;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setValue(null, null);
        Setting::set('clinic_live', false);

        $this->branchId = DB::table('branches')->insertGetId(['name' => 'Unidad', 'created_at' => now(), 'updated_at' => now()]);
        $this->payerId = DB::table('payers')->insertGetId(['name' => 'Particular', 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->admin = User::forceCreate([
            'name' => 'Dra. Sello', 'email' => 'sello@test.local', 'password' => bcrypt('secret'),
            'role' => UserRole::ADMIN, 'active' => true, 'branch_id' => $this->branchId,
        ]);
    }

    /** Paciente con una nota quirúrgica finalizada (y sellada) por la ruta real. */
    private function pacienteConNotaSellada(string $nombre): SurgicalNote
    {
        $patient = Patient::forceCreate([
            'first_name' => $nombre, 'paternal_last_name' => 'Beta', 'gender' => 'Femenino', 'birth_date' => '1985-02-26',
            'municipality' => 'Chihuahua', 'phone_primary' => '6141234567',
        ]);
        $study = Study::forceCreate([
            'patient_id' => $patient->id, 'branch_id' => $this->branchId, 'payer_id' => $this->payerId,
            'study_date' => now(), 'status' => 1,
        ]);
        $this->actingAs($this->admin)->put("/studies/{$study->id}/surgical-note", [
            'findings' => 'Sin incidentes', 'surgery_time' => '90', 'finalize' => true,
        ])->assertSessionHasNoErrors();

        return SurgicalNote::where('study_id', $study->id)->firstOrFail();
    }

    public function test_la_purga_nombra_los_documentos_sellados_y_el_verificador_los_da_por_retirados(): void
    {
        $note = $this->pacienteConNotaSellada('PRUEBA-Ana');
        $this->pacienteConNotaSellada('Lucía');

        $this->artisan('his:purgar-datos-de-prueba')
            ->expectsOutputToContain('SurgicalNote#'.$note->id)
            ->assertExitCode(0);
        $this->assertNotNull(SurgicalNote::find($note->id), 'el ensayo no borra');

        $this->artisan('his:purgar-datos-de-prueba', ['--ejecutar' => true])->assertExitCode(0);

        $this->assertNull(SurgicalNote::find($note->id));
        $this->assertSame(2, DocumentSeal::count(), 'los sellos son la cadena probatoria: no se borran');
        $log = AuditLog::where('action', 'TEST_DATA_PURGED')->firstOrFail();
        $this->assertSame([SurgicalNote::class.'#'.$note->id], $log->new_values['documentos_sellados']);

        $this->artisan('seals:verify')
            ->expectsOutputToContain('1 documento(s) coinciden con su sello; 1 retirado(s) por la purga de datos de prueba')
            ->assertExitCode(0);
    }

    public function test_una_purga_no_tapa_un_documento_real_borrado_a_mano(): void
    {
        $this->pacienteConNotaSellada('PRUEBA-Ana');
        $real = $this->pacienteConNotaSellada('Lucía');

        $this->artisan('his:purgar-datos-de-prueba', ['--ejecutar' => true])->assertExitCode(0);
        DB::table('surgical_notes')->where('id', $real->id)->delete();

        $this->artisan('seals:verify')
            ->expectsOutputToContain("documento_ausente: SurgicalNote #{$real->id} estaba sellado y ya no existe.")
            ->assertExitCode(1);
    }

    public function test_una_purga_vieja_que_no_nombraba_documentos_se_sugiere_pero_no_se_da_por_buena(): void
    {
        $note = $this->pacienteConNotaSellada('Ana');
        DB::table('surgical_notes')->where('id', $note->id)->delete();
        // Así quedaba el asiento antes de este cambio: sin `documentos_sellados`.
        $legacy = AuditLog::create([
            'action' => 'TEST_DATA_PURGED',
            'description' => 'Purga de datos de prueba: 1 pacientes, 0 cobros ($0.00), 0 servicios, 0 dependencias.',
            'new_values' => ['pacientes' => [99], 'cobros' => [], 'servicios' => [], 'dependencias' => []],
        ]);

        $this->artisan('seals:verify')
            ->expectsOutputToContain("Posible causa, sin confirmar: purga de datos de prueba anterior a que nombrara sus documentos sellados (audit_log #{$legacy->id}")
            ->assertExitCode(1);
    }
}
