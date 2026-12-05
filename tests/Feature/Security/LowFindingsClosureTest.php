<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\AccessProfile;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Client;
use App\Models\DemoVisit;
use App\Models\Patient;
use App\Models\PatientRegistration;
use App\Models\PatientUser;
use App\Models\Setting;
use App\Models\Study;
use App\Models\Surgeon;
use App\Models\User;
use App\Support\DemoVisits\DemoVisitTracker;
use Database\Seeders\AccessProfileSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Revisión de seguridad 2026-11-25 (cierre de abiertos, punto 5): bajos fuera de la firma.
 *  · Convertir un lead abría un expediente con solo editar Marketing y sin bitácora.
 *  · Unir un pre-registro del portal completaba la ficha de CUALQUIER expediente.
 *  · El rastreador de visitas a la demo abría una visita por petición sin cookie.
 *  · `/clients` sin texto devolvía 50 receptores con RFC.
 *  · El catálogo de personal quirúrgico ligaba cualquier cuenta (la propia incluida).
 *  · La cotización decía, por el nombre escrito, si alguien es paciente del hospital.
 * (El reverso de puntos con candado no se puede reproducir en SQLite: NO VERIFICADO aquí.)
 *
 * Datos ficticios.
 */
class LowFindingsClosureTest extends TestCase
{
    use RefreshDatabase;

    private Branch $a;

    protected function setUp(): void
    {
        parent::setUp();
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setValue(null, null);
        $this->seed(AccessProfileSeeder::class);
        $this->a = Branch::factory()->create();
    }

    private function puesto(?string $slug, UserRole $role, array $extra = []): User
    {
        return User::factory()->create($extra + ['role' => $role, 'active' => true, 'branch_id' => $this->a->id,
            'access_profile_id' => $slug ? AccessProfile::where('slug', $slug)->value('id') : null]);
    }

    public function test_convertir_un_lead_pide_alta_de_pacientes_y_deja_rastro(): void
    {
        $lead = \App\Models\Lead::forceCreate(['name' => 'Persona Ficticia Lead', 'phone' => '6140000000', 'status' => 'nuevo']);
        $admin = $this->puesto('admin', UserRole::ADMIN);

        $this->actingAs($admin)->post("/marketing/leads/{$lead->id}/convert", ['birth_date' => '1990-01-01'])->assertRedirect();

        $this->assertNotNull($lead->fresh()->converted_patient_id);
        $this->assertSame(1, AuditLog::where('action', 'LEAD_CONVERTED_TO_PATIENT')->count());
    }

    public function test_unir_un_pre_registro_pide_poder_corregir_ese_expediente(): void
    {
        $otra = Branch::factory()->create();
        $ajeno = Patient::factory()->create();
        Study::factory()->create(['patient_id' => $ajeno->id, 'branch_id' => $otra->id]);
        $cuenta = PatientUser::create(['name' => 'Paciente Ficticia', 'email' => 'p@ejemplo.test', 'password' => 'secreta123']);
        $reg = $cuenta->registrationOrCreate();
        $reg->forceFill(['status' => 'enviado', 'first_name' => 'Paciente', 'paternal_last_name' => 'Ficticia', 'email' => 'p@ejemplo.test'])->save();
        $admision = $this->puesto('admision', UserRole::RECEPCION);

        $this->actingAs($admision)->post("/pre-registros/{$reg->id}/vincular", ['patient_id' => $ajeno->id])->assertForbidden();
        $this->assertSame('enviado', $reg->fresh()->status);

        // Sigue trabajando con un expediente de su unidad.
        $propio = Patient::factory()->create();
        Study::factory()->create(['patient_id' => $propio->id, 'branch_id' => $this->a->id]);
        $this->actingAs($admision)->post("/pre-registros/{$reg->id}/vincular", ['patient_id' => $propio->id])->assertRedirect();
        $this->assertSame('vinculado', $reg->fresh()->status);
    }

