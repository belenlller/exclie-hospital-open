<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\OperatingRoom;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Payment;
use App\Models\Setting;
use App\Models\Study;
use App\Models\StudyType;
use App\Models\Surgery;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * EL PASE DE INGRESO Y LA CANCELACIÓN TIENEN QUE DECIR LA VERDAD.
 *
 * ── DE DÓNDE SALE ────────────────────────────────────────────────────────────────────
 * Beta test del 03-sep-2026, BT-023 y BT-025.
 *
 *  · «Confirmar paciente (ayuno + financiero)» mandaba las tres verificaciones
 *    fijas en `true`. Un clic dejaba escrito en el expediente que la paciente estaba en ayuno,
 *    que había llegado, y que lo financiero estaba en orden — esto último **siendo falso**: la
 *    cirugía tenía $38,000 sin pagar. Un checklist que se marca solo no es un checklist.
 *  · el motivo de cancelación se pedía con `window.prompt()`. Si la usuaria cerraba
 *    el cuadro, el motivo quedaba `null` y **la cancelación seguía adelante igual**, dejando el
 *    reporte de cancelaciones sin nada que reportar.
 *
 * Lo que se prueba: que el saldo lo calcule el SERVIDOR (si viniera de la pantalla bastaría con
 * no mandarlo), que dejar pasar con saldo exija motivo, que el motivo quede escrito, y que la
 * bitácora conserve qué se marcó — no sólo que se confirmó.
 */
class SurgeryPassAndCancellationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Branch $branch;

    private StudyType $servicio;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::set('quirofano_enabled', true);

        $this->admin = User::factory()->create(['role' => UserRole::ADMIN]);
        $this->branch = Branch::factory()->create(['name' => 'Unidad Principal']);
        $this->servicio = StudyType::factory()->create(['name' => 'Aumento mamario', 'is_qx' => true]);
    }

    /** Cirugía con su estudio y un cargo de $38,000 sin cobrar. */
    private function cirugiaConSaldo(float $precio = 38000, float $pagado = 0): Surgery
    {
        $paciente = Patient::factory()->create();
        $quirofano = OperatingRoom::create([
            'name' => 'Quirófano 1', 'branch_id' => $this->branch->id, 'active' => true,
        ]);

        $estudio = Study::factory()->create([
            'patient_id' => $paciente->id,
            'branch_id' => $this->branch->id,
            'payer_id' => Payer::factory()->create(['name' => 'Público en General'])->id,
        ]);

        DB::table('study_costs')->insert([
            'study_id' => $estudio->id, 'study_type_id' => $this->servicio->id,
            'price' => $precio, 'created_at' => now(), 'updated_at' => now(),
        ]);

        if ($pagado > 0) {
            $pago = Payment::create([
                'branch_id' => $this->branch->id, 'collected_by' => $this->admin->id,
                'payment_method' => 'efectivo', 'subtotal' => $pagado, 'tax' => 0, 'total' => $pagado,
            ]);
            DB::table('payment_study')->insert(['payment_id' => $pago->id, 'study_id' => $estudio->id]);
        }

        return Surgery::create([
            'patient_id' => $paciente->id,
            'study_id' => $estudio->id,
            'branch_id' => $this->branch->id,
            'operating_room_id' => $quirofano->id,
            'scheduled_start' => now()->addDay(),
            'estimated_minutes' => 90,
            'status' => 'por_confirmar',
            'priority' => 'electiva',
        ]);
    }

    // ────────────────────────────────────────────────────────────────

    public function test_no_se_puede_declarar_financiero_ok_con_saldo_y_sin_motivo(): void
    {
        $cirugia = $this->cirugiaConSaldo();

        $this->actingAs($this->admin)
            ->post("/agenda-qx/surgeries/{$cirugia->id}/confirm", [
                'fasting_confirmed' => true, 'patient_arrived' => true, 'financial_ok' => true,
            ])
            ->assertSessionHasErrors('financial_ok');

        $cirugia->refresh();
        $this->assertNotTrue($cirugia->financial_ok, 'Quedó escrito «financiero OK» con $38,000 sin pagar.');
        $this->assertNull($cirugia->confirmed_at, 'La confirmación se guardó pese al rechazo.');
    }

    public function test_con_motivo_si_pasa_y_el_motivo_queda_escrito(): void
    {
        $cirugia = $this->cirugiaConSaldo();

        $this->actingAs($this->admin)
            ->post("/agenda-qx/surgeries/{$cirugia->id}/confirm", [
                'fasting_confirmed' => true, 'patient_arrived' => true, 'financial_ok' => true,
                'financial_exception_reason' => 'Paga al egreso, autorizado por administración',
            ])
            ->assertSessionHasNoErrors();

        $cirugia->refresh();
        $this->assertTrue((bool) $cirugia->financial_ok);
        $this->assertSame('Paga al egreso, autorizado por administración', $cirugia->financial_exception_reason);
        $this->assertSame($this->admin->id, $cirugia->confirmed_by, 'La excepción tiene que tener dueño.');
    }

    public function test_sin_saldo_no_pide_motivo(): void
    {
        $cirugia = $this->cirugiaConSaldo(38000, 38000);

        $this->actingAs($this->admin)
            ->post("/agenda-qx/surgeries/{$cirugia->id}/confirm", [
                'fasting_confirmed' => true, 'patient_arrived' => true, 'financial_ok' => true,
            ])
            ->assertSessionHasNoErrors();

        $this->assertTrue((bool) $cirugia->fresh()->financial_ok);
    }

    public function test_la_bitacora_dice_que_se_marco_no_solo_que_se_confirmo(): void
    {
        $cirugia = $this->cirugiaConSaldo();

        $this->actingAs($this->admin)->post("/agenda-qx/surgeries/{$cirugia->id}/confirm", [
            'fasting_confirmed' => true, 'patient_arrived' => true, 'financial_ok' => true,
            'financial_exception_reason' => 'Convenio',
        ]);

        $rastro = AuditLog::where('action', 'SURGERY_CONFIRM')->latest('id')->first();

        $this->assertNotNull($rastro);
        foreach (['ayuno: sí', 'paciente llegó: sí', 'financiero: OK', 'saldo $38,000.00', 'Convenio'] as $dato) {
            $this->assertStringContainsString($dato, $rastro->description);
        }
    }

    public function test_la_pantalla_ya_no_manda_las_tres_verificaciones_fijas_en_true(): void
    {
        $vista = file_get_contents(resource_path('js/Pages/AgendaQx.vue'));

        $this->assertFalse(
            (bool) preg_match('~\{\s*fasting_confirmed:\s*true\s*,\s*financial_ok:\s*true~', $vista),
            'La pantalla sigue enviando el pase de ingreso marcado de fábrica.',
        );
        $this->assertStringContainsString('pasePuedeGuardar', $vista);
    }

    // ────────────────────────────────────────────────────────────────

    public function test_cancelar_ya_no_usa_el_cuadro_nativo_del_navegador(): void
    {
        $vista = file_get_contents(resource_path('js/Pages/AgendaQx.vue'));

        // Se busca la LLAMADA, no la palabra: los comentarios de este mismo archivo explican por
        // qué se retiró el cuadro nativo, y buscar el texto suelto haría fallar la prueba con su
        // propia documentación.
        $llamadas = preg_replace('~(//[^\n]*|<!--.*?-->)~s', '', $vista);
        $this->assertFalse((bool) preg_match('~window\.(prompt|confirm)\s*\(~', $llamadas),
            'El motivo de cancelación se sigue pidiendo con un cuadro nativo del navegador.');
        $this->assertStringContainsString('CATEGORIAS_CANCELACION', $vista);
        $this->assertStringContainsString('cancelacionPuedeGuardar', $vista);
    }

    // ────────────────────────────────────────────────────────────────

    public function test_la_dependencia_por_defecto_no_es_la_primera_de_la_lista(): void
    {
        $vista = file_get_contents(resource_path('js/Pages/AgendaQx.vue'));

        $this->assertFalse((bool) preg_match('~payer_id:\s*props\.payers\[0\]~', $vista),
            'La dependencia por defecto sigue saliendo de la posición en la lista, y decide el precio.');
        $this->assertStringContainsString('publico en general', $vista);
    }
}
