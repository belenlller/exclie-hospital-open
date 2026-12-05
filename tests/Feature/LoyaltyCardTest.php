<?php

namespace Tests\Feature;

use App\Domain\Loyalty\Services\LoyaltyService;
use App\Domain\Reports\CorteService;
use App\Enums\PaymentMethod;
use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\LoyaltyCard;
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
 * M6 · TARJETA CLIENTE FRECUENTE (programa de puntos, paquete 22-ago-2026).
 *
 * Lo que estas pruebas amarran, y que un refactor no puede romper en silencio:
 *
 *  1. La acumulación es el % DEL CATÁLOGO sobre lo cobrado CON IVA — no un 2%
 *     escrito en el código (`ACCRUAL_TAX_FACTOR` es el único lugar del factor).
 *  2. Un cobro que mezcla servicios con % distintos se PONDERA solo, y el
 *     resultado NO es el 2% plano del ticket.
 *  3. Un servicio en 0% no da puntos.
 *  4. El canje es una FORMA DE PAGO: baja el saldo, la venta se registra completa
 *     y el CORTE (M5) lo manda a «no cobrado» sin tocar reportes.
 *  5. Saldo insuficiente RECHAZA EL COBRO ENTERO: sin payments, sin movimientos,
 *     con el saldo intacto y el estudio sin cobrar. Nada a medias.
 *  6. El paciente institucional NO acumula (solo Público en General), y el pagador
 *     se resuelve por NOMBRE porque el id no es estable entre instalaciones.
 *  7. El estado de cuenta cuadra: su último saldo corriente == saldo real.
 */
class LoyaltyCardTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private Payer $publico;

    private User $cajero;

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
    }

    // ---------------------------------------------------------------- helpers

    private function user(): User
    {
        // Directo con forceCreate: `users` no tiene `email_verified_at`.
        return User::forceCreate([
            'name' => 'Caja Uno',
            'email' => 'caja'.(++self::$seq).'@test.local',
            'password' => bcrypt('secret'),
            'role' => UserRole::ADMIN,
            'branch_id' => $this->branch->id,
            'active' => true,
        ]);
    }

    private function studyType(string $name, ?float $pointsPercent = null): StudyType
    {
        $modality = Modality::firstOrCreate(['code' => 'CEX'], ['name' => 'Consulta Externa', 'active' => true]);

        $attributes = ['modality_id' => $modality->id, 'active' => true];
        if ($pointsPercent !== null) {
            $attributes['points_percent'] = $pointsPercent;
        }

        return StudyType::firstOrCreate(['name' => $name], $attributes);
    }

    private function patient(string $first = 'Ana'): Patient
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

    /**
     * Un estudio cobrable con sus servicios y precios de catálogo (s/IVA).
     *
     * @param  array<string,float>  $services  nombre del servicio => precio s/IVA
     */
    private function makeStudy(array $services, ?Payer $payer = null, ?Patient $patient = null): Study
    {
        $study = Study::create([
            'patient_id' => ($patient ?? $this->patient())->id,
            'branch_id' => $this->branch->id,
            'payer_id' => ($payer ?? $this->publico)->id,
            'study_date' => now(),
            'status' => StudyStatus::ENTREGADO->value,
        ]);

        foreach ($services as $name => $price) {
            $type = $this->studyType($name);
            $study->studyTypes()->attach($type->id);
            StudyCost::create([
                'study_id' => $study->id,
                'study_type_id' => $type->id,
                'price' => $price,
            ]);
        }

        return $study->fresh();
    }

    /** Cobra por el POS (el camino real: `PaymentController::store`). */
    private function checkout(Study $study, array $tenders): TestResponse
    {
        return $this->actingAs($this->cajero)->post('/payments', [
            'study_ids' => [$study->id],
            'tenders' => $tenders,
            'discount_type' => 'pesos',
            'discount_amount' => 0,
        ]);
    }

    /** Saldo sembrado a mano (movimientos previos del paciente). */
    private function seedBalance(Patient $patient, float $points): LoyaltyCard
    {
        $card = LoyaltyCard::create([
            'patient_id' => $patient->id,
            'active' => true,
            'issued_on' => now()->toDateString(),
            'origin' => 'migracion',
        ]);

        LoyaltyPointMovement::create([
            'loyalty_card_id' => $card->id,
            'type' => LoyaltyPointMovement::TYPE_EARN,
            'points' => $points,
            'occurred_on' => now()->toDateString(),
            'concept' => 'Saldo inicial',
            'origin' => 'migracion',
        ]);

        return $card->fresh();
    }

    /** El corte del día, por el camino real del reporte (M5). */
    private function corte(): array
    {
        $hoy = now()->toDateString();

        $response = $this->actingAs($this->cajero)->get('/reports?'.http_build_query([
            'tipo' => 'corte',
            'start_date' => $hoy,
            'end_date' => $hoy,
        ]));

        $response->assertOk();

        return $response->viewData('page')['props']['report'];
    }

    // ------------------------------------------------------------ acumulación

    public function test_acumula_el_2_por_ciento_sobre_lo_cobrado_con_iva(): void
    {
        // $1,000 s/IVA → total c/IVA $1,160.00. Al 2% del catálogo: 23.20 pts.
        $this->studyType('Consulta de valoración', 2.0);
        $study = $this->makeStudy(['Consulta de valoración' => 1000.00]);

        $this->checkout($study, [['method' => 'efectivo', 'amount' => 1160.00]])
            ->assertSessionHasNoErrors();

        $card = LoyaltyCard::where('patient_id', $study->patient_id)->firstOrFail();
        $this->assertEqualsWithDelta(23.20, $card->balance(), 0.001, 'El 2% se aplica sobre lo cobrado CON IVA.');

        // Y NO es el 2% del precio sin IVA (que serían 20.00): el factor está declarado
        // en UN solo lugar, y este test es el que lo hace notorio si alguien lo mueve.
        $this->assertEqualsWithDelta(1.16, LoyaltyService::ACCRUAL_TAX_FACTOR, 0.0001);
        $this->assertNotEqualsWithDelta(20.00, $card->balance(), 0.001);

        // Alta IMPLÍCITA de la tarjeta al primer movimiento + rastro en AuditLog.
        $this->assertSame('caja', $card->origin);
        $this->assertSame(1, AuditLog::where('action', 'LOYALTY_ACCRUE')->count());
        $this->assertSame(1, AuditLog::where('action', 'LOYALTY_CARD_CREATE')->count());
    }

    public function test_un_cobro_con_porcentajes_mixtos_se_pondera_y_no_es_el_2_por_ciento_plano(): void
    {
        // Dos servicios del MISMO ticket con % distintos: 1,000 al 2% y 3,000 al 5%.
        $this->studyType('Consulta de valoración', 2.0);
        $this->studyType('Curación mayor', 5.0);
        $study = $this->makeStudy(['Consulta de valoración' => 1000.00, 'Curación mayor' => 3000.00]);

        // Total: 4,000 × 1.16 = 4,640.00
        $this->checkout($study, [['method' => 'efectivo', 'amount' => 4640.00]])
            ->assertSessionHasNoErrors();

        // Línea por línea: 1,160 × 2% = 23.20 · 3,480 × 5% = 174.00 ⇒ 197.20
        $balance = LoyaltyCard::where('patient_id', $study->patient_id)->firstOrFail()->balance();
        $this->assertEqualsWithDelta(197.20, $balance, 0.001, 'La ponderación sale línea por línea.');

        // Y NO es el 2% plano del ticket (92.80): esa es exactamente la regresión que
        // aparecería si alguien volviera a meter el porcentaje al código.
        $this->assertNotEqualsWithDelta(92.80, $balance, 0.001);

        // El % ponderado informativo cuadra con los puntos realmente otorgados.
        $lines = [
            ['study_type_id' => $this->studyType('Consulta de valoración')->id, 'amount' => 1000.00],
            ['study_type_id' => $this->studyType('Curación mayor')->id, 'amount' => 3000.00],
        ];
        $loyalty = app(LoyaltyService::class);
        $this->assertEqualsWithDelta(4.25, $loyalty->weightedPercent($lines, 197.20), 0.01);
    }

    public function test_un_servicio_en_cero_por_ciento_no_da_puntos(): void
    {
        $this->studyType('Estudio sin promoción', 0.0);
        $study = $this->makeStudy(['Estudio sin promoción' => 1000.00]);

        $this->checkout($study, [['method' => 'efectivo', 'amount' => 1160.00]])
            ->assertSessionHasNoErrors();

        $this->assertSame(1, Payment::count(), 'El cobro sí se registra…');
        $this->assertSame(0, LoyaltyPointMovement::count(), '…pero un servicio al 0% no ensucia el estado de cuenta.');
        $this->assertNull(LoyaltyCard::where('patient_id', $study->patient_id)->first());
    }

    public function test_el_paciente_institucional_no_acumula(): void
    {
        $imss = Payer::create(['name' => 'IMSS', 'active' => true]);
        $this->studyType('Consulta de valoración', 2.0);
        $study = $this->makeStudy(['Consulta de valoración' => 1000.00], $imss);

        $this->checkout($study, [['method' => 'efectivo', 'amount' => 1160.00]])
            ->assertSessionHasNoErrors();

        $this->assertSame(1, Payment::count());
        $this->assertSame(0, LoyaltyPointMovement::count(), 'Solo Público en General acumula.');
        $this->assertNull(LoyaltyCard::where('patient_id', $study->patient_id)->first());
    }

    public function test_el_pagador_publico_se_resuelve_por_nombre_con_y_sin_acento(): void
    {
        // El ID no es estable entre instalaciones (el HIS base lo crea con `firstOrCreate` en
        // cuatro seeders distintos); el nombre sí, con o sin acento.
        Payer::where('id', $this->publico->id)->update(['name' => 'Publico en General']);

        $loyalty = app(LoyaltyService::class);
        $this->assertSame($this->publico->id, $loyalty->publicPayer()?->id);
        $this->assertTrue($loyalty->payerAccrues($this->publico->id));
    }

    // ------------------------------------------------------------------ canje

    public function test_el_canje_baja_el_saldo_y_el_corte_lo_reporta_como_no_cobrado(): void
    {
        $this->studyType('Consulta de valoración', 2.0);
        $patient = $this->patient('Beatriz');
        $card = $this->seedBalance($patient, 500.00);
        $study = $this->makeStudy(['Consulta de valoración' => 1000.00], null, $patient);

        // Total 1,160.00: 200 con puntos + 960 en efectivo.
        $this->checkout($study, [
            ['method' => 'efectivo', 'amount' => 960.00],
            ['method' => PaymentMethod::PUNTOS->value, 'amount' => 200.00],
        ])->assertSessionHasNoErrors();

        // 1) El saldo baja por el canje y sube por la acumulación, EN ESE ORDEN:
        //    500 − 200 + 23.20 = 323.20. Los puntos ganados no financiaron el canje.
        $this->assertEqualsWithDelta(323.20, $card->fresh()->balance(), 0.001);

        $redeem = LoyaltyPointMovement::where('type', LoyaltyPointMovement::TYPE_REDEEM)->firstOrFail();
        $earn = LoyaltyPointMovement::where('type', LoyaltyPointMovement::TYPE_EARN)
            ->where('origin', 'pos')->firstOrFail();
        $this->assertEqualsWithDelta(-200.00, (float) $redeem->points, 0.001, 'El canje va CON SIGNO negativo.');
        $this->assertLessThan($earn->id, $redeem->id, 'El canje se aplica ANTES que la acumulación.');

        // 2) La venta se registra COMPLETA (el canje no es un descuento).
        $payment = Payment::firstOrFail();
        $this->assertEqualsWithDelta(1160.00, (float) $payment->total, 0.001);
        $this->assertEqualsWithDelta(0.0, (float) $payment->discount_amount, 0.001);

        // 3) END-TO-END contra M5: el corte manda «puntos» a NO COBRADO y sigue cuadrando.
        $report = $this->corte();
        $noCobrado = collect($report['notCollected'])->keyBy('method');

        $this->assertArrayHasKey('puntos', $noCobrado->all(), 'El canje debe salir en «no cobrado».');
        $this->assertSame('Puntos (canje)', $noCobrado['puntos']['label']);
        $this->assertEqualsWithDelta(200.00, $noCobrado['puntos']['total'], 0.001);
        $this->assertEqualsWithDelta(960.00, $report['totals']['collected'], 0.001, 'El cajón NO se infla con puntos.');
        $this->assertEqualsWithDelta(200.00, $report['totals']['not_collected'], 0.001);
        // INVARIANTE del corte: cobrado + no cobrado == total de los cobros.
        $this->assertEqualsWithDelta(
            $report['totals']['total'],
            $report['totals']['collected'] + $report['totals']['not_collected'],
            0.001,
        );

        // 4) AuditLog de las dos operaciones.
        $this->assertSame(1, AuditLog::where('action', 'LOYALTY_REDEEM')->count());
        $this->assertSame(1, AuditLog::where('action', 'LOYALTY_ACCRUE')->count());
    }

    public function test_saldo_insuficiente_rechaza_el_cobro_completo_sin_dejar_rastro(): void
    {
        $this->studyType('Consulta de valoración', 2.0);
        $patient = $this->patient('Carmen');
        $card = $this->seedBalance($patient, 50.00);
        $study = $this->makeStudy(['Consulta de valoración' => 1000.00], null, $patient);

        $response = $this->checkout($study, [
            ['method' => 'efectivo', 'amount' => 960.00],
            ['method' => PaymentMethod::PUNTOS->value, 'amount' => 200.00],
        ]);

        $response->assertSessionHasErrors('error');
        $this->assertStringContainsString(
            'insuficiente',
            (string) session('errors')->first('error'),
            'El mensaje tiene que decir POR QUÉ se rechazó.',
        );

        // NADA quedó a medias: ni cobro, ni movimiento, ni saldo tocado.
        $this->assertSame(0, Payment::count(), 'No se registra un cobro parcial.');
        $this->assertEqualsWithDelta(50.00, $card->fresh()->balance(), 0.001, 'El saldo queda intacto.');
        $this->assertSame(1, LoyaltyPointMovement::count(), 'Solo sobrevive el movimiento sembrado.');
        $this->assertFalse($study->fresh()->isPaid(), 'El estudio sigue sin cobrar.');
    }

    public function test_el_canje_no_puede_exceder_el_total_del_ticket(): void
    {
        $this->studyType('Consulta de valoración', 2.0);
        $patient = $this->patient('Diana');
        $card = $this->seedBalance($patient, 5000.00); // saldo de sobra
        $study = $this->makeStudy(['Consulta de valoración' => 1000.00], null, $patient); // total 1,160

        $this->checkout($study, [
            ['method' => PaymentMethod::PUNTOS->value, 'amount' => 2000.00],
        ])->assertSessionHasErrors('error');

        $this->assertSame(0, Payment::count());
        $this->assertEqualsWithDelta(5000.00, $card->fresh()->balance(), 0.001);
    }

    public function test_el_paciente_sin_tarjeta_no_puede_canjear(): void
    {
        $this->studyType('Consulta de valoración', 2.0);
        $study = $this->makeStudy(['Consulta de valoración' => 1000.00]);

        $this->checkout($study, [
            ['method' => 'efectivo', 'amount' => 1060.00],
            ['method' => PaymentMethod::PUNTOS->value, 'amount' => 100.00],
        ])->assertSessionHasErrors('error');

        $this->assertSame(0, Payment::count());
        $this->assertSame(0, LoyaltyPointMovement::count());
    }

    public function test_el_canje_en_un_estudio_institucional_se_rechaza(): void
    {
        $issste = Payer::create(['name' => 'ISSSTE', 'active' => true]);
        $this->studyType('Consulta de valoración', 2.0);
        $patient = $this->patient('Elena');
        $card = $this->seedBalance($patient, 500.00);
        $study = $this->makeStudy(['Consulta de valoración' => 1000.00], $issste, $patient);

        $this->checkout($study, [
            ['method' => 'efectivo', 'amount' => 960.00],
            ['method' => PaymentMethod::PUNTOS->value, 'amount' => 200.00],
        ])->assertSessionHasErrors('error');

        $this->assertSame(0, Payment::count());
        $this->assertEqualsWithDelta(500.00, $card->fresh()->balance(), 0.001);
    }

    public function test_el_servicio_nunca_deja_el_saldo_en_negativo_aunque_lo_llamen_por_otro_camino(): void
    {
        $patient = $this->patient('Fernanda');
        $card = $this->seedBalance($patient, 10.00);

        $this->expectException(\RuntimeException::class);

        app(LoyaltyService::class)->redeem($card, 11.00, 'Canje directo');
    }

    // ------------------------------------------------------- estado de cuenta

    public function test_el_estado_de_cuenta_cuadra_el_saldo_corriente_con_el_saldo_real(): void
    {
        $this->studyType('Consulta de valoración', 2.0);
        $patient = $this->patient('Gabriela');
        $card = $this->seedBalance($patient, 500.00);
        $study = $this->makeStudy(['Consulta de valoración' => 1000.00], null, $patient);

        $this->checkout($study, [
            ['method' => 'efectivo', 'amount' => 960.00],
            ['method' => PaymentMethod::PUNTOS->value, 'amount' => 200.00],
        ])->assertSessionHasNoErrors();

        $statement = app(LoyaltyService::class)->statementFor($patient);

        $this->assertCount(3, $statement['movements'], 'Saldo inicial + canje + acumulación.');
        $this->assertEqualsWithDelta(323.20, $statement['balance'], 0.001);
        // El saldo del estado de cuenta es el MISMO que el SUM() de los movimientos:
        // nunca hay dos verdades del saldo.
        $this->assertEqualsWithDelta($card->fresh()->balance(), $statement['balance'], 0.001);

        // Se pinta el más reciente arriba, pero el saldo corriente se calculó en orden
        // cronológico: el primer renglón de la lista lleva el saldo FINAL.
        $this->assertEqualsWithDelta(323.20, $statement['movements'][0]['balance'], 0.001);
        $this->assertSame('Ganó', $statement['movements'][0]['type_label']);
        $this->assertSame('Canjeó', $statement['movements'][1]['type_label']);
        $this->assertEqualsWithDelta(300.00, $statement['movements'][1]['balance'], 0.001);
        $this->assertEqualsWithDelta(500.00, $statement['movements'][2]['balance'], 0.001);

        // El recibo de ESE cobro dice lo mismo (pagado / ganado / saldo).
        $summary = app(LoyaltyService::class)->summaryForPayment((int) Payment::firstOrFail()->id);
        $this->assertTrue($summary['has']);
        $this->assertEqualsWithDelta(200.00, $summary['redeemed'], 0.001);
        $this->assertEqualsWithDelta(23.20, $summary['earned'], 0.001);
        $this->assertEqualsWithDelta(323.20, $summary['balance'], 0.001);
    }

    public function test_el_expediente_publica_el_estado_de_cuenta_de_puntos(): void
    {
        $this->studyType('Consulta de valoración', 2.0);
        $patient = $this->patient('Irene');
        $this->seedBalance($patient, 120.00);

        $response = $this->actingAs($this->cajero)->get("/patients/{$patient->id}/expediente");
        $response->assertOk();

        $loyalty = $response->viewData('page')['props']['loyalty'];
        $this->assertEqualsWithDelta(120.00, $loyalty['balance'], 0.001);
        $this->assertCount(1, $loyalty['movements']);
        $this->assertNotNull($loyalty['card']);
    }

    public function test_la_tarjeta_es_una_por_paciente_y_se_liga_por_expediente(): void
    {
        $patient = $this->patient('Hilda');
        $loyalty = app(LoyaltyService::class);

        $primera = $loyalty->ensureCard($patient, 'expediente');
        $segunda = $loyalty->ensureCard($patient, 'caja');

        $this->assertSame($primera->id, $segunda->id, 'Una sola tarjeta por expediente.');
        $this->assertSame(1, LoyaltyCard::where('patient_id', $patient->id)->count());

        // Y otro paciente con el MISMO nombre tiene la suya: se liga por expediente, no
        // por nombre (lo que fallaba en el FileMaker que esto sustituye).
        $homonimo = $this->patient('Hilda');
        $this->assertNotSame($primera->id, $loyalty->ensureCard($homonimo)->id);
    }

    public function test_puntos_es_una_forma_de_pago_no_tecleable_en_el_pos(): void
    {
        // El enum la declara con la clave EXACTA que el corte (M5) ya esperaba…
        $this->assertSame('puntos', PaymentMethod::PUNTOS->value);
        $this->assertContains('puntos', CorteService::NOT_COLLECTED_METHODS);

        // …y los match exhaustivos la cubren (si no, UnhandledMatchError en producción).
        $this->assertSame('Puntos (canje)', PaymentMethod::PUNTOS->label());
        $this->assertSame('99', PaymentMethod::PUNTOS->satFormaPago());

        // Pero la caja NO la puede elegir a mano: la pone el recuadro de la tarjeta.
        $this->assertFalse(PaymentMethod::PUNTOS->selectableInPos());
        $options = collect(PaymentMethod::options())->keyBy('value');
        $this->assertFalse($options['puntos']['selectable']);
        $this->assertTrue($options['efectivo']['selectable']);
    }

    public function test_el_porcentaje_de_puntos_se_edita_desde_catalogos(): void
    {
        // El % vive en el CATÁLOGO, no en el código: se cambia sin programador.
        $type = $this->studyType('Consulta de valoración', 2.0);
        $modality = Modality::firstOrCreate(['code' => 'CEX'], ['name' => 'Consulta Externa', 'active' => true]);

        $this->actingAs($this->cajero)->post('/catalogs/services', [
            'id' => $type->id,
            'name' => $type->name,
            'modality_id' => $modality->id,
            'is_interpretable' => true,
            'active' => true,
            'points_percent' => 5,
        ])->assertSessionHasNoErrors();

        $this->assertEqualsWithDelta(5.0, (float) $type->fresh()->points_percent, 0.001);

        // Un guardado que NO manda la columna no la resetea a 2 (el 0 sí es legítimo).
        $this->actingAs($this->cajero)->post('/catalogs/services', [
            'id' => $type->id,
            'name' => $type->name,
            'modality_id' => $modality->id,
            'is_interpretable' => true,
            'active' => true,
        ])->assertSessionHasNoErrors();

        $this->assertEqualsWithDelta(5.0, (float) $type->fresh()->points_percent, 0.001);
    }
}
