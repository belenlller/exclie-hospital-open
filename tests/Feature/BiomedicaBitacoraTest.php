<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Equipment;
use App\Models\LogArea;
use App\Models\LogEntry;
use App\Models\OperatingRoom;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Setting;
use App\Models\StudyType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Bitácora biomédica (19-oct-2026): formato de inspección por norma y bloqueo del quirófano
 * SOLO cuando el equipo fuera de servicio es de primera necesidad.
 */
class BiomedicaBitacoraTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Branch $branch;

    private OperatingRoom $q1;

    private LogArea $area;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::set('quirofano_enabled', true);
        $this->admin = User::factory()->create(['role' => UserRole::ADMIN]);
        $this->branch = Branch::factory()->create();
        $this->q1 = OperatingRoom::create(['name' => 'Q1', 'branch_id' => $this->branch->id, 'active' => true]);
        $this->area = LogArea::create(['name' => 'Biomédica', 'active' => true, 'kind' => 'biomedica']);
    }

    private function equipo(string $name, bool $critico): Equipment
    {
        return Equipment::create(['name' => $name, 'branch_id' => $this->branch->id, 'active' => true,
            'modality_id' => \App\Models\Modality::factory()->create()->id,
            'operating_room_id' => $this->q1->id, 'critical_for_or' => $critico]);
    }

    private function inspeccion(Equipment $eq, string $result)
    {
        return $this->actingAs($this->admin)->post('/bitacoras', [
            'log_area_id' => $this->area->id, 'logged_at' => now()->format('Y-m-d H:i'),
            'content' => 'Revisión', 'equipment_id' => $eq->id,
            'inspection' => [
                'type' => 'correctivo', 'result' => $result, 'next_due' => '2026-12-01',
                'checks' => ['tierra' => ['r' => 'no_pasa', 'v' => '0.8'], 'inventado' => ['r' => 'pasa']],
            ],
        ]);
    }

    private function programar()
    {
        return $this->actingAs($this->admin)->post('/agenda-qx/surgeries', [
            'patient_id' => Patient::factory()->create()->id, 'branch_id' => $this->branch->id,
            'study_type_id' => StudyType::factory()->create(['is_qx' => true])->id,
            'payer_id' => Payer::factory()->create()->id, 'operating_room_id' => $this->q1->id,
            'scheduled_start' => now()->addDay()->setTime(9, 0)->toDateTimeString(),
            'scheduled_end' => now()->addDay()->setTime(10, 0)->toDateTimeString(),
        ]);
    }

    public function test_equipo_de_primera_necesidad_fuera_de_servicio_bloquea_y_se_libera(): void
    {
        $maquina = $this->equipo('Máquina de anestesia', true);
        $this->inspeccion($maquina, 'fuera_servicio')->assertSessionHasNoErrors();

        $e = LogEntry::firstOrFail();
        $this->assertSame('0.8', $e->inspection['checks']['tierra']['v']);
        $this->assertArrayNotHasKey('inventado', $e->inspection['checks'], 'Solo parámetros del protocolo.');
        $this->assertSame('fuera_de_servicio', $maquina->fresh()->service_status);
        $this->assertSame('2026-12-01', $maquina->fresh()->next_maintenance_on->format('Y-m-d'));

        $this->programar()->assertSessionHasErrors('operating_room_id');

        $this->inspeccion($maquina, 'apto')->assertSessionHasNoErrors();
        $this->assertSame('operativo', $maquina->fresh()->service_status);
        $this->programar()->assertSessionHasNoErrors();
    }

    public function test_equipo_que_no_es_de_primera_necesidad_solo_avisa(): void
    {
        $torre = $this->equipo('Torre de endoscopia', false);
        $this->inspeccion($torre, 'fuera_servicio');
        $this->assertSame('fuera_de_servicio', $torre->fresh()->service_status);

        $this->programar()->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->get('/agenda-qx')->assertOk()
            ->assertInertia(fn ($p) => $p->where('equipmentWarnings.0.name', 'Torre de endoscopia'));
    }

    public function test_la_bitacora_sigue_siendo_libre_sin_formato(): void
    {
        $this->actingAs($this->admin)->post('/bitacoras', [
            'log_area_id' => $this->area->id, 'logged_at' => now()->format('Y-m-d H:i'), 'content' => 'Nota libre',
        ])->assertSessionHasNoErrors();
        $this->assertNull(LogEntry::firstOrFail()->inspection);
    }
}
