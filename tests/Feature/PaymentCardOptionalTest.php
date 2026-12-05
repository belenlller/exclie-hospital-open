<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Modality;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Payment;
use App\Models\PaymentTender;
use App\Models\Study;
use App\Models\StudyCost;
use App\Models\StudyType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * M2(a) — LA TARJETA COBRA SIN DÍGITOS.
 *
 * La caja se quedaba trabada con la barra roja «Error al procesar el pago: La forma
 * "tarjeta" requiere los últimos 4 dígitos y el banco.»: muchas tarjetas ya no traen los
 * dígitos impresos y no se puede capturar lo que no se puede leer.
 *
 * Los campos NO se borraron: dejaron de ser requisito. Lo que sí se capture se guarda y
 * sigue saliendo en recibo y en corte. Lo ÚNICO que el servidor sigue exigiendo de un
 * cobro con varias formas de pago es que la SUMA cubra el total.
 */
class PaymentCardOptionalTest extends TestCase
{
    use RefreshDatabase;

    private function cobrador(?int $branchId = null): User
    {
        return User::factory()->create([
            'role' => UserRole::ADMIN,
            'active' => true,
            'branch_id' => $branchId,
        ]);
    }

    /** Estudio cobrable: $1,000 s/IVA → total c/IVA $1,160.00. */
    private function estudioCobrable(float $precio = 1000.0): Study
    {
        $branch = Branch::create(['name' => 'Unidad '.fake()->unique()->numberBetween(1, 9999)]);
        $payer = Payer::create(['name' => 'Particular '.fake()->unique()->numberBetween(1, 9999)]);
        $modality = Modality::create(['name' => 'Cirugía', 'code' => 'CIR'.fake()->unique()->numberBetween(1, 9999), 'active' => true]);
        $type = StudyType::create([
            'modality_id' => $modality->id,
            'name' => 'Procedimiento '.fake()->unique()->numberBetween(1, 9999),
            'active' => true,
        ]);
        $patient = Patient::create([
            'first_name' => 'Bruno',
            'paternal_last_name' => 'Salas',
            'birth_date' => '1979-03-11',
            'gender' => 'M',
            'municipality' => 'MIGUEL HIDALGO',
            'state' => 'CIUDAD DE MÉXICO',
            'phone_primary' => '5550000000',
        ]);

        $study = Study::create([
            'patient_id' => $patient->id,
            'branch_id' => $branch->id,
            'payer_id' => $payer->id,
            'study_date' => now(),
        ]);
        $study->studyTypes()->attach($type->id);
        StudyCost::create([
            'study_id' => $study->id,
            'study_type_id' => $type->id,
            'price' => $precio,
        ]);

        return $study->fresh();
    }

    public function test_cobro_con_tarjeta_y_ambos_campos_vacios_se_procesa(): void
    {
        $study = $this->estudioCobrable();

        $response = $this->actingAs($this->cobrador($study->branch_id))->post('/payments', [
            'study_ids' => [$study->id],
            'tenders' => [
                ['method' => 'credito', 'amount' => 1160.00, 'card_last4' => '', 'card_bank' => ''],
            ],
            'discount_type' => 'pesos',
            'discount_amount' => 0,
        ]);

        $response->assertSessionHasNoErrors();
        $this->assertSame(1, Payment::count(), 'El cobro con tarjeta sin dígitos debe procesarse.');

        $payment = Payment::first();
        $this->assertSame('credito', $payment->payment_method);
        $this->assertNull($payment->card_last4);
        $this->assertNull($payment->card_bank);
        $this->assertEqualsWithDelta(1160.00, (float) $payment->total, 0.01);
    }

    public function test_cobro_con_tarjeta_y_campos_llenos_los_conserva(): void
    {
        $study = $this->estudioCobrable();

        $this->actingAs($this->cobrador($study->branch_id))->post('/payments', [
            'study_ids' => [$study->id],
            'tenders' => [
                ['method' => 'debito', 'amount' => 1160.00, 'card_last4' => '4321', 'card_bank' => 'BANORTE'],
            ],
            'discount_type' => 'pesos',
            'discount_amount' => 0,
        ])->assertSessionHasNoErrors();

        $payment = Payment::firstOrFail();
        $this->assertSame('4321', $payment->card_last4);
        $this->assertSame('BANORTE', $payment->card_bank);

        // Y sobreviven en la forma de pago, que es lo que lee el corte.
        $tender = PaymentTender::where('payment_id', $payment->id)->firstOrFail();
        $this->assertSame('4321', $tender->card_last4);
        $this->assertSame('BANORTE', $tender->card_bank);
    }

    public function test_pago_simple_con_tarjeta_sin_datos_tambien_se_procesa(): void
    {
        $study = $this->estudioCobrable();

        $this->actingAs($this->cobrador($study->branch_id))->post('/payments', [
            'study_ids' => [$study->id],
            'payment_method' => 'credito',
            'discount_type' => 'pesos',
            'discount_amount' => 0,
        ])->assertSessionHasNoErrors();

        $this->assertSame(1, Payment::count());
        $this->assertNull(Payment::first()->card_last4);
    }

    public function test_lo_unico_que_se_sigue_exigiendo_es_que_la_suma_cubra_el_total(): void
    {
        $study = $this->estudioCobrable();

        $response = $this->actingAs($this->cobrador($study->branch_id))->post('/payments', [
            'study_ids' => [$study->id],
            'tenders' => [
                ['method' => 'efectivo', 'amount' => 100.00],
            ],
            'discount_type' => 'pesos',
            'discount_amount' => 0,
        ]);

        $response->assertSessionHasErrors('error');
        $this->assertSame(0, Payment::count(), 'Un cobro que no cubre el total no se registra.');
    }

    public function test_los_digitos_invalidos_siguen_rechazandose(): void
    {
        // Opcional no es "cualquier cosa": si se captura, tiene que ser de 4 dígitos.
        $study = $this->estudioCobrable();

        $this->actingAs($this->cobrador($study->branch_id))->post('/payments', [
            'study_ids' => [$study->id],
            'tenders' => [
                ['method' => 'credito', 'amount' => 1160.00, 'card_last4' => '12'],
            ],
            'discount_type' => 'pesos',
            'discount_amount' => 0,
        ])->assertSessionHasErrors('tenders.0.card_last4');

        $this->assertSame(0, Payment::count());
    }

    public function test_el_enum_ya_no_exige_tarjeta_solo_declara_que_la_captura(): void
    {
        // El rename no es cosmético: `requiresCard()` mentía sobre lo que el servidor pide.
        $this->assertFalse(method_exists(\App\Enums\PaymentMethod::class, 'requiresCard'));
        $this->assertTrue(\App\Enums\PaymentMethod::TARJETA_CREDITO->capturesCard());
        $this->assertFalse(\App\Enums\PaymentMethod::EFECTIVO->capturesCard());

        $opciones = collect(\App\Enums\PaymentMethod::options())->keyBy('value');
        $this->assertArrayHasKey('capturesCard', $opciones['debito']);
        $this->assertArrayNotHasKey('requiresCard', $opciones['debito']);
    }
}
