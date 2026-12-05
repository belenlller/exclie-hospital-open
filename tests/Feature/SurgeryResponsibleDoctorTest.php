<?php

namespace Tests\Feature;

use App\Domain\Reports\ReportFilters;
use App\Domain\Reports\SabanaService;
use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\OperatingRoom;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Study;
use App\Models\StudyType;
use App\Models\Surgeon;
use App\Models\Setting;
use App\Models\Surgery;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * EL MÉDICO ES DUEÑO DE SU CIRUGÍA.
 *
 * ── DE DÓNDE SALE ────────────────────────────────────────────────────────────────────
 * Beta test del 03-sep-2026. AgendaQX creaba el estudio sin
 * `studies.radiologist_id`, y ese campo es el que decide dos cosas distintas:
 *
 *  · qué ve un médico en la bandeja de Procedimientos y qué expediente puede imprimir
 *    (`StudyPolicy::view` + `InterpretationController::index`), y
 *  · bajo qué nombre agrupan los reportes «por médico responsable».
 *
 * Con el hueco, el usuario médico entraba y su bandeja salía vacía —«No se encontraron
 * procedimientos en este rango»— aunque tuviera cirugías programadas ese día, y los reportes
 * del mes entero se agrupaban bajo «—». El único que podía trabajar el expediente era el
 * administrador, y de ahí venía la receta firmada por «Admin del Sistema».
 */
class SurgeryResponsibleDoctorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // El módulo de quirófanos es una bandera del sistema; sin ella la ruta responde 404.
        Setting::set('quirofano_enabled', true);
    }

    private function armaCirugia(?User $cuentaDelCirujano): array
    {
        $branch = Branch::factory()->create(['name' => 'Unidad Principal']);
        $payer = Payer::factory()->create(['name' => 'Público en General']);
        $patient = Patient::factory()->create();
        $servicio = StudyType::factory()->create(['name' => 'Lipoescultura de abdomen', 'is_qx' => true]);
        // El quirófano es obligatorio al programar desde BT-022.
        $quirofano = OperatingRoom::create(['name' => 'Quirófano 1', 'branch_id' => $branch->id, 'active' => true]);
        $cirujano = Surgeon::create([
            'name' => 'Dr. Emiliano Vargas Sotelo',
            'branch_id' => $branch->id,
            'professional_id' => '0000001',
            'active' => true,
            'user_id' => $cuentaDelCirujano?->id,
        ]);

        return compact('branch', 'payer', 'patient', 'servicio', 'cirujano', 'quirofano');
    }

    public function test_al_programar_la_cirugia_el_estudio_queda_a_nombre_del_cirujano(): void
    {
        $medico = User::factory()->create(['role' => UserRole::MEDICO]);
        $admin = User::factory()->create(['role' => UserRole::ADMIN]);
        ['branch' => $branch, 'payer' => $payer, 'patient' => $patient, 'servicio' => $servicio,
            'cirujano' => $cirujano, 'quirofano' => $quirofano] = $this->armaCirugia($medico);

        $this->actingAs($admin)->post('/agenda-qx/surgeries', [
            'patient_id' => $patient->id,
            'branch_id' => $branch->id,
            'study_type_id' => $servicio->id,
            'payer_id' => $payer->id,
            'surgeon_id' => $cirujano->id,
            'operating_room_id' => $quirofano->id,
            'scheduled_start' => now()->addDay()->setTime(9, 0)->toDateTimeString(),
            'scheduled_end' => now()->addDay()->setTime(11, 0)->toDateTimeString(),
        ]);

        $study = Study::latest('id')->first();

        $this->assertNotNull($study, 'La cirugía no creó su estudio.');
        $this->assertSame(
            $medico->id,
            $study->radiologist_id,
            'El estudio nació sin médico responsable: el cirujano tiene cuenta y no se apuntó. '.
            'Con este hueco el médico no ve su propia cirugía.'
        );
    }

    public function test_si_el_cirujano_no_tiene_cuenta_el_estudio_no_inventa_responsable(): void
    {
        $admin = User::factory()->create(['role' => UserRole::ADMIN]);
        ['branch' => $branch, 'payer' => $payer, 'patient' => $patient, 'servicio' => $servicio,
            'cirujano' => $cirujano, 'quirofano' => $quirofano] = $this->armaCirugia(null);

        $this->actingAs($admin)->post('/agenda-qx/surgeries', [
            'patient_id' => $patient->id,
            'branch_id' => $branch->id,
            'study_type_id' => $servicio->id,
            'payer_id' => $payer->id,
            'surgeon_id' => $cirujano->id,
            'operating_room_id' => $quirofano->id,
            'scheduled_start' => now()->addDay()->setTime(9, 0)->toDateTimeString(),
            'scheduled_end' => now()->addDay()->setTime(11, 0)->toDateTimeString(),
        ]);

        $this->assertNull(
            Study::latest('id')->first()?->radiologist_id,
            'Sin cuenta ligada no se debe inventar un responsable: el vínculo se administra '.
            'desde Catálogos → Personal quirúrgico.'
        );
    }

    /**
     * aunque el cirujano NO tenga cuenta de usuario, el reporte debe nombrarlo.
     *
     * Es el caso normal del primer mes: el equipo quirúrgico se captura antes que las cuentas.
     * Que la columna «Médico responsable» diga «—» para todo el periodo vuelve inservibles
     * cuatro reportes (sábana, productividad, rentabilidad y directivo) por un dato que sí
     * existe una tabla más allá.
     */
    public function test_el_reporte_nombra_al_cirujano_aunque_no_tenga_cuenta(): void
    {
        ['branch' => $branch, 'payer' => $payer, 'patient' => $patient, 'servicio' => $servicio,
            'cirujano' => $cirujano, 'quirofano' => $quirofano] = $this->armaCirugia(null);

        $study = Study::create([
            'patient_id' => $patient->id,
            'branch_id' => $branch->id,
            'payer_id' => $payer->id,
            'study_date' => now(),
            'status' => StudyStatus::AGENDADO,
        ]);
        $study->studyTypes()->attach($servicio->id);
        Surgery::create([
            'study_id' => $study->id,
            'patient_id' => $patient->id,
            'branch_id' => $branch->id,
            'surgeon_id' => $cirujano->id,
            'payer_id' => $payer->id,
            'scheduled_start' => now(),
            'scheduled_end' => now()->addHours(2),
            'status' => 'por_confirmar',
        ]);

        $lineas = app(SabanaService::class)->build(new ReportFilters(
            now()->subDay()->toDateString(),
            now()->addDay()->toDateString(),
            null,
        ))['lines'];

        $this->assertNotEmpty($lineas, 'La sábana no devolvió la cirugía.');
        $this->assertSame(
            'Dr. Emiliano Vargas Sotelo',
            $lineas[0]['surgeon'],
            'El reporte dejó la columna «Médico responsable» en «—» teniendo cirujano asignado.'
        );
    }
}
