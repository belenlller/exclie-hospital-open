<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\OperatingRoom;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Setting;
use App\Models\StudyType;
use App\Models\Surgeon;
use App\Models\Surgery;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * LO QUE UNA AGENDA DE QUIRÓFANO NO PUEDE ACEPTAR.
 *
 * ── DE DÓNDE SALE ────────────────────────────────────────────────────────────────────
 * Beta test del 03-sep-2026, BT-022 y BT-024. La agenda quirúrgica aceptaba dos cosas que en
 * una clínica con un solo quirófano son el error operativo más caro que existe:
 *
 *  · BT-022 — programar una cirugía SIN quirófano. El servidor respondía 200 y la cirugía
 *    desaparecía del tablero: la vista por recurso sólo pinta lo que tiene recurso. Existía,
 *    era cobrable, y el quirófano no la veía.
 *  · BT-024 — dos cirugías en el MISMO quirófano a la MISMA hora, sin un solo aviso. Dos
 *    pacientes en ayuno, dos equipos, un quirófano.
 *
 * Ninguno de los seis sistemas de la familia validaba el traslape.
 */
class SurgeryScheduleGuardsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Branch $branch;

    private Payer $payer;

    private StudyType $servicio;

    private OperatingRoom $quirofano;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::set('quirofano_enabled', true);

        $this->admin = User::factory()->create(['role' => UserRole::ADMIN]);
        $this->branch = Branch::factory()->create(['name' => 'Unidad Principal']);
        $this->payer = Payer::factory()->create(['name' => 'Público en General']);
        $this->servicio = StudyType::factory()->create(['name' => 'Rinoplastia funcional', 'is_qx' => true]);
        $this->quirofano = OperatingRoom::create([
            'name' => 'Quirófano 1', 'branch_id' => $this->branch->id, 'active' => true,
        ]);
    }

    /** @return array<string, mixed> */
    private function programacion(string $inicio, string $fin, array $extra = []): array
    {
        return array_merge([
            'patient_id' => Patient::factory()->create()->id,
            'branch_id' => $this->branch->id,
            'study_type_id' => $this->servicio->id,
            'payer_id' => $this->payer->id,
            'operating_room_id' => $this->quirofano->id,
            'scheduled_start' => $inicio,
            'scheduled_end' => $fin,
        ], $extra);
    }

    private function dia(string $hora): string
    {
        return now()->addDay()->setTimeFromTimeString($hora)->toDateTimeString();
    }

    public function test_no_se_programa_una_cirugia_sin_quirofano(): void
    {
        $this->actingAs($this->admin)
            ->post('/agenda-qx/surgeries', $this->programacion($this->dia('09:00'), $this->dia('11:00'), [
                'operating_room_id' => null,
            ]))
            ->assertSessionHasErrors('operating_room_id');

        $this->assertSame(0, Surgery::count(), 'Se programó una cirugía sin quirófano.');
    }

    public function test_no_se_programan_dos_cirugias_en_el_mismo_quirofano_a_la_misma_hora(): void
    {
        $this->actingAs($this->admin)
            ->post('/agenda-qx/surgeries', $this->programacion($this->dia('09:00'), $this->dia('11:30')))
            ->assertSessionHasNoErrors();

        // Se mete DENTRO de la anterior: 09:30–10:30 contra 09:00–11:30.
        $this->actingAs($this->admin)
            ->post('/agenda-qx/surgeries', $this->programacion($this->dia('09:30'), $this->dia('10:30')))
            ->assertSessionHasErrors('operating_room_id');

        $this->assertSame(1, Surgery::count(), 'Se aceptó una doble reserva del quirófano.');
    }

    public function test_dos_cirugias_pegadas_pero_sin_traslape_si_se_permiten(): void
    {
        $this->actingAs($this->admin)
            ->post('/agenda-qx/surgeries', $this->programacion($this->dia('09:00'), $this->dia('11:00')))
            ->assertSessionHasNoErrors();

        // Empieza exactamente cuando termina la anterior: no es traslape.
        $this->actingAs($this->admin)
            ->post('/agenda-qx/surgeries', $this->programacion($this->dia('11:00'), $this->dia('12:30')))
            ->assertSessionHasNoErrors();

        $this->assertSame(2, Surgery::count());
    }

    public function test_una_cirugia_cancelada_no_bloquea_el_horario(): void
    {
        $this->actingAs($this->admin)
            ->post('/agenda-qx/surgeries', $this->programacion($this->dia('09:00'), $this->dia('11:00')));
        Surgery::latest('id')->first()->update(['status' => 'cancelada']);

        $this->actingAs($this->admin)
            ->post('/agenda-qx/surgeries', $this->programacion($this->dia('09:30'), $this->dia('10:30')))
            ->assertSessionHasNoErrors();

        $this->assertSame(2, Surgery::count());
    }

    /**
     * El cirujano tampoco puede estar en dos quirófanos a la vez. Es el mismo choque, con
     * otro recurso: una persona.
     */
    public function test_el_mismo_cirujano_no_puede_operar_dos_cirugias_a_la_vez(): void
    {
        $otroQuirofano = OperatingRoom::create([
            'name' => 'Quirófano 2', 'branch_id' => $this->branch->id, 'active' => true,
        ]);
        $cirujano = Surgeon::create([
            'name' => 'Dr. Emiliano Vargas Sotelo', 'branch_id' => $this->branch->id, 'active' => true,
        ]);

        $this->actingAs($this->admin)
            ->post('/agenda-qx/surgeries', $this->programacion($this->dia('09:00'), $this->dia('11:00'), [
                'surgeon_id' => $cirujano->id,
            ]))
            ->assertSessionHasNoErrors();

        $this->actingAs($this->admin)
            ->post('/agenda-qx/surgeries', $this->programacion($this->dia('10:00'), $this->dia('12:00'), [
                'operating_room_id' => $otroQuirofano->id,
                'surgeon_id' => $cirujano->id,
            ]))
            ->assertSessionHasErrors('surgeon_id');

        $this->assertSame(1, Surgery::count());
    }
}
