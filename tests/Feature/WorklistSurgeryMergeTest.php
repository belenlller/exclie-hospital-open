<?php

namespace Tests\Feature;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Modality;
use App\Models\OperatingRoom;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Study;
use App\Models\StudyType;
use App\Models\Surgery;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * M2(b) — FUSIÓN DE LA LISTA DE TRABAJO.
 *
 * Causa raíz medida en ESTE árbol (HIS base): la cirugía de AgendaQX SÍ nace como estudio
 * (AgendaQxController::store crea el Study y la Surgery en la misma transacción, con
 * `study_date = scheduled_start`). El problema nunca fue que faltara el estudio, sino que
 * /main es una VENTANA DE HOY (start_date y end_date caen por default a `today`) y la
 * cirugía electiva se agenda con días o semanas de anticipación: su `study_date` futuro
 * cae fuera del rango y la fila desaparece.
 *
 * El arreglo espeja el precedente que ya existía para la búsqueda por texto: pedir
 * explícitamente el origen `qx` SIN fechas ABRE la ventana. La agenda "estándar" de
 * el HIS base no es un controlador aparte (no hay OutpatientController): es el alta directa
 * de la Lista de Trabajo (POST /studies), por eso `consultorio` se deriva de NO tener
 * cirugía ligada.
 */
class WorklistSurgeryMergeTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private Payer $payer;

    private StudyType $type;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::create(['name' => 'Unidad Central']);
        $this->payer = Payer::create(['name' => 'Particular']);
        $modality = Modality::create(['name' => 'Cirugía General', 'code' => 'CIRG', 'active' => true]);
        $this->type = StudyType::create([
            'modality_id' => $modality->id,
            'name' => 'Colecistectomía laparoscópica',
            'active' => true,
        ]);
    }

    private function recepcion(): User
    {
        return User::factory()->create([
            'role' => UserRole::ADMIN,
            'active' => true,
            'branch_id' => $this->branch->id,
        ]);
    }

    private function paciente(string $nombre): Patient
    {
        return Patient::create([
            'first_name' => $nombre,
            'paternal_last_name' => 'Ríos',
            'birth_date' => '1988-09-02',
            'gender' => 'F',
            'municipality' => 'MIGUEL HIDALGO',
            'state' => 'CIUDAD DE MÉXICO',
            'phone_primary' => '5551112233',
        ]);
    }

    /** Estudio suelto de consultorio (sin cirugía ligada). */
    private function estudioConsultorio(string $paciente, $fecha): Study
    {
        $study = Study::create([
            'patient_id' => $this->paciente($paciente)->id,
            'branch_id' => $this->branch->id,
            'payer_id' => $this->payer->id,
            'study_date' => $fecha,
            'status' => StudyStatus::EN_PROCESO,
        ]);
        $study->studyTypes()->attach($this->type->id);

        return $study;
    }

    /** Estudio + cirugía, como los crea AgendaQxController::store. */
    private function cirugia(string $paciente, $fecha, string $status = 'por_confirmar'): Surgery
    {
        $study = $this->estudioConsultorio($paciente, $fecha);
        $study->update(['status' => StudyStatus::AGENDADO]);

        return Surgery::create([
            'study_id' => $study->id,
            'patient_id' => $study->patient_id,
            'branch_id' => $this->branch->id,
            'operating_room_id' => OperatingRoom::create([
                'branch_id' => $this->branch->id,
                'name' => 'Quirófano '.fake()->unique()->numberBetween(1, 9999),
            ])->id,
            'payer_id' => $this->payer->id,
            'scheduled_start' => $fecha,
            'scheduled_end' => \Carbon\Carbon::parse($fecha)->addHour(),
            'status' => $status,
            'priority' => 'electiva',
        ]);
    }

    public function test_la_cirugia_futura_no_entra_en_la_ventana_de_hoy(): void
    {
        // Ésta es la causa raíz, escrita como prueba: sin filtro, /main es "hoy".
        $this->cirugia('Ximena', now()->addWeeks(3));

        $this->actingAs($this->recepcion())
            ->get('/main')
            ->assertInertia(fn ($page) => $page->component('Worklist', false)->has('studies', 0));
    }

    public function test_filtro_quirofano_sin_fechas_muestra_las_cirugias_futuras(): void
    {
        $futura = $this->cirugia('Ximena', now()->addWeeks(3));
        $this->estudioConsultorio('Rodrigo', now()); // consultorio de hoy: no debe salir

        $this->actingAs($this->recepcion())
            ->get('/main?origin=qx')
            ->assertInertia(fn ($page) => $page
                ->component('Worklist', false)
                ->has('studies', 1)
                ->where('studies.0.id', $futura->study_id)
                // El aviso a la UI: el rango de fechas NO se aplicó.
                ->where('filters.date_filter_applied', false)
                ->where('filters.origin', 'qx')
            );
    }

    public function test_filtro_quirofano_con_fechas_explicitas_si_acota(): void
    {
        $this->cirugia('Ximena', now()->addWeeks(3));

        // Al fijar fechas, la ventana vuelve a mandar: hoy no hay cirugía.
        $this->actingAs($this->recepcion())
            ->get('/main?origin=qx&start_date='.now()->toDateString().'&end_date='.now()->toDateString())
            ->assertInertia(fn ($page) => $page
                ->has('studies', 0)
                ->where('filters.date_filter_applied', true)
            );
    }

    public function test_filtro_consultorio_excluye_las_cirugias(): void
    {
        $this->cirugia('Ximena', now());
        $consultorio = $this->estudioConsultorio('Rodrigo', now());

        $this->actingAs($this->recepcion())
            ->get('/main?origin=consultorio')
            ->assertInertia(fn ($page) => $page
                ->has('studies', 1)
                ->where('studies.0.id', $consultorio->id)
            );
    }

    public function test_ambas_agendas_es_una_sola_lista(): void
    {
        $this->cirugia('Ximena', now());
        $this->estudioConsultorio('Rodrigo', now());

        // Sin `origin`, la lista es UNA: cirugía y consultorio del mismo día conviven.
        $this->actingAs($this->recepcion())
            ->get('/main')
            ->assertInertia(fn ($page) => $page
                ->has('studies', 2)
                ->where('filters.origin', null)
            );
    }

    public function test_la_fila_de_cirugia_trae_quirofano_y_estatus(): void
    {
        $surgery = $this->cirugia('Ximena', now());

        $this->actingAs($this->recepcion())
            ->get('/main')
            ->assertInertia(fn ($page) => $page
                ->where('studies.0.surgery.id', $surgery->id)
                ->where('studies.0.surgery.status', 'por_confirmar')
                ->has('studies.0.surgery.operating_room.name')
            );
    }

    public function test_el_aviso_cuenta_la_programacion_viva_y_no_la_cancelada(): void
    {
        $this->cirugia('Ximena', now()->addWeeks(3));
        $this->cirugia('Paola', now()->addWeeks(1));
        $this->cirugia('Nadia', now()->addWeeks(2), 'cancelada');
        $this->cirugia('Berta', now()->subWeek()); // ya pasó

        $this->actingAs($this->recepcion())
            ->get('/main')
            ->assertInertia(fn ($page) => $page->where('kpis.qx_upcoming', 2));
    }
}
