<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\AccessProfile;
use App\Models\Branch;
use App\Models\Patient;
use App\Models\Setting;
use App\Models\Study;
use App\Models\User;
use Database\Seeders\AccessProfileSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Revisión de seguridad 2026-11-25 (cierre de abiertos, punto 4): `PatientPolicy` no tenía candado
 * por unidad. Admisión, enfermería o el técnico de una unidad abrían el expediente y la API FHIR
 * de cualquier paciente del hospital cambiando el número. Ahora el paciente se alcanza por sus
 * episodios (procedimiento, Urgencias, Consulta Externa) en la unidad de quien entra, con el
 * mismo criterio que `StudyPolicy`; el paciente sin ningún episodio sigue siendo de todas las
 * unidades (Admisión lo da de alta y lo corrige antes de su primera cita).
 *
 * Datos ficticios.
 */
class PatientUnitScopeTest extends TestCase
{
    use RefreshDatabase;

    private Branch $a;

    private Branch $b;

    private Patient $deA;

    private Patient $deB;

    private Patient $nuevo;

    protected function setUp(): void
    {
        parent::setUp();
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setValue(null, null);
        $this->seed(AccessProfileSeeder::class);

        $this->a = Branch::factory()->create(['name' => 'Unidad A ficticia']);
        $this->b = Branch::factory()->create(['name' => 'Unidad B ficticia']);
        $this->deA = $this->paciente('Zoraida', $this->a);
        $this->deB = $this->paciente('Zoraida', $this->b, '6149990000');
        $this->nuevo = Patient::factory()->create(['first_name' => 'Recién', 'paternal_last_name' => 'Alta']);
    }

    private function paciente(string $nombre, Branch $unidad, string $tel = '6141110000', array $estudio = []): Patient
    {
        $p = Patient::factory()->create(['first_name' => $nombre, 'paternal_last_name' => 'Ficticia', 'phone_primary' => $tel]);
        Study::factory()->create($estudio + ['patient_id' => $p->id, 'branch_id' => $unidad->id]);

        return $p;
    }

    private function puesto(?string $slug, UserRole $role, ?Branch $unidad = null): User
    {
        return User::factory()->create([
            'role' => $role, 'active' => true, 'branch_id' => ($unidad ?? $this->a)->id,
            'access_profile_id' => $slug ? AccessProfile::where('slug', $slug)->value('id') : null,
        ]);
    }

    public function test_admision_no_abre_el_expediente_ni_la_api_de_un_paciente_de_otra_unidad(): void
    {
        $admision = $this->puesto('admision', UserRole::RECEPCION);

        $this->actingAs($admision)->get("/patients/{$this->deB->id}/expediente")->assertForbidden();
        $this->actingAs($admision)->getJson("/fhir/Patient/{$this->deB->id}")->assertForbidden();
        $this->actingAs($admision)->getJson("/fhir/Encounter?patient={$this->deB->id}")->assertForbidden();
        $this->actingAs($admision)->getJson("/patients/history?id={$this->deB->id}")->assertForbidden();
        $this->actingAs($admision)->post('/patients', ['id' => $this->deB->id, 'first_name' => 'Cambiado', 'paternal_last_name' => 'Ficticia',
            'birth_date' => '1990-01-01', 'gender' => 'F', 'state' => 'CHIHUAHUA', 'municipality' => 'Chihuahua', 'phone_primary' => '6140000000'])->assertForbidden();
        $this->assertSame('Zoraida', $this->deB->fresh()->first_name);
    }

    public function test_el_padron_solo_lista_su_unidad_y_los_pacientes_sin_episodios(): void
    {
        $admision = $this->puesto('admision', UserRole::RECEPCION);

        $ids = collect($this->actingAs($admision)->get('/patients?padron=1')->assertOk()->viewData('page')['props']['patients']['data'])->pluck('id');

        $this->assertTrue($ids->contains($this->deA->id));
        $this->assertTrue($ids->contains($this->nuevo->id), 'el recién dado de alta sigue en el padrón');
        $this->assertFalse($ids->contains($this->deB->id));
    }

    public function test_sigue_trabajando_admision_con_el_paciente_recien_dado_de_alta(): void
    {
        $admision = $this->puesto('admision', UserRole::RECEPCION);

        $this->actingAs($admision)->get("/patients/{$this->nuevo->id}/expediente")->assertOk();
        $this->actingAs($admision)->post('/patients', ['id' => $this->nuevo->id, 'first_name' => 'Recién', 'paternal_last_name' => 'Corregida',
            'birth_date' => '1990-01-01', 'gender' => 'F', 'state' => 'CHIHUAHUA', 'municipality' => 'Chihuahua', 'phone_primary' => '6140000000'])->assertSessionHasNoErrors();
        $this->assertSame('Corregida', $this->nuevo->fresh()->paternal_last_name);
    }

