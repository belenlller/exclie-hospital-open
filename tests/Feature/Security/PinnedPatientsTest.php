<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\Patient;
use App\Models\User;
use App\Models\UserPinnedPatient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * M-006 (2ª parte) — "Seguimientos activos": pines por usuario del pin verde del header.
 *
 *  - el endpoint lista SOLO los pines del usuario autenticado, con el color resuelto,
 *  - ownership sin IDOR: nadie quita ni edita los pines de otro (403),
 *  - control a nivel de objeto: quien no ve Pacientes no puede fijar,
 *  - el expediente expone el pin propio para el botón «Fijar».
 */
class PinnedPatientsTest extends TestCase
{
    use RefreshDatabase;

    private function staff(UserRole $role = UserRole::RECEPCION): User
    {
        return User::factory()->create(['role' => $role, 'active' => true]);
    }

    private function patient(): Patient
    {
        return Patient::create([
            'first_name' => 'Pía',
            'paternal_last_name' => 'Hernández',
            'maternal_last_name' => 'Ruiz',
            'birth_date' => '1985-05-05',
            'gender' => 'F',
            'municipality' => 'CHIHUAHUA',
            'state' => 'CHIHUAHUA',
            'phone_primary' => '6250000000',
        ]);
    }

    public function test_index_lista_solo_los_pines_propios_con_color_resuelto(): void
    {
        $ana = $this->staff();
        $beto = $this->staff();
        $patient = $this->patient();

        $this->actingAs($ana)
            ->post("/pinned-patients/{$patient->id}", ['status' => 'Crítico', 'reason' => 'post-operatorio'])
            ->assertRedirect();

        // Tolerante al acento: «Crítico» se guarda como la forma canónica.
        $this->assertDatabaseHas('user_pinned_patients', [
            'user_id' => $ana->id, 'patient_id' => $patient->id, 'status' => 'Critico',
        ]);

        $this->actingAs($ana)->getJson('/pinned-patients')
            ->assertOk()
            ->assertJsonPath('count', 1)
            ->assertJsonPath('patients.0.patient_id', $patient->id)
            ->assertJsonPath('patients.0.name', 'Pía Hernández Ruiz')
            ->assertJsonPath('patients.0.level', 'critical');

        $this->actingAs($beto)->getJson('/pinned-patients')
            ->assertOk()
            ->assertJsonPath('count', 0);
    }

    public function test_fijar_dos_veces_no_duplica(): void
    {
        $ana = $this->staff();
        $patient = $this->patient();

        $this->actingAs($ana)->post("/pinned-patients/{$patient->id}")->assertRedirect();
        $this->actingAs($ana)->post("/pinned-patients/{$patient->id}")->assertRedirect();

        $this->assertSame(1, UserPinnedPatient::where('user_id', $ana->id)->count());
    }

    public function test_usuario_no_quita_ni_edita_el_pin_de_otro(): void
    {
        $ana = $this->staff();
        $beto = $this->staff();
        $pin = UserPinnedPatient::create([
            'user_id' => $ana->id, 'patient_id' => $this->patient()->id, 'status' => 'Nuevo',
        ]);

        $this->actingAs($beto)->delete("/pinned-patients/{$pin->id}")->assertForbidden();
        $this->actingAs($beto)->patch("/pinned-patients/{$pin->id}", ['status' => 'Crítico'])->assertForbidden();

        $this->assertDatabaseHas('user_pinned_patients', ['id' => $pin->id, 'status' => 'Nuevo']);

        // El dueño sí.
        $this->actingAs($ana)->patch("/pinned-patients/{$pin->id}", ['status' => 'Observación'])->assertRedirect();
        $this->assertDatabaseHas('user_pinned_patients', ['id' => $pin->id, 'status' => 'Observacion']);
        $this->actingAs($ana)->delete("/pinned-patients/{$pin->id}")->assertRedirect();
        $this->assertDatabaseMissing('user_pinned_patients', ['id' => $pin->id]);
    }

    public function test_rol_sin_pantalla_pacientes_no_puede_fijar_ni_listar(): void
    {
        $externo = $this->staff(UserRole::DEPENDENCIA);
        $patient = $this->patient();

        $this->actingAs($externo)->post("/pinned-patients/{$patient->id}")->assertForbidden();
        $this->actingAs($externo)->getJson('/pinned-patients')->assertForbidden();

        $this->assertDatabaseMissing('user_pinned_patients', ['patient_id' => $patient->id]);
    }

    public function test_expediente_expone_el_pin_propio(): void
    {
        $ana = $this->staff(UserRole::ADMIN);
        $patient = $this->patient();

        $this->actingAs($ana)->get("/patients/{$patient->id}/expediente")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('pin', null));

        $pin = UserPinnedPatient::create(['user_id' => $ana->id, 'patient_id' => $patient->id, 'status' => 'Estable']);

        $this->actingAs($ana)->get("/patients/{$patient->id}/expediente")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('pin.id', $pin->id)->where('pin.status', 'Estable'));
    }
}
