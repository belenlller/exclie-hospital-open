<?php

namespace Tests\Feature;

use App\Domain\Loyalty\Services\LoyaltyService;
use App\Enums\PaymentMethod;
use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\IncomeEntry;
use App\Models\LoyaltyPointMovement;
use App\Models\Modality;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Payment;
use App\Models\Setting;
use App\Models\Study;
use App\Models\StudyCost;
use App\Models\StudyType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * P2 · LOS PUNTOS NO SON DINERO — lo que pasa cuando el canje es el importe mayor.
 *
 * Dos defectos que vivían juntos y se veían distinto:
 *
 *  - La forma de pago DOMINANTE se elegía por importe, así que en un cobro chico
 *    ($360 en efectivo y $800 en puntos) ganaban los puntos; y de esa elección sale la
 *    clave SAT del CFDI, que quedaba en «99 · Por definir». Le decía al SAT que no se
 *    sabe cómo pagó el cliente cuando sí se sabe.
 *  - Finanzas registraba el ingreso por el total de la VENTA, puntos incluidos: sumaba
 *    como dinero algo que nunca entró a la caja. El corte sí los separaba — dos números
 *    del mismo día que no cuadraban entre sí.
 *
 * La regla que amarran estas pruebas: la VENTA se registra completa (el programa de
 * puntos lo exige, y el corte ya manda el canje a «no cobrado»), pero el INGRESO es
 * solo el dinero que entró, con el concepto explicando la resta.
 */
class LoyaltyFiscalAndFinanceTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private Payer $publico;

    private User $cajero;

    private Patient $paciente;

    private static int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        // `Setting` memoiza la tabla por PROCESO (static): con RefreshDatabase la BD se
        // revierte pero el cache no. Se limpia para que ViewAccess parta de cero.
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setAccessible(true);
        $prop->setValue(null, null);

        $this->branch = Branch::create(['name' => 'Unidad Centro']);
        $this->publico = Payer::create(['name' => 'Público en General', 'active' => true]);
        $this->cajero = $this->user();
        $this->paciente = $this->patient('Ana');
    }

    // ---------------------------------------------------------------- helpers

    private function user(): User
    {
        // Directo con forceCreate: `users` no tiene `email_verified_at`.
        return User::forceCreate([
            'name' => 'Caja '.(++self::$seq),
            'email' => 'caja'.self::$seq.'@his.test',
            'password' => bcrypt('secret'),
            'role' => UserRole::ADMIN,
            'branch_id' => $this->branch->id,
            'active' => true,
        ]);
    }

    private function patient(string $first): Patient
    {
        return Patient::create([
            'first_name' => $first,
            'paternal_last_name' => 'López',
            'maternal_last_name' => 'Ruiz',
            'birth_date' => '1990-05-04',
            'gender' => 'F',
            'municipality' => 'ÁLVARO OBREGÓN',
            'state' => 'CIUDAD DE MÉXICO',
            'phone_primary' => '5550000000',
        ]);
    }

    /** Estudio de $1,000 s/IVA → total $1,160 con IVA. */
    private function estudioDe(float $precio = 1000, ?Patient $patient = null): Study
    {
        $modality = Modality::firstOrCreate(['code' => 'CEX'], ['name' => 'Consulta Externa', 'active' => true]);
        $tipo = StudyType::firstOrCreate(
            ['name' => 'Consulta de valoración'],
            ['modality_id' => $modality->id, 'active' => true, 'points_percent' => 2],
        );

        $study = Study::create([
            'patient_id' => ($patient ?? $this->paciente)->id,
            'branch_id' => $this->branch->id,
            'payer_id' => $this->publico->id,
            'study_date' => now(),
            'status' => StudyStatus::ENTREGADO->value,
        ]);
        $study->studyTypes()->attach($tipo->id);
        StudyCost::create(['study_id' => $study->id, 'study_type_id' => $tipo->id, 'price' => $precio]);

        return $study->fresh();
    }

    /** Da saldo de puntos sin pasar por un cobro. */
    private function conSaldo(float $puntos, ?Patient $patient = null): void
    {
        $loyalty = app(LoyaltyService::class);
        $card = $loyalty->ensureCard($patient ?? $this->paciente, 'prueba');
        $loyalty->accrue($card, $puntos, 'Saldo de prueba');
    }

    /** Cobra por el camino real del POS con dos formas: efectivo y puntos. */
    private function cobrar(Study $study, float $efectivo, float $puntos, array $extra = []): TestResponse
    {
        return $this->actingAs($this->cajero)->post('/payments', array_merge([
            'study_ids' => [$study->id],
            'tenders' => [
                ['method' => PaymentMethod::EFECTIVO->value, 'amount' => $efectivo],
                ['method' => PaymentMethod::PUNTOS->value, 'amount' => $puntos],
            ],
            'discount_type' => 'pesos',
            'discount_amount' => 0,
        ], $extra));
    }

    // ─────────────────────────── forma de pago SAT ───────────────────────────

    public function test_los_puntos_no_ganan_la_forma_dominante_aunque_sean_el_importe_mayor(): void
    {
        $this->conSaldo(1000);
        $study = $this->estudioDe(1000); // total $1,160

        // $800 en puntos contra $360 en efectivo: los puntos son el importe MAYOR.
        $this->cobrar($study, 360, 800)->assertSessionHasNoErrors();

        $payment = Payment::firstOrFail();
        $this->assertSame(
            PaymentMethod::EFECTIVO->value,
            $payment->payment_method,
            'La forma dominante es la del dinero REAL, no la del canje.',
        );
        // …y la clave SAT que saldría de ella es 01 (Efectivo), no 99 (Por definir).
        $this->assertSame('01', PaymentMethod::from($payment->payment_method)->satFormaPago());

        // El DESGLOSE sí guarda las dos formas: el canje no se esconde, solo no compite.
        $this->assertSame(2, $payment->tenders()->count());
        $this->assertSame(
            800.0,
            (float) $payment->tenders()->where('method', PaymentMethod::PUNTOS->value)->value('amount'),
        );
    }

    public function test_si_todo_se_pago_con_puntos_la_forma_si_es_puntos(): void
    {
        $this->conSaldo(2000);
        $study = $this->estudioDe(1000);

        $this->actingAs($this->cajero)->post('/payments', [
            'study_ids' => [$study->id],
            'tenders' => [['method' => PaymentMethod::PUNTOS->value, 'amount' => 1160]],
            'discount_type' => 'pesos',
            'discount_amount' => 0,
        ])->assertSessionHasNoErrors();

        // No hay pago real que declarar: el cobro fue enteramente un descuento. Ese
        // cobro NO se timbra — lo bloquea la regla fiscal de `InvoiceService`.
        $this->assertSame(PaymentMethod::PUNTOS->value, Payment::firstOrFail()->payment_method);
    }

    // ───────────────────────────────── finanzas ──────────────────────────────

    public function test_finanzas_registra_solo_el_dinero_que_entro(): void
    {
        $this->conSaldo(1000);
        $study = $this->estudioDe(1000); // total $1,160

        $this->cobrar($study, 360, 800)->assertSessionHasNoErrors();

        $ingreso = IncomeEntry::firstOrFail();
        $this->assertSame(
            360.0,
            (float) $ingreso->amount,
            'La venta fue $1,160 pero a la empresa le entraron $360: los puntos son descuento.',
        );

        // El concepto EXPLICA la resta: quien audite Finanzas no tiene que adivinar por
        // qué el ingreso no es el total del cobro.
        $this->assertStringContainsString('en puntos', $ingreso->concept);
        $this->assertStringContainsString('1,160.00', $ingreso->concept);
        $this->assertStringContainsString('800.00', $ingreso->concept);

        // La VENTA, en cambio, se registra COMPLETA: el corte ya clasifica los puntos
        // como no cobrado, y así los dos números del mismo día cuadran entre sí.
        $payment = Payment::firstOrFail();
        $this->assertSame(1160.0, (float) $payment->total);
        $this->assertSame(0.0, (float) $payment->discount_amount, 'El canje NO es un descuento del cobro.');
    }

    public function test_un_cobro_sin_puntos_registra_el_total_completo(): void
    {
        $study = $this->estudioDe(1000);

        $this->actingAs($this->cajero)->post('/payments', [
            'study_ids' => [$study->id],
            'payment_method' => PaymentMethod::EFECTIVO->value,
            'discount_type' => 'pesos',
            'discount_amount' => 0,
        ])->assertSessionHasNoErrors();

        $ingreso = IncomeEntry::firstOrFail();
        $this->assertSame(1160.0, (float) $ingreso->amount);
        $this->assertStringNotContainsString('en puntos', $ingreso->concept);
        $this->assertSame((float) Payment::firstOrFail()->total, (float) $ingreso->amount);
    }

    /** El ingreso de un cobro 100% con puntos es CERO: no entró un peso. */
    public function test_un_cobro_integro_con_puntos_no_deja_ingreso_en_finanzas(): void
    {
        $this->conSaldo(2000);
        $study = $this->estudioDe(1000);

        $this->actingAs($this->cajero)->post('/payments', [
            'study_ids' => [$study->id],
            'tenders' => [['method' => PaymentMethod::PUNTOS->value, 'amount' => 1160]],
            'discount_type' => 'pesos',
            'discount_amount' => 0,
        ])->assertSessionHasNoErrors();

        $this->assertSame(0.0, (float) IncomeEntry::firstOrFail()->amount);
        $this->assertSame(1160.0, (float) Payment::firstOrFail()->total, 'La venta sí existe completa.');
    }

    // ────────────────────── monedero de otra persona ─────────────────────────

    public function test_el_canje_con_el_monedero_de_otra_persona_se_carga_al_dueno(): void
    {
        // El familiar tiene los puntos; el paciente del estudio no tiene ninguno.
        $familiar = $this->patient('Rosa');
        $this->conSaldo(1000, $familiar);

        $study = $this->estudioDe(1000);

        $this->cobrar($study, 360, 800, ['wallet_patient_id' => $familiar->id])
            ->assertSessionHasNoErrors();

        $loyalty = app(LoyaltyService::class);

        // El saldo que bajó es el del DUEÑO del monedero.
        $this->assertSame(200.0, $loyalty->balanceFor($familiar), 'Del familiar salieron los 800 pts.');

        // Y su estado de cuenta lo dice: con nombre y expediente del beneficiado.
        $canje = collect($loyalty->statementFor($familiar)['movements'])
            ->firstWhere('type', LoyaltyPointMovement::TYPE_REDEEM);
        $this->assertStringContainsString('Ana López', $canje['concept']);
        $this->assertStringContainsString('exp. '.$this->paciente->id, $canje['concept']);

        // El paciente del estudio NO perdió puntos: solo GANÓ los de este cobro.
        $this->assertGreaterThan(0, $loyalty->balanceFor($this->paciente));
        $this->assertSame(
            0,
            $loyalty->cardFor($this->paciente)->movements()
                ->where('type', LoyaltyPointMovement::TYPE_REDEEM)->count(),
            'El canje no se registra contra quien recibió el servicio, sino contra el dueño.',
        );
    }

    /**
     * La consulta del monedero (`/loyalty/wallet/{expediente}`) es lo que la caja usa
     * para saber de quién son los puntos ANTES de cobrar. Solo consulta: el candado real
     * vive en `PaymentController::store`, pero si esto mintiera la caja intentaría cobros
     * que el servidor va a rechazar.
     */
    public function test_la_consulta_del_monedero_dice_saldo_y_estado_de_la_tarjeta(): void
    {
        $familiar = $this->patient('Rosa');
        $this->conSaldo(750, $familiar);

        $data = $this->actingAs($this->cajero)
            ->getJson('/loyalty/wallet/'.$familiar->id)
            ->assertOk()
            ->json();

        $this->assertSame($familiar->id, $data['id']);
        $this->assertSame(750.0, (float) $data['balance']);
        $this->assertTrue($data['has_card']);
        $this->assertTrue($data['active']);
        $this->assertStringContainsString('Rosa', $data['name']);

        // Un paciente sin tarjeta se distingue de uno con tarjeta en cero.
        $sinTarjeta = $this->patient('Elena');
        $vacio = $this->actingAs($this->cajero)
            ->getJson('/loyalty/wallet/'.$sinTarjeta->id)->assertOk()->json();
        $this->assertFalse($vacio['has_card']);
        $this->assertSame(0.0, (float) $vacio['balance']);

        // Y una tarjeta dada de baja se ve dada de baja: la caja no la ofrece.
        app(\App\Domain\Loyalty\Services\LoyaltyAdminService::class)
            ->deactivate(app(LoyaltyService::class)->cardFor($familiar), 'Extraviada');
        $baja = $this->actingAs($this->cajero)
            ->getJson('/loyalty/wallet/'.$familiar->id)->assertOk()->json();
        $this->assertFalse($baja['active']);
        $this->assertSame(750.0, (float) $baja['balance'], 'La baja conserva el saldo.');
    }

    public function test_el_monedero_de_una_tarjeta_dada_de_baja_no_paga(): void
    {
        $familiar = $this->patient('Rosa');
        $this->conSaldo(1000, $familiar);
        app(\App\Domain\Loyalty\Services\LoyaltyAdminService::class)
            ->deactivate(app(LoyaltyService::class)->cardFor($familiar), 'Extraviada');

        $study = $this->estudioDe(1000);

        $this->cobrar($study, 360, 800, ['wallet_patient_id' => $familiar->id])
            ->assertSessionHasErrors('error');

        $this->assertDatabaseCount('payments', 0);
        $this->assertSame(1000.0, app(LoyaltyService::class)->balanceFor($familiar), 'El saldo sigue conservado.');
    }

    public function test_un_monedero_ajeno_sin_saldo_rechaza_el_cobro_entero(): void
    {
        $familiar = $this->patient('Luis');
        $this->conSaldo(1000);          // el saldo lo tiene el PACIENTE, no el familiar
        $this->conSaldo(10, $familiar); // el familiar apenas tiene 10 pts

        $study = $this->estudioDe(1000);

        $this->cobrar($study, 360, 800, ['wallet_patient_id' => $familiar->id])
            ->assertSessionHasErrors('error');

        // Nada a medias: sin cobro, sin ingreso, con los dos saldos intactos.
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('income_entries', 0);
        $this->assertSame(1000.0, app(LoyaltyService::class)->balanceFor($this->paciente));
        $this->assertSame(10.0, app(LoyaltyService::class)->balanceFor($familiar));
    }
}
