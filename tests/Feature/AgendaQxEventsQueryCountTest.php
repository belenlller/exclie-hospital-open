<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\OperatingRoom;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Setting;
use App\Models\Study;
use App\Models\Surgery;
use App\Models\SurgicalChecklist;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * EL CALENDARIO QUIRÚRGICO NO HACE UNA CONSULTA POR CIRUGÍA (revisión de rendimiento, 23-nov-2026).
 *
 * `GET /agenda-qx/events` calculaba `timeOutReady` con un `SurgicalChecklist::where(...)->first()`
 * por evento: un mes con 200 cirugías eran 200 consultas extra. Ahora el checklist viaja precargado
 * con `study.surgicalChecklist`. Se prueba que el resultado por cirugía no cambia (sin estudio,
 * sin checklist, time out incompleto y completo) y que el número de consultas no crece con los
 * eventos.
 */
class AgendaQxEventsQueryCountTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Branch $branch;

    private OperatingRoom $quirofano;

    private Payer $payer;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::set('quirofano_enabled', true);

        $this->admin = User::factory()->create(['role' => UserRole::ADMIN]);
        $this->branch = Branch::factory()->create();
        $this->quirofano = OperatingRoom::create(['name' => 'Quirófano 1', 'branch_id' => $this->branch->id, 'active' => true]);
        $this->payer = Payer::factory()->create();
    }

    /** @param  array<string, string|null>|null  $timeOut  null = sin checklist */
    private function cirugia(bool $conEstudio = true, ?array $timeOut = null): Surgery
    {
        $paciente = Patient::factory()->create();
        $estudio = $conEstudio ? Study::factory()->create([
            'patient_id' => $paciente->id, 'branch_id' => $this->branch->id, 'payer_id' => $this->payer->id,
        ]) : null;

        if ($estudio && $timeOut !== null) {
            SurgicalChecklist::create(['study_id' => $estudio->id, 'time_out' => $timeOut]);
        }

        return Surgery::create([
            'patient_id' => $paciente->id,
            'study_id' => $estudio?->id,
            'branch_id' => $this->branch->id,
            'operating_room_id' => $this->quirofano->id,
            'scheduled_start' => now()->startOfMonth()->addDays(2)->setTime(9, 0),
            'estimated_minutes' => 60,
            'status' => 'programada',
            'priority' => 'electiva',
        ]);
    }

    /** @return array<string, array{answer: string}> */
    private function timeOut(bool $completo): array
    {
        $items = array_keys(SurgicalChecklist::ITEMS['time_out']);
        if (! $completo) {
            array_pop($items);
        }

        return collect($items)->mapWithKeys(fn ($k) => [$k => ['answer' => 'si']])->all();
    }

    /** @return array{0: array<int, bool>, 1: int} timeOutReady por id de cirugía y consultas hechas */
    private function eventos(): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $resp = $this->actingAs($this->admin)->getJson('/agenda-qx/events?'.http_build_query([
            'start' => now()->startOfMonth()->toDateString(),
            'end' => now()->endOfMonth()->toDateString(),
        ]));
        $consultas = count(DB::getQueryLog());
        DB::disableQueryLog();

        $resp->assertOk();

        return [collect($resp->json())->mapWithKeys(fn ($e) => [$e['id'] => $e['extendedProps']['timeOutReady']])->all(), $consultas];
    }

    public function test_time_out_ready_por_cirugia_no_cambia(): void
    {
        $sinEstudio = $this->cirugia(conEstudio: false);
        $sinChecklist = $this->cirugia();
        $incompleto = $this->cirugia(timeOut: $this->timeOut(false));
        $completo = $this->cirugia(timeOut: $this->timeOut(true));

        [$listo] = $this->eventos();

        $this->assertTrue($listo[$sinEstudio->id], 'Sin estudio ligado no hay checklist que exigir (legado).');
        $this->assertFalse($listo[$sinChecklist->id], 'Sin checklist el time out no está validado.');
        $this->assertFalse($listo[$incompleto->id], 'Un time out con un ítem sin respuesta no está validado.');
        $this->assertTrue($listo[$completo->id]);
    }

    public function test_las_consultas_no_crecen_con_las_cirugias(): void
    {
        $this->cirugia(timeOut: $this->timeOut(true));
        $this->cirugia(timeOut: $this->timeOut(false));
        $this->eventos(); // la primera petición calienta caché y ajustes; no se cuenta
        [, $conDos] = $this->eventos();

        foreach (range(1, 6) as $i) {
            $this->cirugia(timeOut: $this->timeOut($i % 2 === 0));
        }
        [$listo, $conOcho] = $this->eventos();

        $this->assertCount(8, $listo);
        $this->assertSame($conDos, $conOcho, "Con 2 cirugías hubo {$conDos} consultas y con 8 hubo {$conOcho}: volvió el N+1.");
    }
}
