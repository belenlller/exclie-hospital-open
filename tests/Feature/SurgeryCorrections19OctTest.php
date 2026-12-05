<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditLog;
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
 * Correcciones del recorrido con el personal (19-oct-2026):
 *  · dos ayudantes y más de un tipo de anestesia al programar;
 *  · la hoja trans-operatoria con todas las horas del papel (faltaba TÉRMINO DE ANESTESIA) y
 *    la posibilidad de asentar la hora anotada, no solo la del momento del clic.
 */
class SurgeryCorrections19OctTest extends TestCase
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

    private function programar(array $extra = []): \Illuminate\Testing\TestResponse
    {
        $room = OperatingRoom::create(['name' => 'Q1', 'branch_id' => $this->branch->id, 'active' => true]);

        return $this->actingAs($this->admin)->post('/agenda-qx/surgeries', array_merge([
            'patient_id' => Patient::factory()->create()->id,
            'branch_id' => $this->branch->id,
            'study_type_id' => StudyType::factory()->create(['is_qx' => true])->id,
            'payer_id' => Payer::factory()->create(['name' => 'Público en General'])->id,
            'operating_room_id' => $room->id,
            'scheduled_start' => now()->subHours(3)->toDateTimeString(),
            'scheduled_end' => now()->subHour()->toDateTimeString(),
        ], $extra));
    }

    private function cirujano(string $n): Surgeon
    {
        return Surgeon::create(['name' => $n, 'branch_id' => $this->branch->id, 'active' => true]);
    }

    public function test_dos_ayudantes_y_dos_tipos_de_anestesia(): void
    {
        $a = $this->cirujano('Ayudante Uno');
        $b = $this->cirujano('Ayudante Dos');

        $this->programar([
            'assistant_surgeon_id' => $a->id, 'second_assistant_surgeon_id' => $b->id,
            'anesthesia_types' => ['local', 'general'],
        ])->assertSessionHasNoErrors();

        $s = Surgery::firstOrFail();
        $this->assertSame($b->id, $s->second_assistant_surgeon_id);
        $this->assertSame('General + Local', $s->anesthesia_type, 'En el orden del catálogo, no en el del clic.');
    }

    public function test_el_segundo_ayudante_no_puede_repetir_al_primero(): void
    {
        $a = $this->cirujano('Ayudante Uno');
        $this->programar(['assistant_surgeon_id' => $a->id, 'second_assistant_surgeon_id' => $a->id])
            ->assertSessionHasErrors('second_assistant_surgeon_id');
        $this->assertSame(0, Surgery::count());
    }

    public function test_horas_desde_enfermeria_con_termino_de_anestesia_y_hora_capturada(): void
    {
        $this->programar()->assertSessionHasNoErrors();
        $s = Surgery::firstOrFail();
        $url = "/studies/{$s->study_id}/surgery-times";

        // En orden: sin ingreso a sala no hay anestesia, ni término sin inicio.
        $this->post($url, ['mark' => 'anesthesia_end'])->assertSessionHasErrors('error');

        $hora = now()->subMinutes(90)->format('H:i');
        $this->post($url, ['mark' => 'entered_room', 'at' => $hora])->assertSessionHasNoErrors();
        $this->post($url, ['mark' => 'anesthesia'])->assertSessionHasNoErrors();
        $this->post($url, ['mark' => 'anesthesia_end'])->assertSessionHasNoErrors();

        $s->refresh();
        $this->assertSame($hora, $s->entered_room_at->format('H:i'));
        $this->assertNotNull($s->anesthesia_end);
        $this->assertTrue(AuditLog::where('action', 'SURGERY_TIME')->where('description', 'like', '%hora capturada%')->exists());

        // Una hora futura no se acepta.
        $antes = $s->anesthesia_start;
        $this->post($url, ['mark' => 'anesthesia', 'at' => now()->addMinutes(30)->format('H:i')])->assertSessionHasErrors('error');
        $this->assertEquals($antes, $s->fresh()->anesthesia_start);

        // La hoja trans-operatoria las imprime.
        $this->get("/studies/{$s->study_id}/print/registro-transoperatorio")
            ->assertOk()->assertSee('Término de anestesia')->assertSee($hora);
    }
}
