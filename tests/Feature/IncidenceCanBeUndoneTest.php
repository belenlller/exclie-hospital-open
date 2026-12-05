<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\Incidence;
use App\Models\IncidenceType;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * UNA INCIDENCIA MAL CAPTURADA TIENE QUE PODER DESHACERSE.
 *
 * Hallado en el beta test del 04-sep-2026: la pantalla de Incidencias sólo ofrecía
 * «Registrar». No había borrar ni corregir, ni ruta que lo hiciera. Y la incidencia
 * MANDA sobre la falta: al guardarla, los días de su rango se reescriben como ausencia
 * justificada. O sea que unas vacaciones capturadas al empleado equivocado alteraban su
 * registro de jornada de forma permanente, sin nada en el sistema capaz de revertirlo.
 *
 * Eso no es un botón que falta: es un registro laboral (art. 132 LFT) que sólo admite
 * escrituras. Lo que se prueba aquí es que ahora se puede deshacer, que al deshacerlo los
 * días vuelven a calcularse con las marcas reales, que queda constancia de lo que decía la
 * incidencia borrada, y que nadie borra fuera de su unidad.
 */
class IncidenceCanBeUndoneTest extends TestCase
{
    use RefreshDatabase;

    private Branch $unidad;

    private Branch $otraUnidad;

    private User $admin;

    private Employee $empleada;

    private IncidenceType $vacaciones;

    protected function setUp(): void
    {
        parent::setUp();

        Setting::set('personal_enabled', true);

        $this->unidad = Branch::create(['name' => 'Unidad Principal']);
        $this->otraUnidad = Branch::create(['name' => 'Unidad Satélite']);

        $this->admin = User::create([
            'name' => 'Admin', 'email' => 'admin@test.local', 'password' => bcrypt('secret'),
            'role' => UserRole::ADMIN->value, 'branch_id' => $this->unidad->id, 'active' => true,
        ]);

        $this->empleada = Employee::create([
            'branch_id' => $this->unidad->id, 'nombre' => 'Enf. Daniela', 'puesto' => 'Enfermería',
            'pin' => '4321', 'fecha_ingreso' => '2026-01-10', 'activo' => true,
        ]);

        $this->vacaciones = IncidenceType::create([
            'nombre' => 'Vacaciones', 'pagada' => true,
        ]);
    }

    private function incidencia(?Employee $de = null): Incidence
    {
        return Incidence::create([
            'employee_id' => ($de ?? $this->empleada)->id,
            'type_id' => $this->vacaciones->id,
            'desde' => '2026-09-07',
            'hasta' => '2026-09-09',
            'folio' => 'PRUEBA-INC-01',
            'notas' => 'capturada por error',
            'created_by' => $this->admin->id,
        ]);
    }

    public function test_la_pantalla_ofrece_una_forma_de_deshacer(): void
    {
        $vista = file_get_contents(resource_path('js/Pages/Personal/Incidencias.vue'));

        $this->assertStringContainsString('porBorrar', $vista,
            'La pantalla de Incidencias no ofrece deshacer: sólo se puede registrar.');
        $this->assertStringContainsString("router.delete(`/personal/incidencias/", $vista);
    }

    public function test_se_borra_y_queda_escrito_lo_que_decia(): void
    {
        $incidencia = $this->incidencia();

        $this->actingAs($this->admin)
            ->delete("/personal/incidencias/{$incidencia->id}")
            ->assertRedirect();

        $this->assertDatabaseMissing('incidences', ['id' => $incidencia->id]);

        $rastro = AuditLog::where('action', 'INCIDENCE_DELETED')->latest('id')->first();

        $this->assertNotNull($rastro, 'Borrar una ausencia justificada sin dejar rastro deja el registro de jornada indefendible.');

        // El rastro tiene que bastar para reconstruirla: a quién, de qué tipo, qué días y su folio.
        foreach (['Enf. Daniela', 'Vacaciones', '2026-09-07', '2026-09-09', 'PRUEBA-INC-01'] as $dato) {
            $this->assertStringContainsString($dato, $rastro->description);
        }
    }

    public function test_los_dias_del_rango_se_vuelven_a_calcular(): void
    {
        $incidencia = $this->incidencia();

        // Con la incidencia viva, sus días quedan marcados como ausencia justificada.
        app(\App\Domain\Personal\Services\AttendanceCalcService::class)
            ->recalcularRango($this->empleada, $incidencia->desde, $incidencia->hasta);

        $this->assertGreaterThan(0, \DB::table('attendance_days')
            ->where('employee_id', $this->empleada->id)
            ->where('status', 'incidencia')->count(),
            'Punto de partida: la incidencia debe haber pintado sus días.');

        $this->actingAs($this->admin)->delete("/personal/incidencias/{$incidencia->id}");

        // La llave `incidence_id` se anula sola por `nullOnDelete`, pero el ESTATUS del día no:
        // sin recalcular, esos días se quedarían para siempre como ausencia justificada de una
        // incidencia que ya no existe. Eso es justo lo que el borrado viene a reparar.
        $this->assertSame(0, \DB::table('attendance_days')
            ->where('employee_id', $this->empleada->id)
            ->where('status', 'incidencia')->count(),
            'Los días siguen contando como ausencia justificada: el borrado no recalculó el rango.');
    }

    /**
     * Quién NO puede deshacer. Personal es de administración: detrás hay NSS, CURP e
     * incapacidades de los compañeros. Que una enfermera pudiera borrar la incidencia que
     * marca su propia ausencia sería un agujero mayor que no poder borrarla.
     *
     * (El candado de unidad de `cancelarIncidencia` existe además de éste, pero hoy no lo
     * cruza nadie: quien administra Personal ve todas las unidades. Queda como defensa para
     * el día que haya un perfil de administración casado a una sola.)
     */
    public function test_enfermeria_no_borra_incidencias(): void
    {
        $incidencia = $this->incidencia();

        $enfermera = User::create([
            'name' => 'Enf. Daniela', 'email' => 'enfermeria@test.local', 'password' => bcrypt('secret'),
            'role' => UserRole::ENFERMERIA->value, 'branch_id' => $this->unidad->id, 'active' => true,
        ]);

        $this->actingAs($enfermera)
            ->delete("/personal/incidencias/{$incidencia->id}")
            ->assertForbidden();

        $this->assertDatabaseHas('incidences', ['id' => $incidencia->id]);
    }
}
