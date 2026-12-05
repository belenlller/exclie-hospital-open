<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\AppointmentType;
use App\Models\Branch;
use App\Models\ConsultingRoom;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Prescription;
use App\Models\User;
use App\Services\AgendaConflicts;
use App\Services\DocumentSealService;
use Carbon\Carbon;
use Database\Seeders\ProductionBaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lo que el sync con el HIS base (2026-10-20) podía romper de ESTE hospital, probado de punta a
 * punta en vez de confiar en que la resolución de conflictos quedó bien.
 *
 *  1. La migración a PERFILES DE ACCESO (del HIS base) es mundo cerrado: un módulo que no esté
 *     en la matriz desaparece para quien tenga perfil. Los módulos hospitalarios propios
 *     (Urgencias, Banco de Sangre, Dietas, Consulta Externa, Interconsultas) tienen que
 *     seguir abriéndose para los puestos que los usaban por rol.
 *  2. Consulta Externa (de aquí) y Agendas de consultorio (del HIS base) comparten las tablas
 *     `consulting_rooms`/`appointments`: una cita de cualquiera de los dos debe ser visible
 *     para el otro, o los choques de agenda no se detectan.
 *  3. `seals:verify` (del HIS base) compara cada receta sellada con su `sealPayload()`. Las
 *     recetas que este hospital ya selló incluían `solutions` e `is_discharge`: si el modelo
 *     las dejara fuera, toda receta sellada en PROD saldría «alterada».
 */
class BaseSyncIntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_los_perfiles_alcanzan_los_modulos_del_hospital(): void
    {
        $this->seed(ProductionBaseSeeder::class);

        $medico = User::where('email', 'medico@his.test')->firstOrFail();
        $this->assertNotNull($medico->access_profile_id, 'El médico demo debe quedar con perfil.');
        foreach (['/urgencias', '/banco-sangre', '/dietas', '/consulta-externa', '/interconsultas'] as $ruta) {
            $this->actingAs($medico)->get($ruta)->assertOk();
        }

        $recepcion = User::where('email', 'recepcion@his.test')->firstOrFail();
        $this->assertNotNull($recepcion->access_profile_id);
        $this->actingAs($recepcion)->get('/urgencias')->assertOk();
        $this->actingAs($recepcion)->get('/consulta-externa')->assertOk();
        // Lo que por rol tampoco era suyo, sigue cerrado.
        $this->assertContains($this->actingAs($recepcion)->get('/banco-sangre')->status(), [403, 404]);

        // El técnico (laboratorio / banco de sangre) se queda en el camino por rol a propósito.
        $tecnico = User::where('email', 'tecnico@his.test')->firstOrFail();
        $this->assertNull($tecnico->access_profile_id);
        $this->actingAs($tecnico)->get('/banco-sangre')->assertOk();
    }

    public function test_consulta_externa_y_agendas_comparten_la_misma_cita(): void
    {
        $branch = Branch::factory()->create(['name' => 'Hospital Prueba']);
        $room = ConsultingRoom::create(['branch_id' => $branch->id, 'name' => 'Consultorio 101', 'active' => true]);
        $type = AppointmentType::create(['name' => 'Primera vez', 'duration_min' => 30]);
        $patient = Patient::factory()->create();
        $at = Carbon::tomorrow()->setTime(10, 0);

        // Consulta Externa escribe scheduled_at + duración…
        $ce = Appointment::create([
            'patient_id' => $patient->id, 'consulting_room_id' => $room->id,
            'appointment_type_id' => $type->id, 'scheduled_at' => $at, 'duration_min' => 30,
            'status' => 'programada',
        ]);
        $this->assertTrue($ce->starts_at->equalTo($at));
        $this->assertTrue($ce->ends_at->equalTo((clone $at)->addMinutes(30)));

        // …y Agendas la ve: el consultorio ya está ocupado a esa hora.
        $doctor = Doctor::factory()->create();
        $choques = AgendaConflicts::forAppointment($room->id, $doctor->id, (clone $at)->addMinutes(10), (clone $at)->addMinutes(40));
        $this->assertArrayHasKey('consulting_room_id', $choques);

        // Agendas escribe starts_at/ends_at sin expediente ni tipo de cita…
        $ag = Appointment::create([
            'branch_id' => $branch->id, 'consulting_room_id' => $room->id, 'doctor_id' => $doctor->id,
            'contact_name' => 'Contacto sin expediente',
            'starts_at' => (clone $at)->addHour(), 'ends_at' => (clone $at)->addHour()->addMinutes(20),
            'status' => 'programada',
        ]);
        // …y Consulta Externa la ve en su tablero del día.
        $this->assertTrue($ag->fresh()->scheduled_at->equalTo((clone $at)->addHour()));
        $this->assertSame(20, (int) $ag->fresh()->duration_min);
        $this->assertSame('Contacto sin expediente', $ag->displayName());
    }

    public function test_una_receta_sellada_con_soluciones_sigue_cuadrando_con_su_sello(): void
    {
        $patient = Patient::factory()->create();
        $rx = Prescription::forceCreate([
            'patient_id' => $patient->id,
            'items' => [['medication' => 'Paracetamol', 'dose' => '1 g']],
            'solutions' => [['solution' => 'Hartmann', 'volume' => '1000 ml', 'duration' => '8 h']],
            'is_discharge' => false,
            'note_group' => (string) Str::uuid(),
            'is_current' => true,
            'version' => 1,
        ]);

        // Así sellaba este hospital antes del sync (ProcedureClinicalController, 2026-08-13).
        $sealer = app(DocumentSealService::class);
        $seal = $sealer->seal($rx, $rx->fresh()->only([
            'patient_id', 'study_id', 'user_id', 'diagnosis', 'indications', 'discharge_instructions',
            'is_discharge', 'items', 'solutions', 'version', 'approved_by',
        ]));

        $this->assertTrue($sealer->matches($seal->content_hash, $rx->fresh()->sealPayload()));

        // Y una solución alterada después de sellar SÍ se detecta.
        $rx->forceFill(['solutions' => [['solution' => 'Salina 0.9 %']]])->saveQuietly();
        $this->assertFalse($sealer->matches($seal->content_hash, $rx->fresh()->sealPayload()));
    }
}
