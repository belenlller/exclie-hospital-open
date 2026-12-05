<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Study;
use App\Models\SurgicalChecklist;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * EL CHECKLIST DE CIRUGÍA SEGURA NO SE PUEDE BORRAR, SOLO CORREGIR.
 *
 * ── DE DÓNDE SALE ───────────────────────────────────────────────────────────
 * Cada «Sí» se guardaba con su autor y su hora. Al pulsar el mismo «Sí» otra vez el ítem se
 * desmarcaba —comportamiento de interruptor— y la leyenda de autor y hora **desaparecía**: el
 * `unset()` dejaba el ítem como si nunca hubiera estado marcado. No quedaba evidencia de que lo
 * estuvo, ni de quién lo quitó.
 *
 * El checklist de la OMS es el documento que una revisión de cirugía segura pide ver, y la
 * NOM-004 exige que las correcciones en el expediente dejen constancia. Un ítem que se puede
 * desmarcar sin rastro convierte la evidencia en editable, que es lo contrario de para lo que
 * existe.
 *
 * Y hay un segundo filo, menos obvio: la completitud del checklist se contaba por CLAVES
 * presentes. Al conservar el ítem vaciado, contar claves habría dado por validada una pausa
 * quirúrgica incompleta — y de esa pausa cuelga el permiso para marcar la incisión.
 */
class SafeSurgeryChecklistKeepsItsTrailTest extends TestCase
{
    use RefreshDatabase;

    private User $cirujano;

    private User $enfermeria;

    private Study $estudio;

    protected function setUp(): void
    {
        parent::setUp();

        $branch = Branch::factory()->create(['name' => 'Unidad Principal']);
        $this->cirujano = User::factory()->create(['name' => 'Dr. Vargas', 'role' => UserRole::ADMIN, 'branch_id' => $branch->id]);
        $this->enfermeria = User::factory()->create(['name' => 'Enf. Daniela', 'role' => UserRole::ADMIN, 'branch_id' => $branch->id]);

        $this->estudio = Study::factory()->create([
            'patient_id' => Patient::factory()->create()->id,
            'branch_id' => $branch->id,
            'payer_id' => Payer::factory()->create()->id,
        ]);
    }

    private function responder(User $quien, string $fase, array $items): void
    {
        $this->actingAs($quien)
            ->put("/studies/{$this->estudio->id}/checklist", ['phase' => $fase, 'items' => $items])
            ->assertRedirect();
    }

    private function item(string $fase, string $clave): array
    {
        return SurgicalChecklist::where('study_id', $this->estudio->id)->first()->{$fase}[$clave] ?? [];
    }

    public function test_cambiar_una_respuesta_conserva_la_anterior_con_su_autor(): void
    {
        $this->responder($this->cirujano, 'sign_in', ['alergias' => 'si']);
        $this->responder($this->enfermeria, 'sign_in', ['alergias' => 'no']);

        $item = $this->item('sign_in', 'alergias');

        $this->assertSame('no', $item['answer']);
        $this->assertSame('Enf. Daniela', $item['by'], 'La respuesta vigente debe ser de quien la cambió.');
        $this->assertCount(1, $item['history'], 'La respuesta anterior se perdió.');
        $this->assertSame('si', $item['history'][0]['answer']);
        $this->assertSame('Dr. Vargas', $item['history'][0]['by'], 'Se perdió quién había respondido antes.');
    }

    public function test_quitar_la_respuesta_no_borra_el_rastro(): void
    {
        $this->responder($this->cirujano, 'sign_in', ['alergias' => 'si']);
        $this->responder($this->enfermeria, 'sign_in', ['alergias' => null]);

        $item = $this->item('sign_in', 'alergias');

        $this->assertNull($item['answer'], 'El ítem debe quedar sin responder…');
        $this->assertFalse($item['done']);
        $this->assertNotEmpty($item['history'], '…pero conservando que estuvo marcado y por quién.');
        $this->assertSame('Dr. Vargas', $item['history'][0]['by']);
        $this->assertSame('Enf. Daniela', $item['by'], 'Tiene que constar quién lo quitó.');
    }

    public function test_un_item_vaciado_no_cuenta_como_respondido(): void
    {
        $todos = array_keys(SurgicalChecklist::ITEMS['sign_in']);
        $this->responder($this->cirujano, 'sign_in', array_fill_keys($todos, 'si'));
        $this->responder($this->cirujano, 'time_out', array_fill_keys(array_keys(SurgicalChecklist::ITEMS['time_out']), 'si'));
        $this->responder($this->cirujano, 'sign_out', array_fill_keys(array_keys(SurgicalChecklist::ITEMS['sign_out']), 'si'));

        $checklist = SurgicalChecklist::where('study_id', $this->estudio->id)->first();
        $this->assertNotNull($checklist->completed_at, 'Punto de partida: con todo respondido, el checklist está completo.');

        // Se retira UNA respuesta. La clave sigue ahí (con su historia), pero ya no hay respuesta.
        $this->responder($this->enfermeria, 'sign_in', ['alergias' => null]);

        $checklist->refresh();
        $this->assertNull($checklist->completed_at,
            'Contando claves en vez de respuestas, un checklist incompleto se daba por completo.');
    }

    public function test_la_bitacora_dice_que_cambio(): void
    {
        $this->responder($this->cirujano, 'sign_in', ['alergias' => 'si']);
        $this->responder($this->enfermeria, 'sign_in', ['alergias' => 'no']);

        $rastro = AuditLog::where('action', 'SURGICAL_CHECKLIST_UPDATE')->latest('id')->first();

        $this->assertStringContainsString('alergias: si → no', $rastro->description);
    }

    public function test_el_impreso_muestra_la_correccion(): void
    {
        $this->responder($this->cirujano, 'sign_in', ['alergias' => 'si']);
        $this->responder($this->enfermeria, 'sign_in', ['alergias' => 'no']);

        $plantilla = file_get_contents(resource_path('views/print/procedure/checklist.blade.php'));

        $this->assertStringContainsString("\$v['history']", $plantilla,
            'El impreso del checklist no muestra las correcciones, que es donde la NOM-004 las pide.');
    }

    public function test_la_pantalla_confirma_antes_de_quitar_una_respuesta(): void
    {
        $vista = file_get_contents(resource_path('js/Pages/Interpretations.vue'));

        $this->assertStringContainsString('desmarcarPendiente', $vista);
        $this->assertStringContainsString('checkHistoria', $vista,
            'La pantalla no enseña la historia de correcciones del ítem.');
    }

    public function test_marcar_items_uno_por_uno_no_retira_los_ya_respondidos(): void
    {
        // La pantalla manda SOLO el ítem que cambió (marcar varios «Sí» seguidos mandaba la
        // fase completa con el estado viejo y retiraba en silencio los anteriores: el Time Out
        // nunca quedaba completo y la incisión seguía bloqueada). El contrato del servidor es
        // tocar únicamente las claves recibidas.
        foreach (array_keys(SurgicalChecklist::ITEMS['time_out']) as $clave) {
            $this->responder($this->enfermeria, 'time_out', [$clave => 'si']);
        }

        $timeOut = SurgicalChecklist::where('study_id', $this->estudio->id)->first()->time_out;

        foreach (array_keys(SurgicalChecklist::ITEMS['time_out']) as $clave) {
            $this->assertSame('si', $timeOut[$clave]['answer'] ?? null, "«{$clave}» quedó retirado al marcar el siguiente.");
            $this->assertSame([], $timeOut[$clave]['history'], "«{$clave}» no debía tener correcciones.");
        }
    }
}
