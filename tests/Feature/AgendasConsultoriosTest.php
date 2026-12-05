<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Appointment;
use App\Models\Branch;
use App\Models\ConsultingRoom;
use App\Models\Doctor;
use App\Models\OperatingRoom;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Setting;
use App\Models\StudyType;
use App\Models\Surgeon;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * AGENDAS (19-oct-2026): consultorios en renta (máx. 10, compartibles), citas que solo apartan
 * horario, y una sola regla de choques entre consultorios y quirófano.
 */
class AgendasConsultoriosTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::set('quirofano_enabled', true);
        $this->admin = User::factory()->create(['role' => UserRole::ADMIN]);
        $this->branch = Branch::factory()->create(['name' => 'Unidad Principal']);
    }

    private function consultorio(string $name, array $doctors = []): ConsultingRoom
    {
        $c = ConsultingRoom::create(['branch_id' => $this->branch->id, 'name' => $name, 'active' => true]);
        foreach ($doctors as $d) {
            $d->update(['has_office' => true]);
            $c->doctors()->attach($d->id);
        }

        return $c;
    }

    private function cita(ConsultingRoom $c, Doctor $d, string $hora, int $min = 30, array $extra = [])
    {
        return $this->actingAs($this->admin)->post('/agendas/citas', array_merge([
            'consulting_room_id' => $c->id, 'doctor_id' => $d->id,
            'contact_name' => 'Persona de contacto', 'contact_phone' => '6140000000',
            'starts_at' => now()->addDay()->setTimeFromTimeString($hora)->toDateTimeString(), 'duration' => $min,
        ], $extra));
    }

    /**
     * El catálogo tiene tope (ConsultingRoom::MAX). En el HIS base son 10 consultorios en renta; en
     * este hospital el tope es mayor (Consulta Externa), así que se siembran MAX-1 directo y se
     * prueba la frontera por la pantalla.
     */
    public function test_el_catalogo_de_consultorios_tiene_tope(): void
    {
        $now = now();
        ConsultingRoom::insert(array_map(fn ($i) => [
            'branch_id' => $this->branch->id, 'name' => "Consultorio $i", 'active' => true,
            'created_at' => $now, 'updated_at' => $now,
        ], range(1, ConsultingRoom::MAX - 1)));

        $this->actingAs($this->admin)->post('/catalogs/consulting-rooms', [
            'branch_id' => $this->branch->id, 'name' => 'Consultorio '.ConsultingRoom::MAX, 'active' => true,
        ])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post('/catalogs/consulting-rooms', [
            'branch_id' => $this->branch->id, 'name' => 'Consultorio de más', 'active' => true,
        ])->assertSessionHasErrors('name');
        $this->assertSame(ConsultingRoom::MAX, ConsultingRoom::count());
    }

    public function test_medico_con_consultorio_desde_su_expediente(): void
    {
        $c = $this->consultorio('Consultorio 1');
        $d = Doctor::factory()->create();

        $this->actingAs($this->admin)->put("/medicos/{$d->id}", [
            'name' => $d->name, 'doctor_type' => 'especialista', 'active' => true,
            'has_office' => true, 'consulting_room_ids' => [$c->id],
        ])->assertSessionHasNoErrors();
        $this->assertTrue($d->fresh()->has_office);
        $this->assertSame([$c->id], $d->consultingRooms()->pluck('consulting_rooms.id')->all());

        // Desmarcar suelta el consultorio.
        $this->actingAs($this->admin)->put("/medicos/{$d->id}", [
            'name' => $d->name, 'doctor_type' => 'especialista', 'active' => true, 'has_office' => false,
        ]);
        $this->assertSame(0, $d->consultingRooms()->count());
    }

    public function test_consultorio_compartido_no_admite_dos_citas_a_la_vez(): void
    {
        [$a, $b] = [Doctor::factory()->create(), Doctor::factory()->create()];
        $c = $this->consultorio('Consultorio 2', [$a, $b]);

        $this->cita($c, $a, '10:00')->assertSessionHasNoErrors();
        $this->cita($c, $b, '10:15')->assertSessionHasErrors('consulting_room_id');
        $this->cita($c, $b, '10:30')->assertSessionHasNoErrors(); // pegada, no traslapa
        $this->assertSame(2, Appointment::count());
    }

    public function test_el_medico_no_puede_estar_en_dos_consultorios_ni_consultar_y_operar(): void
    {
        $d = Doctor::factory()->create();
        $c1 = $this->consultorio('Consultorio 3', [$d]);
        $c2 = $this->consultorio('Consultorio 4', [$d]);
        $this->cita($c1, $d, '09:00', 60)->assertSessionHasNoErrors();
        $this->cita($c2, $d, '09:30')->assertSessionHasErrors('doctor_id');

        // Cirugía del mismo médico (vía su cirujano del catálogo) de 12:00 a 14:00.
        $cirujano = Surgeon::create(['name' => $d->name, 'branch_id' => $this->branch->id, 'active' => true, 'doctor_id' => $d->id]);
        $room = OperatingRoom::create(['name' => 'Q1', 'branch_id' => $this->branch->id, 'active' => true]);
        $prog = fn (string $ini, string $fin) => $this->actingAs($this->admin)->post('/agenda-qx/surgeries', [
            'patient_id' => Patient::factory()->create()->id, 'branch_id' => $this->branch->id,
            'study_type_id' => StudyType::factory()->create(['is_qx' => true])->id,
            'payer_id' => Payer::factory()->create()->id, 'operating_room_id' => $room->id,
            'surgeon_id' => $cirujano->id,
            'scheduled_start' => now()->addDay()->setTimeFromTimeString($ini)->toDateTimeString(),
            'scheduled_end' => now()->addDay()->setTimeFromTimeString($fin)->toDateTimeString(),
        ]);
        $prog('12:00', '14:00')->assertSessionHasNoErrors();
        $this->cita($c1, $d, '13:00')->assertSessionHasErrors('doctor_id');

        // Y al revés: no se le programa cirugía encima de su consulta de las 9.
        $prog('08:30', '09:30')->assertSessionHasErrors('surgeon_id');
    }

    public function test_cancelar_libera_el_horario_y_pide_motivo(): void
    {
        $d = Doctor::factory()->create();
        $c = $this->consultorio('Consultorio 5', [$d]);
        $this->cita($c, $d, '11:00');
        $cita = Appointment::firstOrFail();

        $this->post("/agendas/citas/{$cita->id}/estatus", ['status' => 'cancelada'])->assertSessionHasErrors('cancellation_reason');
        $this->post("/agendas/citas/{$cita->id}/estatus", ['status' => 'cancelada', 'cancellation_reason' => 'Paciente reagenda'])->assertSessionHasNoErrors();
        $this->cita($c, $d, '11:00')->assertSessionHasNoErrors();
    }

    public function test_el_medico_debe_rentar_ese_consultorio(): void
    {
        $d = Doctor::factory()->create();
        $c = $this->consultorio('Consultorio 6');
        $this->cita($c, $d, '10:00')->assertSessionHasErrors('doctor_id');
    }

    public function test_agenda_predefinida_por_usuario(): void
    {
        $c = $this->consultorio('Consultorio 7');
        $this->actingAs($this->admin)->put('/agendas/predeterminada', ['agenda' => "consultorio:{$c->id}"])->assertRedirect();
        $this->assertSame("consultorio:{$c->id}", $this->admin->fresh()->default_agenda);

        $this->actingAs($this->admin->fresh())->get('/agendas')->assertOk()
            ->assertInertia(fn ($p) => $p->where('agenda', "consultorio:{$c->id}"));
        // AgendaQX sigue abriendo en quirófanos.
        $this->actingAs($this->admin->fresh())->get('/agenda-qx')->assertOk()
            ->assertInertia(fn ($p) => $p->where('agenda', 'qx'));

        $this->actingAs($this->admin)->put('/agendas/predeterminada', ['agenda' => 'consultorio:999'])->assertStatus(422);
    }
}