    public function test_un_cliente_sin_cookie_no_abre_visitas_sin_fin(): void
    {
        config(['demo_visits.new_per_ip_hour' => 3]);
        foreach (range(1, 6) as $i) {
            DemoVisitTracker::record(['visitor_id' => (string) \Illuminate\Support\Str::uuid(), 'user_id' => null, 'user_email' => null,
                'role' => null, 'ip' => '203.0.113.50', 'browser' => 'x', 'os' => 'x', 'device' => 'x', 'module' => 'inicio',
                'document' => null, 'qr' => false, 'at' => now()]);
        }

        $this->assertSame(3, DemoVisit::count());
    }

    public function test_la_busqueda_de_receptores_pide_texto(): void
    {
        Client::forceCreate(['legal_name' => 'Receptor Ficticio SA', 'tax_id' => 'XAXX010101000', 'tax_system' => '601', 'zip' => '31000', 'active' => true]);
        $admin = $this->puesto('admin', UserRole::ADMIN);

        $this->actingAs($admin)->getJson('/clients')->assertOk()->assertJsonCount(0);
        $this->actingAs($admin)->getJson('/clients?q=%25%25')->assertOk()->assertJsonCount(0);
        $this->actingAs($admin)->getJson('/clients?q=Ficticio')->assertOk()->assertJsonCount(1);
    }

    public function test_el_catalogo_quirurgico_solo_liga_cuentas_del_puesto_y_deja_rastro(): void
    {
        $admin = $this->puesto('admin', UserRole::ADMIN);
        $medico = $this->puesto('medico', UserRole::MEDICO);
        $enfermera = $this->puesto('enfermeria', UserRole::ENFERMERIA);
        $base = ['type' => 'surgeon', 'name' => 'Cirujano Ficticio', 'active' => true, 'branch_id' => $this->a->id];

        $this->actingAs($admin)->post('/catalogs/staff', $base + ['user_id' => $admin->id])->assertSessionHasErrors('user_id');
        $this->actingAs($admin)->post('/catalogs/staff', $base + ['user_id' => $enfermera->id])->assertSessionHasErrors('user_id');
        $this->assertSame(0, Surgeon::count());

        $this->actingAs($admin)->post('/catalogs/staff', $base + ['user_id' => $medico->id])->assertSessionHasNoErrors();
        $this->assertSame($medico->id, Surgeon::sole()->user_id);
        $this->assertSame(1, AuditLog::where('action', 'SURGICAL_STAFF_ACCOUNT_LINK')->count());
        // Sin cuenta sigue funcionando (el catálogo no obliga a ligar).
        $this->actingAs($admin)->post('/catalogs/staff', ['type' => 'nurse', 'name' => 'Enfermera Ficticia', 'active' => true, 'branch_id' => $this->a->id])
            ->assertSessionHasNoErrors();
    }

    public function test_la_cotizacion_no_dice_si_alguien_de_otra_unidad_es_paciente(): void
    {
        $otra = Branch::factory()->create();
        $ajena = Patient::factory()->create(['first_name' => 'Zoraida', 'paternal_last_name' => 'Ficticia', 'maternal_last_name' => null]);
        Study::factory()->create(['patient_id' => $ajena->id, 'branch_id' => $otra->id]);
        $admision = $this->puesto('admision', UserRole::RECEPCION);
        $tipo = \App\Models\StudyType::factory()->create();

        $honorarios = ['doctor_fee' => 0, 'anesthesia_fee' => 0];
        $this->actingAs($admision)->post('/cotizaciones', ['client_name' => 'Zoraida Ficticia', 'study_type_id' => $tipo->id] + $honorarios)->assertSessionHasNoErrors();
        $this->assertNull(\App\Models\Quote::latest('id')->value('patient_id'));

        $this->actingAs($admision)->post('/cotizaciones', ['patient_id' => $ajena->id, 'client_name' => 'x', 'study_type_id' => $tipo->id] + $honorarios)->assertForbidden();
    }
}