    public function test_urgencias_y_consulta_externa_tambien_ponen_al_paciente_en_la_unidad(): void
    {
        $deUrgencias = Patient::factory()->create();
        DB::table('emergency_visits')->insert(['patient_id' => $deUrgencias->id, 'branch_id' => $this->b->id, 'arrived_at' => now(),
            'chief_complaint' => 'Dolor ficticio', 'created_at' => now(), 'updated_at' => now()]);
        $deConsulta = Patient::factory()->create();
        $consultorio = DB::table('consulting_rooms')->insertGetId(['name' => 'Consultorio ficticio', 'branch_id' => $this->b->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('appointments')->insert(['patient_id' => $deConsulta->id, 'consulting_room_id' => $consultorio, 'branch_id' => null,
            'scheduled_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        $deA = $this->puesto('admision', UserRole::RECEPCION, $this->a);
        $deB = $this->puesto('admision', UserRole::RECEPCION, $this->b);
        foreach ([$deUrgencias, $deConsulta] as $p) {
            $this->assertFalse($deA->can('view', $p));
            $this->assertTrue($deB->can('view', $p));
        }
    }

    public function test_un_paciente_de_dos_unidades_solo_ensena_lo_de_la_unidad_de_quien_consulta(): void
    {
        Study::factory()->create(['patient_id' => $this->deA->id, 'branch_id' => $this->b->id]);
        $admision = $this->puesto('admision', UserRole::RECEPCION);

        $this->actingAs($admision)->getJson("/fhir/Encounter?patient={$this->deA->id}")->assertOk()->assertJsonCount(1, 'entry');
        $this->actingAs($admision)->getJson("/patients/history?id={$this->deA->id}")->assertOk()->assertJsonCount(1, 'studies');
    }

    public function test_quien_ve_todas_las_unidades_alcanza_a_todos(): void
    {
        $admin = $this->puesto('admin', UserRole::ADMIN);

        $this->actingAs($admin)->get("/patients/{$this->deB->id}/expediente")->assertOk();
        $this->actingAs($admin)->getJson("/fhir/Patient/{$this->deB->id}")->assertOk();
    }

    public function test_el_medico_sigue_limitado_a_sus_asignados_y_a_su_unidad(): void
    {
        // Con el perfil «Médico» (que abre Pacientes) ve el padrón de su unidad, como antes lo
        // veía entero; el de otra unidad ya no.
        $conPerfil = $this->puesto('medico', UserRole::MEDICO);
        $this->assertTrue($conPerfil->can('view', $this->deA));
        $this->assertFalse($conPerfil->can('view', $this->deB));

        // Por el camino del rol (sin Pacientes): solo sus asignados, y ahora solo en su unidad.
        $medico = $this->puesto(null, UserRole::MEDICO);
        $suyo = $this->paciente('Asignada', $this->a, estudio: ['radiologist_id' => $medico->id]);
        $suyoEnOtra = $this->paciente('Asignada', $this->b, estudio: ['radiologist_id' => $medico->id]);

        $this->assertTrue($medico->can('view', $suyo));
        $this->assertFalse($medico->can('view', $suyoEnOtra), 'asignado, pero en otra unidad');
        $this->assertFalse($medico->can('view', $this->deA), 'de su unidad, pero no asignado');
    }

    public function test_el_buscador_de_alta_encuentra_a_la_persona_de_otra_unidad_sin_sus_datos(): void
    {
        $admision = $this->puesto('admision', UserRole::RECEPCION);

        $filas = collect($this->actingAs($admision)->getJson('/patients/autocomplete?q=Zoraida')->assertOk()->json())->keyBy('id');

        $this->assertSame('6141110000', $filas[$this->deA->id]['phone_primary']);
        $this->assertTrue($filas[$this->deB->id]['otra_unidad']);
        $this->assertArrayNotHasKey('phone_primary', $filas[$this->deB->id]);
        $this->assertArrayNotHasKey('studies_count', $filas[$this->deB->id]);
        $this->assertArrayNotHasKey('address', $filas[$this->deB->id]);
    }

    /** Los 7 perfiles de fábrica y el Técnico siguen alcanzando a los pacientes de su unidad como antes. */
    public function test_sigue_trabajando_cada_perfil_de_fabrica_y_el_tecnico_en_su_unidad(): void
    {
        $puestos = [
            ['admin', UserRole::ADMIN], ['admision', UserRole::RECEPCION], ['almacen', UserRole::TECNICO],
            ['enfermeria', UserRole::ENFERMERIA], ['enfermera-quirurgica', UserRole::ENFERMERIA],
            ['jefa-enfermeria', UserRole::ENFERMERIA], ['medico', UserRole::MEDICO], [null, UserRole::TECNICO],
        ];
        foreach ($puestos as [$slug, $role]) {
            $u = $this->puesto($slug, $role);
            $p = $role === UserRole::MEDICO ? $this->paciente('Asignada', $this->a, estudio: ['radiologist_id' => $u->id]) : $this->deA;
            $this->assertTrue($u->can('view', $p), ($slug ?? 'tecnico').' debe seguir viendo al paciente de su unidad');
            if ($role !== UserRole::ADMIN) {
                $this->assertFalse($u->can('view', $this->deB), ($slug ?? 'tecnico').' no ve al de otra unidad');
            }
        }
    }
}
