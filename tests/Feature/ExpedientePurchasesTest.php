<?php

namespace Tests\Feature;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Modality;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Setting;
use App\Models\Study;
use App\Models\StudyCost;
use App\Models\StudyType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * EXPEDIENTE · pestaña COMPRAS — «¿qué me cobraron?».
 *
 * Era la pregunta más común del mostrador y para contestarla había que salirse del
 * expediente a buscar el cobro, con el paciente esperando.
 *
 * Lo que amarra:
 *  1. Un cobro MIXTO muestra sus DOS formas de pago, no solo la primera. Es el error
 *     clásico de leer `payments.payment_method` en vez de recorrer los tenders.
 *  2. El expediente de un paciente NO muestra los cobros de otro. Suena obvio; es
 *     exactamente la fuga que aparece cuando alguien «optimiza» la consulta después.
 *  3. El renglón se despliega a los servicios que lo formaron.
 *  4. Los puntos ganados en ese cobro salen en su renglón.
 */
class ExpedientePurchasesTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private Payer $publico;

    private User $cajero;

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
        $this->cajero = User::forceCreate([
            'name' => 'Caja Uno', 'email' => 'caja.compras@test.local', 'password' => bcrypt('secret'),
            'role' => UserRole::ADMIN, 'branch_id' => $this->branch->id, 'active' => true,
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

    /** @param array<string,float> $services nombre => precio s/IVA */
    private function makeStudy(Patient $patient, array $services): Study
    {
        $modality = Modality::firstOrCreate(['code' => 'CEX'], ['name' => 'Consulta Externa', 'active' => true]);

        $study = Study::create([
            'patient_id' => $patient->id,
            'branch_id' => $this->branch->id,
            'payer_id' => $this->publico->id,
            'study_date' => now(),
            'status' => StudyStatus::ENTREGADO->value,
        ]);

        foreach ($services as $name => $price) {
            $type = StudyType::firstOrCreate(
                ['name' => $name],
                ['modality_id' => $modality->id, 'active' => true, 'points_percent' => 2.0],
            );
            $study->studyTypes()->attach($type->id);
            StudyCost::create(['study_id' => $study->id, 'study_type_id' => $type->id, 'price' => $price]);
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

    /** @return array<string,mixed> */
    private function props(Patient $patient): array
    {
        $res = $this->actingAs($this->cajero)->get("/patients/{$patient->id}/expediente");
        $res->assertOk();

        return $res->viewData('page')['props'];
    }

    /** @return list<array<string,mixed>> */
    private function purchases(Patient $patient): array
    {
        return $this->props($patient)['purchases'];
    }

    /**
     * Un cobro mixto tiene DOS formas de pago. Leer `payments.payment_method` enseñaría
     * solo la dominante y el paciente vería «Efectivo $1,160» sobre un pago partido.
     */
    public function test_un_cobro_mixto_muestra_sus_dos_formas_de_pago(): void
    {
        $ana = $this->patient('Ana');
        $study = $this->makeStudy($ana, ['Consulta de valoración' => 1000.00]);

        $this->checkout($study, [
            ['method' => 'efectivo', 'amount' => 660.00],
            ['method' => 'debito', 'amount' => 500.00],
        ])->assertSessionHasNoErrors();

        $rows = $this->purchases($ana);

        $this->assertCount(1, $rows);
        $this->assertCount(2, $rows[0]['tenders'], 'Un cobro mixto trae sus dos tenders, no solo el primero.');

        $metodos = array_column($rows[0]['tenders'], 'method');
        sort($metodos);
        $this->assertSame(['debito', 'efectivo'], $metodos);

        // Y las etiquetas salen del enum del servidor, no de un mapa duplicado en Vue.
        $labels = array_column($rows[0]['tenders'], 'label');
        $this->assertContains('Tarjeta Débito', $labels);
        $this->assertContains('Efectivo', $labels);

        $this->assertEqualsWithDelta(1160.00, $rows[0]['total'], 0.01);
    }

    /** El expediente de un paciente NO puede enseñar los cobros de otro. */
    public function test_el_expediente_no_muestra_los_cobros_de_otro_paciente(): void
    {
        $ana = $this->patient('Ana');
        $beto = $this->patient('Beto');

        $this->checkout($this->makeStudy($ana, ['Consulta de valoración' => 1000.00]),
            [['method' => 'efectivo', 'amount' => 1160.00]])->assertSessionHasNoErrors();
        $this->checkout($this->makeStudy($beto, ['Ultrasonido mamario' => 2000.00]),
            [['method' => 'efectivo', 'amount' => 2320.00]])->assertSessionHasNoErrors();

        $deAna = $this->purchases($ana);
        $deBeto = $this->purchases($beto);

        $this->assertCount(1, $deAna);
        $this->assertCount(1, $deBeto);
        $this->assertEqualsWithDelta(1160.00, $deAna[0]['total'], 0.01);
        $this->assertEqualsWithDelta(2320.00, $deBeto[0]['total'], 0.01);
        $this->assertNotSame($deAna[0]['id'], $deBeto[0]['id']);
    }

    /** El renglón se despliega a los servicios que lo formaron, y a los puntos que ganó. */
    public function test_el_renglon_trae_su_desglose_de_servicios_y_los_puntos_del_cobro(): void
    {
        $ana = $this->patient('Ana');
        $study = $this->makeStudy($ana, ['Consulta de valoración' => 1000.00, 'Ultrasonido mamario' => 500.00]);

        $this->checkout($study, [['method' => 'efectivo', 'amount' => 1740.00]])
            ->assertSessionHasNoErrors();

        $rows = $this->purchases($ana);

        $nombres = array_column($rows[0]['services'], 'name');
        sort($nombres);
        $this->assertSame(['Consulta de valoración', 'Ultrasonido mamario'], $nombres);

        // 2% del catálogo sobre lo cobrado CON IVA: 1,500 × 1.16 × 2% = 34.80 pts.
        $this->assertEqualsWithDelta(34.80, $rows[0]['points_earned'], 0.01);
        $this->assertEqualsWithDelta(0.0, $rows[0]['points_redeemed'], 0.01);

        // Fecha y hora formateadas en SERVIDOR: Eloquent serializa a UTC y un cobro de
        // las 21:00 se pintaría con la fecha del día siguiente si lo hiciera la vista.
        $this->assertSame(now()->toDateString(), $rows[0]['date']);
        $this->assertMatchesRegularExpression('/^\d{2}:\d{2}$/', $rows[0]['time']);
    }

    public function test_un_paciente_sin_cobros_no_rompe_el_expediente(): void
    {
        $this->assertSame([], $this->purchases($this->patient('Ana')));
    }

    /**
     * Un paciente SIN TARJETA no rompe el expediente ni ve una sección de puntos vacía: el
     * estado de cuenta llega con `card => null`, saldo en cero y sin movimientos, que es
     * justo de lo que la vista se agarra para no pintarla.
     *
     * Y abrir el expediente NO da de alta ninguna tarjeta: el alta implícita es del primer
     * COBRO y la explícita es del botón. Si consultar creara tarjetas, el reporte de
     * pasivo contaría plásticos que nadie pidió.
     */
    public function test_un_paciente_sin_tarjeta_no_ve_la_seccion_de_puntos_y_no_rompe(): void
    {
        $ana = $this->patient('Ana');

        $loyalty = $this->props($ana)['loyalty'];

        $this->assertNull($loyalty['card']);
        $this->assertSame([], $loyalty['movements']);
        $this->assertEqualsWithDelta(0.0, $loyalty['balance'], 0.001);

        $this->assertDatabaseCount('loyalty_cards', 0);
    }

    /**
     * Entregar plástico es mover el programa de puntos: el expediente le dice a la vista
     * si este usuario puede hacerlo (`canCharge`), en vez de que Vue adivine por el rol.
     */
    public function test_el_expediente_declara_si_el_usuario_puede_entregar_tarjeta(): void
    {
        $ana = $this->patient('Ana');

        $this->assertTrue($this->props($ana)['canCharge']);

        // Enfermería SÍ abre el expediente (`ver-pacientes`) pero NO cobra: es justo el
        // rol donde la diferencia se nota.
        $enfermera = User::forceCreate([
            'name' => 'Enfermera', 'email' => 'enfermeria.compras@test.local', 'password' => bcrypt('secret'),
            'role' => UserRole::ENFERMERIA, 'branch_id' => $this->branch->id, 'active' => true,
        ]);

        $res = $this->actingAs($enfermera)->get("/patients/{$ana->id}/expediente");
        $res->assertOk();
        $this->assertFalse($res->viewData('page')['props']['canCharge']);
    }
}
