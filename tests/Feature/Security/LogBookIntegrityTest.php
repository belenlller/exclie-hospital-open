<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\AccessProfile;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\LogArea;
use App\Models\LogEntry;
use App\Models\Setting;
use App\Models\User;
use Database\Seeders\AccessProfileSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Revisión de seguridad 2026-11-25 (segunda mitad): bitácoras por área.
 *
 *  · Cualquiera con el área en su ámbito y permiso de editar reescribía la bitácora que
 *    capturó OTRA persona, en silencio (solo quedaba rastro si estaba firmada). Ahora la
 *    corrige quien la capturó, la jefatura o el administrador, y toda corrección deja asiento.
 *  · Borrar una bitácora (o retirarle un adjunto) no dejaba rastro; ahora sí.
 *
 * Datos ficticios.
 */
class LogBookIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private Branch $unidad;

    private LogArea $area;

    protected function setUp(): void
    {
        parent::setUp();
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setAccessible(true);
        $prop->setValue(null, null);

        $this->seed(AccessProfileSeeder::class);
        $this->unidad = Branch::factory()->create();
        $this->area = LogArea::create(['name' => 'Recuperación (ficticia)', 'sort' => 10, 'active' => true, 'provisional' => false]);
    }

    private function legado(UserRole $role): User
    {
        $u = User::factory()->create(['role' => $role, 'active' => true, 'branch_id' => $this->unidad->id, 'access_profile_id' => null]);
        $u->logAreas()->attach($this->area->id);

        return $u;
    }

    private function puesto(string $slug, UserRole $role): User
    {
        return User::factory()->create([
            'role' => $role, 'active' => true, 'branch_id' => $this->unidad->id,
            'access_profile_id' => AccessProfile::where('slug', $slug)->value('id'),
        ]);
    }

    private function bitacora(User $autor): LogEntry
    {
        return LogEntry::create([
            'log_area_id' => $this->area->id, 'logged_at' => now(), 'shift' => 'Matutino',
            'title' => 'Entrega de turno', 'content' => 'Texto original de quien capturó.',
            'responsible_user_id' => $autor->id, 'created_by' => $autor->id,
        ]);
    }

    private function correccion(string $texto): array
    {
        return ['log_area_id' => $this->area->id, 'logged_at' => now()->format('Y-m-d\TH:i'), 'content' => $texto];
    }

    public function test_una_enfermera_no_reescribe_la_bitacora_que_capturo_otra(): void
    {
        $autora = $this->legado(UserRole::ENFERMERIA);
        $otra = $this->legado(UserRole::ENFERMERIA);
        $entrada = $this->bitacora($autora);

        $this->actingAs($otra)->putJson("/bitacoras/{$entrada->id}", $this->correccion('Reescrita por otra'))->assertForbidden();
        $this->assertSame('Texto original de quien capturó.', $entrada->fresh()->content);
    }

    public function test_quien_capturo_y_la_jefatura_corrigen_y_toda_correccion_deja_rastro(): void
    {
        $autora = $this->legado(UserRole::ENFERMERIA);
        $entrada = $this->bitacora($autora);

        $this->actingAs($autora)->put("/bitacoras/{$entrada->id}", $this->correccion('Corregida por su autora'))->assertSessionHasNoErrors();
        $this->assertSame('Corregida por su autora', $entrada->fresh()->content);

        $jefa = $this->puesto('jefa-enfermeria', UserRole::ENFERMERIA);
        $this->actingAs($jefa)->put("/bitacoras/{$entrada->id}", $this->correccion('Precisada por la jefatura'))->assertSessionHasNoErrors();
        $this->assertSame('Precisada por la jefatura', $entrada->fresh()->content);

        $asientos = AuditLog::where('action', 'LOGBOOK_ENTRY_EDITED')->where('model_id', $entrada->id)->get();
        $this->assertCount(2, $asientos);
        $this->assertEqualsCanonicalizing([$autora->id, $jefa->id], $asientos->pluck('user_id')->all());
        $this->assertNotSame($asientos[0]->old_values['digest'], $asientos[0]->new_values['digest']);
    }

    public function test_borrar_una_bitacora_deja_rastro(): void
    {
        $entrada = $this->bitacora($this->legado(UserRole::ENFERMERIA));
        $admin = $this->puesto('admin', UserRole::ADMIN);

        $this->actingAs($admin)->delete("/bitacoras/{$entrada->id}")->assertSessionHasNoErrors();

        $this->assertNull(LogEntry::find($entrada->id));
        $this->assertDatabaseHas('audit_log', ['action' => 'LOGBOOK_ENTRY_DELETED', 'model_id' => $entrada->id, 'user_id' => $admin->id]);
    }

    public function test_los_puestos_de_consulta_siguen_leyendo_y_quien_captura_sigue_capturando(): void
    {
        $this->bitacora($this->legado(UserRole::ENFERMERIA));
        foreach ([
            $this->puesto('enfermeria', UserRole::ENFERMERIA), $this->puesto('enfermera-quirurgica', UserRole::ENFERMERIA),
            $this->puesto('medico', UserRole::MEDICO), $this->puesto('jefa-enfermeria', UserRole::ENFERMERIA),
            $this->puesto('admin', UserRole::ADMIN), $this->legado(UserRole::TECNICO),
        ] as $u) {
            $this->actingAs($u)->get('/bitacoras')->assertOk();
        }

        $capturista = $this->legado(UserRole::ENFERMERIA);
        $this->actingAs($capturista)->post('/bitacoras', $this->correccion('Nueva del turno'))->assertSessionHasNoErrors();
        $this->assertSame(1, LogEntry::where('created_by', $capturista->id)->count());
    }
}
