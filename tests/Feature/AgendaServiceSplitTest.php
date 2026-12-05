<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Modality;
use App\Models\OperatingRoom;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Setting;
use App\Models\Study;
use App\Models\StudyType;
use App\Models\Surgery;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * M1 · Dos agendas, y cada servicio sabe a cuál va.
 *
 * En la clínica las dos agendas son **AgendaQX** (`/agenda-qx`, programa cirugías en
 * quirófano) y la **Lista de Trabajo** (`/main`, la agenda estándar: recepción registra
 * ahí el procedimiento de consultorio). `study_types.is_qx` decide a cuál va cada
 * servicio, y la separación se sostiene en el SERVIDOR: filtrar el `<select>` no basta,
 * un POST directo o un formulario viejo en caché colaría el servicio equivocado.
 *
 * Se prueban las dos direcciones (lo que cada agenda OFRECE y lo que ACEPTA), el mensaje
 * de rechazo (que dice A DÓNDE va el servicio), la excepción del estudio que nació en
 * AgendaQX, y que el buscador de paciente traiga los recientes SIN teclear nada.
 */
class AgendaServiceSplitTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private Payer $payer;

    private StudyType $quirurgico;

    private StudyType $consultorio;

    private OperatingRoom $quirofano;

    protected function setUp(): void
    {
        parent::setUp();

        // AgendaQX vive tras el feature flag `quirofano_enabled` (404 si está apagado).
        Setting::set('quirofano_enabled', true);

        $this->branch = Branch::create(['name' => 'Unidad Centro']);
        $this->payer = Payer::create(['name' => 'Público en General', 'active' => true]);

        $qx = Modality::create(['code' => 'QX', 'name' => 'Cirugía', 'active' => true]);
        $consulta = Modality::create(['code' => 'CON', 'name' => 'Consulta', 'active' => true]);

        $this->quirurgico = StudyType::create([
            'modality_id' => $qx->id, 'name' => 'Rinoplastia funcional',
            'is_interpretable' => true, 'is_qx' => true, 'active' => true,
        ]);
        $this->consultorio = StudyType::create([
            'modality_id' => $consulta->id, 'name' => 'Aplicación de toxina botulínica',
            'is_interpretable' => false, 'is_qx' => false, 'active' => true,
        ]);

        // Desde BT-022 el quirófano es obligatorio al programar: sin él la cirugía no
        // aparecería en el tablero, que es la vista por recurso.
        $this->quirofano = OperatingRoom::create([
            'branch_id' => $this->branch->id, 'name' => 'Quirófano 1', 'code' => 'Q1', 'active' => true,
        ]);
    }

    private function admin(): User
    {
        return User::factory()->create([
            'role' => UserRole::ADMIN,
            'active' => true,
            'branch_id' => $this->branch->id,
        ]);
    }

    private function patient(string $first = 'Juana'): Patient
    {
        return Patient::create([
            'first_name' => $first,
            'paternal_last_name' => 'Pérez',
            'birth_date' => '1985-04-12',
            'municipality' => 'CHIHUAHUA',
            'phone_primary' => '6141234567',
        ]);
    }

    /** Payload mínimo válido de la Hoja de Programación Quirúrgica. */
    private function surgeryPayload(Patient $patient, StudyType $service): array
    {
        return [
            'patient_id' => $patient->id,
            'branch_id' => $this->branch->id,
            'study_type_id' => $service->id,
            'payer_id' => $this->payer->id,
            'operating_room_id' => $this->quirofano->id,
            'scheduled_start' => '2026-09-10 09:00:00',
            'scheduled_end' => '2026-09-10 11:00:00',
            'priority' => 'electiva',
        ];
    }

    /** Payload mínimo válido del alta de recepción (Lista de Trabajo). */
    private function studyPayload(Patient $patient, StudyType $service): array
    {
        return [
            'patient_id' => $patient->id,
            'branch_id' => $this->branch->id,
            'payer_id' => $this->payer->id,
            'study_type_ids' => [$service->id],
        ];
    }

    // ── Lo que cada agenda OFRECE ───────────────────────────────────────────

    public function test_agenda_qx_solo_ofrece_los_servicios_quirurgicos(): void
    {
        $this->actingAs($this->admin())
            ->get('/agenda-qx')
            ->assertOk()
            ->assertInertia(function (AssertableInertia $page) {
                $names = collect($page->toArray()['props']['services'])->pluck('name');
                $this->assertTrue($names->contains('Rinoplastia funcional'));
                $this->assertFalse($names->contains('Aplicación de toxina botulínica'));
            });
    }

    public function test_la_lista_de_trabajo_marca_cada_servicio_con_su_agenda(): void
    {
        // El catálogo completo viaja (el panel de un estudio ya registrado lo necesita),
        // pero cada fila dice a qué agenda va: el buscador del alta filtra con `is_qx`.
        $this->actingAs($this->admin())
            ->get('/main')
            ->assertOk()
            ->assertInertia(function (AssertableInertia $page) {
                $types = collect($page->toArray()['props']['catalogs']['studyTypes'])->keyBy('name');
                $this->assertTrue((bool) $types['Rinoplastia funcional']['is_qx']);
                $this->assertFalse((bool) $types['Aplicación de toxina botulínica']['is_qx']);
            });
    }

    // ── Lo que cada agenda ACEPTA (la compuerta del servidor) ───────────────

    public function test_agenda_qx_rechaza_un_servicio_de_consultorio_y_dice_a_donde_va(): void
    {
        $patient = $this->patient();

        $response = $this->actingAs($this->admin())
            ->post('/agenda-qx/surgeries', $this->surgeryPayload($patient, $this->consultorio));

        $response->assertSessionHasErrors('study_type_id');
        // En este hospital el consultorio se agenda en Consulta Externa.
        $this->assertStringContainsString(
            'Consulta Externa',
            session('errors')->first('study_type_id'),
        );
        $this->assertDatabaseCount('surgeries', 0);
        $this->assertDatabaseCount('studies', 0);
    }

    public function test_agenda_qx_acepta_el_servicio_quirurgico(): void
    {
        $patient = $this->patient();

        $this->actingAs($this->admin())
            ->post('/agenda-qx/surgeries', $this->surgeryPayload($patient, $this->quirurgico))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseCount('surgeries', 1);
        $study = Study::firstOrFail();
        $this->assertSame([$this->quirurgico->id], $study->studyTypes->pluck('id')->all());
    }

    public function test_la_lista_de_trabajo_rechaza_un_servicio_quirurgico_y_dice_a_donde_va(): void
    {
        $patient = $this->patient();

        $response = $this->actingAs($this->admin())
            ->post('/studies', $this->studyPayload($patient, $this->quirurgico));

        $response->assertSessionHasErrors('study_type_ids');
        $this->assertStringContainsString(
            'AgendaQX',
            session('errors')->first('study_type_ids'),
        );
        $this->assertDatabaseCount('studies', 0);
    }

    public function test_la_lista_de_trabajo_acepta_el_servicio_de_consultorio(): void
    {
        $patient = $this->patient();

        $this->actingAs($this->admin())
            ->post('/studies', $this->studyPayload($patient, $this->consultorio))
            ->assertSessionHasNoErrors();

        $study = Study::firstOrFail();
        $this->assertSame([$this->consultorio->id], $study->studyTypes->pluck('id')->all());
    }

    public function test_el_guardar_de_recepcion_conserva_el_servicio_del_estudio_que_nacio_en_agenda_qx(): void
    {
        $patient = $this->patient();
        $admin = $this->admin();

        // La cirugía se programa en AgendaQX: el estudio nace con su servicio quirúrgico.
        $this->actingAs($admin)
            ->post('/agenda-qx/surgeries', $this->surgeryPayload($patient, $this->quirurgico))
            ->assertSessionHasNoErrors();

        $study = Study::firstOrFail();

        // Ese mismo estudio pasa por el GUARDAR de recepción: no puede rechazarse a sí mismo.
        $this->actingAs($admin)
            ->put("/studies/{$study->id}", [
                'patient_id' => $patient->id,
                'payer_id' => $this->payer->id,
                'study_date' => '2026-09-10 09:00:00',
                'study_type_ids' => [$this->quirurgico->id],
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame(
            [$this->quirurgico->id],
            $study->fresh()->studyTypes->pluck('id')->all(),
        );
    }

    public function test_el_guardar_de_recepcion_no_deja_agregar_un_servicio_quirurgico_nuevo(): void
    {
        $patient = $this->patient();
        $admin = $this->admin();

        $this->actingAs($admin)
            ->post('/studies', $this->studyPayload($patient, $this->consultorio))
            ->assertSessionHasNoErrors();

        $study = Study::firstOrFail();

        $this->actingAs($admin)
            ->put("/studies/{$study->id}", [
                'patient_id' => $patient->id,
                'payer_id' => $this->payer->id,
                'study_date' => '2026-09-10 09:00:00',
                'study_type_ids' => [$this->consultorio->id, $this->quirurgico->id],
            ])
            ->assertSessionHasErrors('study_type_ids');

        $this->assertSame(
            [$this->consultorio->id],
            $study->fresh()->studyTypes->pluck('id')->all(),
        );
    }

    // ── El buscador de paciente: recientes AL ABRIR, sin teclear ────────────

    public function test_la_lista_de_trabajo_manda_los_pacientes_recientes_sin_teclear(): void
    {
        $this->patient('Modesta');

        $this->actingAs($this->admin())
            ->get('/main')
            ->assertOk()
            ->assertInertia(function (AssertableInertia $page) {
                $patients = collect($page->toArray()['props']['patients']);
                $this->assertNotEmpty($patients, 'El picker abre sin recientes: vuelve el campo vacío.');
                $this->assertTrue($patients->pluck('full_name')->contains(fn ($n) => str_contains($n, 'Modesta')));
            });
    }

    public function test_agenda_qx_manda_los_pacientes_recientes_sin_teclear(): void
    {
        $this->patient('Ruperta');

        $this->actingAs($this->admin())
            ->get('/agenda-qx')
            ->assertOk()
            ->assertInertia(function (AssertableInertia $page) {
                $patients = collect($page->toArray()['props']['patients']);
                $this->assertNotEmpty($patients);
                $this->assertTrue($patients->pluck('full_name')->contains(fn ($n) => str_contains($n, 'Ruperta')));
            });
    }

    // ── La clasificación es DATO: se corrige a mano en Catálogos ────────────

    public function test_catalogos_guarda_la_casilla_es_qx(): void
    {
        $admin = $this->admin();

        // Se reclasifica un servicio mal marcado: de quirófano a consultorio.
        $this->actingAs($admin)
            ->post('/catalogs/services', [
                'id' => $this->quirurgico->id,
                'name' => $this->quirurgico->name,
                'modality_id' => $this->quirurgico->modality_id,
                'is_interpretable' => true,
                'is_qx' => false,
                'active' => true,
            ])
            ->assertSessionHasNoErrors();

        $this->assertFalse($this->quirurgico->fresh()->is_qx);

        // Y de vuelta: la casilla manda en las dos direcciones.
        $this->actingAs($admin)
            ->post('/catalogs/services', [
                'id' => $this->consultorio->id,
                'name' => $this->consultorio->name,
                'modality_id' => $this->consultorio->modality_id,
                'is_interpretable' => false,
                'is_qx' => true,
                'active' => true,
            ])
            ->assertSessionHasNoErrors();

        $this->assertTrue($this->consultorio->fresh()->is_qx);
    }

    public function test_los_scopes_parten_el_catalogo_en_dos(): void
    {
        $this->assertSame(
            [$this->quirurgico->id],
            StudyType::quirurgico()->pluck('id')->all(),
        );
        $this->assertSame(
            [$this->consultorio->id],
            StudyType::consultorio()->pluck('id')->all(),
        );
        $this->assertSame('Quirófano', $this->quirurgico->agenda_label);
        $this->assertSame('Consultorio', $this->consultorio->agenda_label);
    }

    public function test_el_servicio_nuevo_nace_de_consultorio(): void
    {
        // Default de la columna: lo quirúrgico se marca a propósito, nunca por descuido.
        $nuevo = StudyType::create([
            'modality_id' => $this->consultorio->modality_id,
            'name' => 'Curación menor',
            'is_interpretable' => false,
            'active' => true,
        ]);

        $this->assertFalse($nuevo->fresh()->is_qx);
    }

    // ── Regresión: la cirugía sigue apareciendo en la Lista de Trabajo ──────

    public function test_la_cirugia_programada_sigue_saliendo_en_la_lista_de_trabajo(): void
    {
        $patient = $this->patient();
        $admin = $this->admin();


        $this->actingAs($admin)
            ->post('/agenda-qx/surgeries', $this->surgeryPayload($patient, $this->quirurgico))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseCount('surgeries', 1);
        $surgery = Surgery::firstOrFail();

        $this->actingAs($admin)
            ->get('/main?start_date=2026-09-10&end_date=2026-09-10')
            ->assertOk()
            ->assertInertia(function (AssertableInertia $page) use ($surgery) {
                $ids = collect($page->toArray()['props']['studies'])->pluck('id');
                $this->assertTrue($ids->contains($surgery->study_id));
            });
    }
}
