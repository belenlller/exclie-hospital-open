<?php

namespace Tests\Feature;

use App\Domain\Reports\CorteService;
use App\Enums\PaymentMethod;
use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Http\Controllers\ReportController;
use App\Models\Branch;
use App\Models\Client;
use App\Models\Emisor;
use App\Models\Invoice;
use App\Models\Modality;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Payment;
use App\Models\PaymentTender;
use App\Models\PriceList;
use App\Models\Setting;
use App\Models\Study;
use App\Models\StudyCost;
use App\Models\StudyType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * REPORTES con el modelo del legacy `/reporte` (paquete del 22-ago-2026, §M5).
 *
 * Lo que estas pruebas amarran, y que un refactor no puede romper en silencio:
 *
 *  1. SÁBANA — el cobro REAL de caja se reparte entre los servicios del estudio en
 *     proporción a su precio, y la suma de las líneas cuadra EXACTO con el comprobante
 *     (incluso cuando el reparto no es exacto y la última línea absorbe el redondeo).
 *  2. SÁBANA — los pendientes valen catálogo × 1.16 y los cancelados no existen.
 *  3. CORTE — cobrado + no cobrado == total de los cobros, SIEMPRE. Cortesía y crédito no
 *     inflan el cajón; el cambio del efectivo tampoco.
 *  4. Los cuatro reportes derivados (departamentos, directivo, productividad y
 *     rentabilidad) cuadran con la sábana: salen de sus mismas líneas.
 *  5. El export CSV tiene UNA RAMA POR TIPO — ningún reporte cae al layout de otro.
 *  6. El scoping por unidad manda sobre el request y sin permiso no se entra.
 */
class ReportsLegacyTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private Payer $payer;

    private User $admin;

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
        $this->payer = Payer::create(['name' => 'Público en General', 'active' => true]);
        $this->admin = $this->user(UserRole::ADMIN, $this->branch);
    }

    // ---------------------------------------------------------------- helpers

    private function user(UserRole $role, ?Branch $branch = null, string $name = 'Admin'): User
    {
        // Directo con forceCreate: `users` no tiene `email_verified_at` (ver PhiPrintRouteGatesTest).
        return User::forceCreate([
            'name' => $name,
            'email' => 'rep'.(++self::$seq).'@test.local',
            'password' => bcrypt('secret'),
            'role' => $role,
            'branch_id' => $branch?->id,
            'active' => true,
        ]);
    }

    private function studyType(string $name): StudyType
    {
        $modality = Modality::firstOrCreate(['code' => 'CEX'], ['name' => 'Consulta Externa', 'active' => true]);

        return StudyType::firstOrCreate(['name' => $name], ['modality_id' => $modality->id, 'active' => true]);
    }

    /**
     * Un procedimiento con sus servicios y precios de catálogo (s/IVA).
     *
     * @param  array<string,float>  $services  nombre del servicio => precio s/IVA
     */
    private function makeStudy(array $services, string $date = '2026-08-10 09:00:00', ?int $status = null, ?Branch $branch = null): Study
    {
        $patient = Patient::create([
            'first_name' => 'Ana', 'paternal_last_name' => 'López', 'maternal_last_name' => 'Ruiz',
            'birth_date' => '1990-05-04', 'municipality' => 'CHIHUAHUA', 'phone_primary' => '6140000000',
        ]);

        $study = Study::create([
            'patient_id' => $patient->id,
            'branch_id' => ($branch ?? $this->branch)->id,
            'payer_id' => $this->payer->id,
            'study_date' => $date,
            'status' => $status ?? StudyStatus::ENTREGADO->value,
        ]);

        foreach ($services as $name => $price) {
            $type = $this->studyType($name);
            $study->studyTypes()->attach($type->id);
            StudyCost::create([
                'study_id' => $study->id,
                'study_type_id' => $type->id,
                'price' => $price,
                'doctor_fee' => round($price * 0.30, 2),
                'technician_fee' => round($price * 0.10, 2),
                'material_cost' => round($price * 0.05, 2),
            ]);
        }

        return $study;
    }

    /**
     * Un cobro por un importe c/IVA exacto (lo que quedó en caja).
     *
     * @param  Study[]  $studies
     * @param  array<string,float>  $tenders  método => importe entregado
     */
    private function pay(array $studies, float $total, array $tenders = [], string $date = '2026-08-10'): Payment
    {
        $tenders = $tenders ?: [PaymentMethod::EFECTIVO->value => $total];
        $tendered = array_sum($tenders);

        $payment = Payment::create([
            'branch_id' => $this->branch->id,
            'collected_by' => $this->admin->id,
            'payment_method' => array_key_first($tenders),
            'subtotal' => round($total / 1.16, 2),
            'tax' => round($total - $total / 1.16, 2),
            'discount_amount' => 0,
            'discount_type' => 'pesos',
            'total' => $total,
            'amount_tendered' => $tendered,
            'change_given' => round($tendered - $total, 2),
            'receipt_folio' => 1000 + Payment::count(),
        ]);
        // Fecha del cobro fijada a mano: el corte se mide por `payments.created_at`.
        $payment->forceFill(['created_at' => $date.' 10:00:00', 'updated_at' => $date.' 10:00:00'])->save();

        $payment->studies()->attach(collect($studies)->pluck('id')->all());

        foreach ($tenders as $method => $amount) {
            PaymentTender::create(['payment_id' => $payment->id, 'method' => $method, 'amount' => $amount]);
        }

        return $payment;
    }

    private function report(string $tipo, array $extra = [], ?User $as = null): array
    {
        $response = $this->actingAs($as ?? $this->admin)->get('/reports?'.http_build_query(array_merge([
            'tipo' => $tipo,
            'start_date' => '2026-08-01',
            'end_date' => '2026-08-31',
        ], $extra)));

        $response->assertOk();

        return $response->viewData('page')['props']['report'];
    }

    // ---------------------------------------------------------------- sábana

    public function test_sabana_reparte_el_cobro_entre_servicios_en_proporcion_al_precio(): void
    {
        // Procedimiento de 2 servicios: 1,000 y 3,000 s/IVA (25% / 75%). Se cobra completo.
        $study = $this->makeStudy(['Consulta de valoración' => 1000.00, 'Curación mayor' => 3000.00]);
        $this->pay([$study], 4640.00); // 4,000 × 1.16

        $report = $this->report('sabana');
        $lines = collect($report['lines'])->keyBy('service');

        $this->assertCount(2, $report['lines']);
        $this->assertEqualsWithDelta(1160.00, $lines['Consulta de valoración']['price_total'], 0.001);
        $this->assertEqualsWithDelta(3480.00, $lines['Curación mayor']['price_total'], 0.001);
        $this->assertSame('Pagado', $lines['Consulta de valoración']['status']);

        // La suma de las líneas cuadra EXACTO con el comprobante.
        $this->assertEqualsWithDelta(4640.00, collect($report['lines'])->sum('price_total'), 0.001);
        $this->assertEqualsWithDelta(4640.00, $report['totals']['paid'], 0.001);
        $this->assertEqualsWithDelta(0.0, $report['totals']['pending'], 0.001);
    }

    public function test_sabana_reparte_un_cobro_con_descuento_manteniendo_las_proporciones(): void
    {
        // Mismos servicios, pero en caja entró la MITAD (descuento del 50%).
        $study = $this->makeStudy(['Consulta de valoración' => 1000.00, 'Curación mayor' => 3000.00]);
        $this->pay([$study], 2320.00);

        $lines = collect($this->report('sabana')['lines'])->keyBy('service');

        $this->assertEqualsWithDelta(580.00, $lines['Consulta de valoración']['price_total'], 0.001);
        $this->assertEqualsWithDelta(1740.00, $lines['Curación mayor']['price_total'], 0.001);
    }

    public function test_sabana_la_ultima_linea_absorbe_el_redondeo_del_reparto(): void
    {
        // 3 servicios iguales y un cobro que no divide exacto: 1,000 / 3 = 333.333…
        $study = $this->makeStudy(['Curación' => 500.00, 'Retiro de puntos' => 500.00, 'Valoración' => 500.00]);
        $this->pay([$study], 1000.00);

        $report = $this->report('sabana');
        $amounts = collect($report['lines'])->pluck('price_total')->sort()->values()->all();

        $this->assertSame([333.33, 333.33, 333.34], $amounts);
        // Invariante: ni un centavo se pierde ni se inventa en el reparto.
        $this->assertEqualsWithDelta(1000.00, array_sum($amounts), 0.001);
        $this->assertEqualsWithDelta(1000.00, $report['totals']['total'], 0.001);
    }

    public function test_sabana_prorratea_un_cobro_que_cubre_varios_procedimientos(): void
    {
        $a = $this->makeStudy(['Curación' => 1000.00]);
        $b = $this->makeStudy(['Valoración' => 1000.00]);
        $this->pay([$a, $b], 2320.00);

        $report = $this->report('sabana');

        $this->assertCount(2, $report['lines']);
        foreach ($report['lines'] as $line) {
            $this->assertEqualsWithDelta(1160.00, $line['price_total'], 0.001);
        }
        $this->assertEqualsWithDelta(2320.00, $report['totals']['paid'], 0.001);
    }

    public function test_sabana_valua_los_pendientes_a_catalogo_con_iva_y_excluye_cancelados(): void
    {
        $this->makeStudy(['Curación mayor' => 2000.00]); // pendiente
        $this->makeStudy(['Curación' => 900.00], '2026-08-12 08:00:00', StudyStatus::CANCELADO->value);

        $report = $this->report('sabana');

        $this->assertCount(1, $report['lines'], 'el cancelado no entra al universo del reporte');
        $this->assertSame('Pendiente', $report['lines'][0]['status']);
        $this->assertEqualsWithDelta(2320.00, $report['lines'][0]['price_total'], 0.001);
        $this->assertEqualsWithDelta(2320.00, $report['totals']['pending'], 0.001);
        $this->assertEqualsWithDelta(0.0, $report['totals']['paid'], 0.001);
    }

    public function test_sabana_marca_el_servicio_sin_precio_en_catalogo(): void
    {
        $this->makeStudy(['Consulta de valoración' => 0.00]);

        $line = $this->report('sabana')['lines'][0];

        $this->assertSame('SIN PRECIO EN CATÁLOGO', $line['mark']);
        $this->assertEqualsWithDelta(0.0, $line['price_total'], 0.001);
    }

    public function test_sabana_cae_al_precio_de_lista_cuando_el_procedimiento_no_trae_costo(): void
    {
        // Sin `study_costs`: el precio de reparto sale de `price_list` (servicio × dependencia).
        $type = $this->studyType('Endoscopía');
        PriceList::create(['study_type_id' => $type->id, 'payer_id' => $this->payer->id, 'price' => 800.00]);

        $study = $this->makeStudy([]);
        $study->studyTypes()->attach($type->id);

        $line = $this->report('sabana')['lines'][0];

        $this->assertSame('', $line['mark']);
        $this->assertEqualsWithDelta(928.00, $line['price_total'], 0.001); // 800 × 1.16
    }

    public function test_sabana_respeta_el_filtro_por_dependencia(): void
    {
        $otro = Payer::create(['name' => 'Convenio Empresa', 'active' => true]);
        $this->makeStudy(['Curación' => 1000.00]);
        $conConvenio = $this->makeStudy(['Valoración' => 700.00]);
        $conConvenio->update(['payer_id' => $otro->id]);

        $report = $this->report('sabana', ['payer_id' => $otro->id]);

        $this->assertCount(1, $report['lines']);
        $this->assertSame('Convenio Empresa', $report['lines'][0]['payer']);
    }

    public function test_sabana_incluye_el_ultimo_dia_completo_del_rango(): void
    {
        // `studies.study_date` es DATETIME: un `<= '2026-08-31'` a secas perdería todo lo
        // del último día después de medianoche. Por eso whereDate en AMBOS extremos.
        $this->makeStudy(['Curación' => 1000.00], '2026-07-31 23:30:00');   // fuera por abajo
        $this->makeStudy(['Valoración' => 1000.00], '2026-08-31 23:30:00'); // dentro, al filo

        $report = $this->report('sabana');

        $this->assertCount(1, $report['lines']);
        $this->assertSame('Valoración', $report['lines'][0]['service']);
    }

    public function test_sabana_formatea_la_hora_en_el_servidor(): void
    {
        $this->makeStudy(['Curación' => 100.00], '2026-08-10 14:35:00');

        $line = $this->report('sabana')['lines'][0];

        $this->assertSame('2026-08-10', $line['date']);
        $this->assertSame('14:35', $line['time']);
    }

    // ----------------------------------------------------------------- corte

    public function test_corte_separa_lo_cobrado_de_lo_no_cobrado_y_ambos_suman_el_total(): void
    {
        $efectivo = $this->makeStudy(['Curación' => 1000.00]);
        $cortesia = $this->makeStudy(['Valoración' => 1000.00]);
        $mixto = $this->makeStudy(['Curación mayor' => 1000.00]);

        $this->pay([$efectivo], 1160.00, [PaymentMethod::EFECTIVO->value => 1160.00]);
        $this->pay([$cortesia], 1160.00, [PaymentMethod::CORTESIA->value => 1160.00]);
        $this->pay([$mixto], 1160.00, [
            PaymentMethod::EFECTIVO->value => 500.00,
            PaymentMethod::TARJETA_DEBITO->value => 660.00,
        ]);

        $report = $this->report('corte');
        $t = $report['totals'];

        $this->assertEqualsWithDelta(2320.00, $t['collected'], 0.001, 'efectivo 1160 + (500 efectivo + 660 débito)');
        $this->assertEqualsWithDelta(1160.00, $t['not_collected'], 0.001, 'la cortesía no entra a caja');
        $this->assertEqualsWithDelta(3480.00, $t['total'], 0.001);

        // INVARIANTE del corte.
        $this->assertEqualsWithDelta($t['total'], $t['collected'] + $t['not_collected'], 0.001);

        $collected = collect($report['collected'])->keyBy('method');
        $this->assertEqualsWithDelta(1660.00, $collected[PaymentMethod::EFECTIVO->value]['total'], 0.001);
        $this->assertEqualsWithDelta(660.00, $collected[PaymentMethod::TARJETA_DEBITO->value]['total'], 0.001);

        $this->assertSame(PaymentMethod::CORTESIA->value, $report['notCollected'][0]['method']);
        $this->assertSame('Cortesía', $report['notCollected'][0]['label']);
    }

    public function test_corte_manda_el_credito_de_convenio_a_no_cobrado(): void
    {
        $study = $this->makeStudy(['Curación mayor' => 5000.00]);
        $this->pay([$study], 5800.00, [PaymentMethod::CREDITO->value => 5800.00]);

        $t = $this->report('corte')['totals'];

        $this->assertEqualsWithDelta(0.0, $t['collected'], 0.001);
        $this->assertEqualsWithDelta(5800.00, $t['not_collected'], 0.001);
        $this->assertEqualsWithDelta($t['total'], $t['collected'] + $t['not_collected'], 0.001);
    }

    public function test_corte_no_infla_la_caja_con_el_cambio_del_efectivo(): void
    {
        // Total 1,160 pero el paciente entregó 1,500: el cambio (340) NO es venta.
        $study = $this->makeStudy(['Curación' => 1000.00]);
        $this->pay([$study], 1160.00, [PaymentMethod::EFECTIVO->value => 1500.00]);

        $report = $this->report('corte');

        $this->assertEqualsWithDelta(1160.00, $report['collected'][0]['total'], 0.001);
        $this->assertEqualsWithDelta(1160.00, $report['totals']['total'], 0.001);
    }

    public function test_corte_cuadra_aunque_el_cobro_no_tenga_formas_de_pago_registradas(): void
    {
        // Cobros antiguos (o migrados) sin filas en `payment_tenders`: el corte cae en
        // `payments.payment_method` y la invariante debe seguir cuadrando.
        $study = $this->makeStudy(['Curación' => 1000.00]);
        $payment = $this->pay([$study], 1160.00);
        $payment->tenders()->delete();

        $t = $this->report('corte')['totals'];

        $this->assertEqualsWithDelta(1160.00, $t['collected'], 0.001);
        $this->assertEqualsWithDelta($t['total'], $t['collected'] + $t['not_collected'], 0.001);
    }

    public function test_corte_lista_los_pendientes_y_calcula_la_venta_del_periodo(): void
    {
        $cobrado = $this->makeStudy(['Curación' => 1000.00]);
        $this->pay([$cobrado], 1160.00);
        $this->makeStudy(['Valoración' => 2000.00]); // sin cobro

        $report = $this->report('corte');

        $this->assertCount(1, $report['pending']);
        $this->assertEqualsWithDelta(2320.00, $report['pending'][0]['total'], 0.001);
        $this->assertEqualsWithDelta(2320.00, $report['totals']['pending'], 0.001);
        $this->assertEqualsWithDelta(3480.00, $report['totals']['sales'], 0.001, 'cobros + pendientes');
    }

    public function test_corte_desglosa_por_usuario_y_forma_de_pago(): void
    {
        $study = $this->makeStudy(['Curación' => 1000.00]);
        $this->pay([$study], 1160.00, [
            PaymentMethod::EFECTIVO->value => 600.00,
            PaymentMethod::TARJETA_CREDITO->value => 560.00,
        ]);

        $cashier = $this->report('corte')['byCashier'][0];

        $this->assertSame('Admin', $cashier['cashier']);
        $this->assertCount(2, $cashier['methods']);
        $this->assertEqualsWithDelta(1160.00, $cashier['total'], 0.001);
        foreach ($cashier['methods'] as $method) {
            $this->assertTrue($method['collected'], 'efectivo y tarjeta sí entran a caja');
        }
    }

    public function test_la_lista_de_no_cobrados_es_extensible_y_ya_contempla_los_puntos(): void
    {
        // Único punto a tocar cuando nazca una forma de pago que no entra a caja.
        // `puntos` (canje de la tarjeta de cliente frecuente, M6) ya está reservada: en
        // cuanto PaymentMethod la declare, el corte la manda sola a «No cobrado».
        $this->assertContains('puntos', CorteService::NOT_COLLECTED_METHODS);
        $this->assertContains(PaymentMethod::CORTESIA->value, CorteService::NOT_COLLECTED_METHODS);
        $this->assertContains(PaymentMethod::CREDITO->value, CorteService::NOT_COLLECTED_METHODS);
    }

    // ------------------------------------------------- reportes derivados

    public function test_los_cuatro_reportes_derivados_cuadran_con_la_sabana(): void
    {
        $operador = $this->user(UserRole::TECNICO, $this->branch, 'Operador');
        $medico = $this->user(UserRole::MEDICO, $this->branch, 'Dr. Demo');

        $study = $this->makeStudy(['Consulta de valoración' => 1000.00, 'Curación mayor' => 3000.00]);
        $study->update(['technician_id' => $operador->id, 'radiologist_id' => $medico->id]);
        $this->pay([$study], 4640.00);
        $this->makeStudy(['Curación' => 500.00]); // pendiente: 580 c/IVA

        $esperado = 4640.00 + 580.00;

        $this->assertEqualsWithDelta($esperado, $this->report('sabana')['totals']['total'], 0.001);
        $this->assertEqualsWithDelta($esperado, collect($this->report('modalidad')['rows'])->sum('amount'), 0.001);
        $this->assertEqualsWithDelta($esperado, $this->report('directivo')['totals']['amount'], 0.001);
        $this->assertEqualsWithDelta($esperado, collect($this->report('productividad')['surgeons'])->sum('amount'), 0.001);
        $this->assertEqualsWithDelta($esperado, collect($this->report('productividad')['operators'])->sum('amount'), 0.001);
        $this->assertEqualsWithDelta($esperado, $this->report('rentabilidad')['summary']['ingreso'], 0.001);

        $productividad = $this->report('productividad');
        $porMedico = collect($productividad['surgeons'])->keyBy('name');
        $this->assertSame(1, $porMedico['Dr. Demo']['studies']);
        $this->assertEqualsWithDelta(4640.00, $porMedico['Dr. Demo']['amount'], 0.001);
        $this->assertNotNull(collect($productividad['operators'])->firstWhere('name', 'Operador'));

        // Honorarios del directivo: 30% médico / 10% técnico sobre catálogo s/IVA.
        $directivo = $this->report('directivo');
        $this->assertEqualsWithDelta(1350.00, $directivo['totals']['doctor_fees'], 0.01);
        $this->assertEqualsWithDelta(450.00, $directivo['totals']['technician_fees'], 0.01);

        // Rentabilidad: costo directo = honorarios (30% + 10%) + material (5%) del catálogo.
        $rent = $this->report('rentabilidad')['summary'];
        $this->assertEqualsWithDelta(4500.00 * 0.45, $rent['costo'], 0.01);
        $this->assertEqualsWithDelta($rent['ingreso_neto'] - $rent['costo'], $rent['utilidad'], 0.01);
    }

    // -------------------------------------------------------------- facturas

    public function test_facturas_lista_los_cfdi_del_periodo_por_fecha_de_timbrado(): void
    {
        $cliente = Client::create([
            'legal_name' => 'PACIENTE DE PRUEBA SA DE CV',
            'tax_id' => 'XAXX010101000',
            'tax_system' => '601',
            'zip' => '31000',
        ]);
        $emisor = Emisor::create(['name' => 'Hospital Demo', 'rfc' => 'HSA800101AAA']);

        $base = [
            'type' => 'normal', 'emisor_id' => $emisor->id, 'client_id' => $cliente->id,
            'branch_id' => $this->branch->id, 'series' => 'A',
        ];

        $timbrada = Invoice::create($base + [
            'folio' => '101', 'uuid' => 'UUID-1', 'status' => 'stamped',
            'subtotal' => 1000.00, 'tax' => 160.00, 'total' => 1160.00, 'stamped_at' => '2026-08-10 12:00:00',
        ]);
        Invoice::create($base + [
            'folio' => '102', 'uuid' => 'UUID-2', 'status' => 'canceled',
            'subtotal' => 500.00, 'tax' => 80.00, 'total' => 580.00, 'stamped_at' => '2026-08-11 12:00:00',
        ]);
        // Fuera del periodo fiscal: no debe aparecer.
        Invoice::create($base + [
            'folio' => '099', 'uuid' => 'UUID-0', 'status' => 'stamped',
            'subtotal' => 900.00, 'tax' => 144.00, 'total' => 1044.00, 'stamped_at' => '2026-07-20 12:00:00',
        ]);

        $report = $this->report('facturas');

        $this->assertCount(2, $report['rows']);
        $this->assertSame(1, $report['totals']['issued_count']);
        $this->assertEqualsWithDelta(1160.00, $report['totals']['issued_amount'], 0.001);
        $this->assertSame(1, $report['totals']['canceled_count']);
        $this->assertEqualsWithDelta(580.00, $report['totals']['canceled_amount'], 0.001);

        $fila = collect($report['rows'])->firstWhere('uuid', $timbrada->uuid);
        $this->assertSame('A 101', $fila['serie_folio']);
        $this->assertSame('Timbrada', $fila['status']);
        $this->assertSame('2026-08-10', $fila['date']);

        // Absorbe el antiguo «Pacientes vs Clientes»: el resumen por receptor sigue ahí.
        $this->assertCount(1, $report['byClient']);
        $this->assertSame('XAXX010101000', $report['byClient'][0]['tax_id']);
        $this->assertSame(2, $report['byClient'][0]['invoices_count']);
        $this->assertSame(1, $report['totals']['clients_total']);
    }

    // ------------------------------------------------------------ export CSV

    /**
     * Cada tipo tiene su PROPIA rama en `csvRows()`. El agujero que hay que no repetir: un
     * tipo sin rama caía al layout de otro reporte y el usuario se llevaba números que no pidió.
     */
    public function test_el_export_csv_tiene_una_rama_propia_por_cada_tipo(): void
    {
        $study = $this->makeStudy(['Consulta de valoración' => 1000.00]);
        $this->pay([$study], 1160.00);

        $encabezados = [
            'sabana' => 'ID Estudio',
            'corte' => 'COBRADO — entra a caja',
            'productividad' => 'Médico responsable',
            'modalidad' => 'Departamento',
            'directivo' => 'Servicio',
            'facturas' => 'Serie-Folio',
            'rentabilidad' => 'Ingreso c/IVA',
            'residentes' => 'Residente',
            'sinmedico' => 'ID Procedimiento',
            // Décimo tipo: el pasivo de puntos. Su encabezado dice AL DÍA DE HOY porque
            // no tiene rango de fechas (aunque aquí se le manden, como a los otros nueve).
            'puntos' => 'PASIVO DEL PROGRAMA DE PUNTOS',
            // Undécimo tipo: el semanal de terapias de rehabilitación (SPEC §3). Se exporta
            // igual desde aquí (el admin tiene los dos permisos) y desde su propia puerta
            // `/reportes/terapias/export`, que es por donde entran médico y enfermería.
            'terapias' => 'REPORTE SEMANAL DE TERAPIAS DE REHABILITACIÓN',
        ];

        // Si se agrega una clave a `TYPES` y no se le pone su encabezado aquí, esto falla:
        // ningún tipo nuevo puede colarse sin su propia rama de CSV (la tercera pata).
        $tipos = new \ReflectionClassConstant(ReportController::class, 'TYPES');
        $this->assertSame(
            [],
            array_diff($tipos->getValue(), array_keys($encabezados)),
            'hay un tipo de reporte sin encabezado propio en esta prueba'
        );

        $vistos = [];
        foreach ($encabezados as $tipo => $cabecera) {
            $response = $this->actingAs($this->admin)->get('/reports/export?'.http_build_query([
                'tipo' => $tipo, 'start_date' => '2026-08-01', 'end_date' => '2026-08-31',
            ]));

            $response->assertOk();
            $response->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
            $csv = $response->streamedContent();

            $this->assertStringStartsWith("\xEF\xBB\xBF", $csv, "el CSV de {$tipo} debe llevar BOM UTF-8");
            $primera = strtok($csv, "\n");
            $this->assertStringContainsString($cabecera, $primera, "el CSV de {$tipo} no trae su propio encabezado");

            $vistos[$tipo] = $primera;
        }

        // Ningún tipo comparte encabezado con otro: nadie cayó en la rama de otro reporte.
        $this->assertCount(count($encabezados), array_unique($vistos));
    }

    public function test_el_export_csv_entrega_la_sabana_con_sus_importes(): void
    {
        $study = $this->makeStudy(['Consulta de valoración' => 1000.00]);
        $this->pay([$study], 1160.00);

        $csv = $this->actingAs($this->admin)->get('/reports/export?'.http_build_query([
            'tipo' => 'sabana', 'start_date' => '2026-08-01', 'end_date' => '2026-08-31',
        ]))->streamedContent();

        $this->assertStringContainsString('Consulta de valoración', $csv);
        $this->assertStringContainsString('1160.00', $csv);
        $this->assertStringContainsString('Pagado', $csv);
    }

    // ----------------------------------------------------- permisos y alcance

    public function test_un_rol_sin_permiso_de_reportes_no_entra(): void
    {
        $medico = $this->user(UserRole::MEDICO, $this->branch, 'Médico');

        $this->actingAs($medico)->get('/reports')->assertForbidden();
        $this->actingAs($medico)->get('/reports/export?tipo=sabana')->assertForbidden();
    }

    public function test_la_unidad_no_se_toma_del_request_crudo(): void
    {
        // Capturista ve reportes pero NO todas las unidades: queda casado a la suya aunque
        // pida otra por la URL (el scoping lo resuelve User::scopedBranch()).
        $otra = Branch::create(['name' => 'Unidad Norte']);
        $this->makeStudy(['Curación' => 1000.00], '2026-08-10 09:00:00', null, $otra);
        $this->makeStudy(['Valoración' => 700.00]); // en la unidad del capturista

        $capturista = $this->user(UserRole::CAPTURISTA, $this->branch, 'Capturista');

        $report = $this->report('sabana', ['branch_id' => $otra->id], $capturista);

        $this->assertCount(1, $report['lines']);
        $this->assertSame('Valoración', $report['lines'][0]['service']);
    }

    public function test_un_tipo_de_reporte_desconocido_cae_en_la_sabana(): void
    {
        $this->makeStudy(['Curación' => 1000.00]);

        $response = $this->actingAs($this->admin)
            ->get('/reports?tipo=../etc/passwd&start_date=2026-08-01&end_date=2026-08-31');

        $response->assertOk();
        $this->assertSame('sabana', $response->viewData('page')['props']['tipo']);
    }

    public function test_una_fecha_invalida_no_llega_al_sql_y_cae_al_periodo_por_defecto(): void
    {
        $response = $this->actingAs($this->admin)->get('/reports?'.http_build_query([
            'tipo' => 'sabana', 'start_date' => "2026-08-01' OR 1=1 --", 'end_date' => 'no-es-fecha',
        ]));

        $response->assertOk();
        $filtros = $response->viewData('page')['props']['filters'];

        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $filtros['start_date']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $filtros['end_date']);
    }
}
