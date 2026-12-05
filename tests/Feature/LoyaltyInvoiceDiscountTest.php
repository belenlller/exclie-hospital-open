<?php

namespace Tests\Feature;

use App\Domain\Billing\Exceptions\BillingException;
use App\Domain\Billing\Services\InvoiceService;
use App\Enums\PaymentMethod;
use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Client;
use App\Models\Emisor;
use App\Models\Modality;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Payment;
use App\Models\PaymentCategory;
use App\Models\PaymentTender;
use App\Models\Setting;
use App\Models\Study;
use App\Models\StudyType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * 🔴 P2 · LO PAGADO CON PUNTOS NO SE FACTURA: el canje entra al CFDI como DESCUENTO.
 *
 * El CFDI sale por el importe que el cliente realmente pagó y el canje viaja como nodo
 * Descuento repartido entre los conceptos, ANTES de impuestos. Lo que se prueba es lo
 * que el contador acabaría revisando: que el descuento cuadre al centavo contra el
 * cobro, que un cobro íntegro con puntos NO se timbre —no hay importe facturable— y que
 * el sistema se niegue en vez de improvisar cuando el descuento se come los conceptos.
 *
 * ⚠️ Las aserciones van sobre el CUERPO ENVIADO AL PAC (`Http::assertSent`), no sobre el
 * modelo guardado: el descuento NO se persiste localmente —viaja en el timbrado—, así
 * que asertar el modelo probaría el Facturapi simulado en vez del cálculo.
 */
class LoyaltyInvoiceDiscountTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Emisor $emisor;

    private Client $client;

    private Branch $branch;

    private static int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        // `Setting` memoiza la tabla por PROCESO (static): con RefreshDatabase la BD se
        // revierte pero el cache no.
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setAccessible(true);
        $prop->setValue(null, null);

        Storage::fake('local');
        config(['services.facturapi.api_key' => 'sk_test']);
        Http::fake([
            '*/invoices/*/xml' => Http::response('<cfdi/>', 200),
            '*/invoices/*/pdf' => Http::response('%PDF-1.4', 200),
            '*/customers*' => Http::response(['id' => 'cus_test'], 200),
            '*/invoices*' => Http::response([
                'id' => 'inv_test', 'uuid' => 'UUID-TEST-0001', 'folio_number' => 1,
            ], 200),
        ]);

        $this->branch = Branch::create(['name' => 'Unidad Centro']);
        $this->user = $this->makeUser();

        // La instalación ya trae su empresa madre (la deja la cadena de migraciones);
        // aquí se parte de cero para que el emisor bajo prueba sea el único.
        Emisor::query()->delete();
        $this->emisor = Emisor::create([
            'name' => 'Hospital de Demostración',
            'rfc' => 'EKU9003173C9',
            'active' => true,
            'default_sat_product_key' => '85121800',
            'default_sat_unit_key' => 'E48',
            'default_cfdi_use' => 'G03',
        ]);

        $this->client = Client::create([
            'legal_name' => 'CLIENTE SA',
            'tax_id' => 'BBB010101BBB',
            'tax_system' => '601',
            'zip' => '01000',
            'default_cfdi_use' => 'G03',
            'created_by' => $this->user->id,
        ]);
    }

    // ---------------------------------------------------------------- helpers

    private function makeUser(): User
    {
        // Directo con forceCreate: `users` no tiene `email_verified_at`.
        return User::forceCreate([
            'name' => 'Facturación '.(++self::$seq),
            'email' => 'fact'.self::$seq.'@his.test',
            'password' => bcrypt('secret'),
            'role' => UserRole::ADMIN,
            'branch_id' => $this->branch->id,
            'active' => true,
        ]);
    }

    /**
     * Cobro con `$conceptos` (precios s/IVA) y, opcionalmente, parte pagada con puntos.
     *
     * @param  array<int,float>  $conceptos
     */
    private function cobro(array $conceptos, float $canjeEnPesos = 0, ?float $totalCobro = null): Payment
    {
        $modality = Modality::firstOrCreate(['code' => 'CEX'], ['name' => 'Consulta Externa', 'active' => true]);
        $payer = Payer::firstOrCreate(['name' => 'Público en General'], ['active' => true]);
        $patient = Patient::create([
            'first_name' => 'Ana',
            'paternal_last_name' => 'López',
            'birth_date' => '1990-05-04',
            'gender' => 'F',
            'municipality' => 'ÁLVARO OBREGÓN',
            'state' => 'CIUDAD DE MÉXICO',
            'phone_primary' => '5550000000',
        ]);

        $subtotal = round(array_sum($conceptos), 2);
        // El total del COBRO puede exceder la suma de conceptos facturables (cargos que
        // no viajan al CFDI). Es el caso que cuida la guarda del descuento.
        $total = $totalCobro !== null ? round($totalCobro, 2) : round($subtotal * 1.16, 2);

        $payment = Payment::create([
            'branch_id' => $this->branch->id,
            'collected_by' => $this->user->id,
            'payment_method' => PaymentMethod::EFECTIVO->value,
            'subtotal' => $subtotal,
            'tax' => round($subtotal * 0.16, 2),
            'discount_amount' => 0,
            'discount_type' => 'pesos',
            'total' => $total,
        ]);

        foreach ($conceptos as $precio) {
            $tipo = StudyType::create([
                'name' => 'Servicio '.(++self::$seq),
                'modality_id' => $modality->id,
                'active' => true,
                'points_percent' => 2,
            ]);
            $study = Study::create([
                'patient_id' => $patient->id,
                'branch_id' => $this->branch->id,
                'payer_id' => $payer->id,
                'study_date' => now(),
            ]);
            $payment->studies()->attach($study->id);

            PaymentCategory::create([
                'payment_id' => $payment->id,
                'study_type_id' => $tipo->id,
                'amount' => $precio,
            ]);
        }

        if ($canjeEnPesos > 0) {
            PaymentTender::create([
                'payment_id' => $payment->id,
                'method' => PaymentMethod::PUNTOS->value,
                'amount' => $canjeEnPesos,
            ]);
        }
        PaymentTender::create([
            'payment_id' => $payment->id,
            'method' => PaymentMethod::EFECTIVO->value,
            'amount' => round($total - $canjeEnPesos, 2),
        ]);

        return $payment->fresh(['categories.studyType', 'studies', 'tenders']);
    }

    private function facturar(Payment $payment)
    {
        return app(InvoiceService::class)->createNormalInvoice($payment, $this->client, $this->user, $this->emisor);
    }

    /**
     * Conceptos tal como salieron hacia el SAT: el cuerpo del POST a Facturapi.
     *
     * @return array<int,array>
     */
    private function conceptosEnviados(): array
    {
        return $this->cuerpoEnviado()['items'] ?? [];
    }

    /** @return array<string,mixed> */
    private function cuerpoEnviado(): array
    {
        $body = [];
        Http::assertSent(function ($request) use (&$body) {
            if (str_contains($request->url(), '/invoices') && $request->method() === 'POST') {
                $body = $request->data();
            }

            return true;
        });

        return $body;
    }

    // ─────────────────────────── el descuento del CFDI ───────────────────────

    public function test_el_canje_baja_el_total_del_cfdi_por_su_base_sin_iva(): void
    {
        // Venta $1,160 (= $1,000 s/IVA). Se canjean $200 en puntos.
        $payment = $this->cobro([1000], 200);

        $invoice = $this->facturar($payment);

        // El descuento entra ANTES de impuestos, así que los $200 —que se cobraron CON
        // IVA— se convierten a base gravable: 200 / 1.16 = $172.41.
        $items = $this->conceptosEnviados();
        $this->assertSame(172.41, round((float) $items[0]['discount'], 2), 'El canje viaja como Descuento.');

        // El ÚNICO 1.16 del flujo: dividir dos veces daría 148.63 y el descuento saldría
        // chico (se facturaría de más).
        $this->assertNotSame(148.63, round((float) $items[0]['discount'], 2));

        // El concepto viaja por su precio COMPLETO; lo que baja es el descuento.
        $this->assertSame(1000.0, round((float) $items[0]['product']['price'], 2));

        // Y los totales de la factura bajan por el descuento: 1000 − 172.41.
        $this->assertSame(827.59, (float) $invoice->subtotal);
        $this->assertSame(132.41, (float) $invoice->tax);
        $this->assertSame(960.0, (float) $invoice->total, 'El CFDI sale por el dinero que sí entró.');
    }

    public function test_el_descuento_se_prorratea_y_el_ultimo_concepto_absorbe_el_residuo(): void
    {
        // Tres conceptos casi iguales y un canje que no divide exacto: el residuo del
        // redondeo tiene que quedarse en UNO, no repartido, o el CFDI descuadra contra
        // el cobro por centavos.
        $payment = $this->cobro([333.33, 333.33, 333.34], 116);

        $this->facturar($payment);

        $descuentos = array_map(fn ($it) => (float) ($it['discount'] ?? 0), $this->conceptosEnviados());

        // 116 / 1.16 = 100.00 exactos repartidos entre los tres, sin perder un centavo.
        $this->assertCount(3, $descuentos);
        $this->assertSame(100.0, round(array_sum($descuentos), 2), 'La suma del prorrateo es el descuento entero.');

        // Y el residuo está EN EL ÚLTIMO, no repartido entre los tres.
        $this->assertNotSame($descuentos[0], $descuentos[2], 'El último absorbe el residuo.');
        $this->assertSame($descuentos[0], $descuentos[1], 'Los anteriores llevan su prorrateo limpio.');
    }

    public function test_un_cobro_pagado_integro_con_puntos_no_se_timbra(): void
    {
        $payment = $this->cobro([1000], 1160); // el canje cubre TODO

        try {
            $this->facturar($payment);
            $this->fail('Debió negarse a timbrar un cobro sin importe facturable.');
        } catch (BillingException $e) {
            $this->assertStringContainsString('no hay importe facturable', $e->getMessage());
        }

        // Ni factura local ni llamada al PAC: no se timbró nada a medias.
        $this->assertDatabaseCount('invoices', 0);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/invoices') && $r->method() === 'POST');
    }

    public function test_se_niega_a_timbrar_si_el_descuento_se_come_los_conceptos(): void
    {
        // Conceptos facturables por $500, pero el cobro fue de $1,160 (el resto son
        // cargos que no viajan al CFDI). Un canje de $700 se come los conceptos: no se
        // timbra a ciegas, se avisa.
        $payment = $this->cobro([500], 700, 1160);

        try {
            $this->facturar($payment);
            $this->fail('Debió negarse: el CFDI quedaría en cero o en negativo.');
        } catch (BillingException $e) {
            $this->assertStringContainsString('conceptos facturables', $e->getMessage());
        }

        $this->assertDatabaseCount('invoices', 0);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/invoices') && $r->method() === 'POST');
    }

    public function test_un_cobro_sin_puntos_se_timbra_por_el_total_y_sin_descuento(): void
    {
        $payment = $this->cobro([1000]);

        $invoice = $this->facturar($payment);

        $this->assertSame(1000.0, (float) $invoice->subtotal);
        $this->assertSame(1160.0, (float) $invoice->total);

        foreach ($this->conceptosEnviados() as $it) {
            $this->assertArrayNotHasKey('discount', $it, 'Sin canje no hay nodo Descuento.');
        }
    }

    // ───────────────── la MISMA regla en la factura global ───────────────────
    //
    // La global consolida cobros de PÚBLICO EN GENERAL que no pidieron factura: la
    // población exacta del programa de puntos. Si la regla fiscal solo viviera en la
    // factura normal, el canje se declararía al SAT como dinero recibido por la vía
    // MÁS transitada de todas.

    public function test_la_factura_global_tambien_descuenta_los_puntos_de_cada_cobro(): void
    {
        $conPuntos = $this->cobro([1000], 232);  // canje $232 → base $200
        $sinPuntos = $this->cobro([500]);

        $invoice = app(InvoiceService::class)->createGlobal(
            [$conPuntos->id, $sinPuntos->id],
            \Carbon\Carbon::today(),
            $this->user,
            $this->emisor,
        );

        $items = $this->conceptosEnviados();
        $this->assertCount(2, $items);

        // El descuento cae SOLO sobre los conceptos del cobro que canjeó…
        $this->assertSame(200.0, round((float) $items[0]['discount'], 2));
        $this->assertArrayNotHasKey('discount', $items[1], 'El otro cobro no se descuenta.');

        // …y el total de la global es la suma de lo FACTURABLE: (1000 − 200) + 500.
        $this->assertSame(1300.0, (float) $invoice->subtotal);
        $this->assertSame(1508.0, (float) $invoice->total);
    }

    public function test_la_factura_global_se_niega_si_un_cobro_se_pago_integro_con_puntos(): void
    {
        $normal = $this->cobro([500]);
        $todoPuntos = $this->cobro([1000], 1160);

        try {
            app(InvoiceService::class)->createGlobal(
                [$normal->id, $todoPuntos->id],
                \Carbon\Carbon::today(),
                $this->user,
                $this->emisor,
            );
            $this->fail('Debió negarse a meter en la global un cobro sin importe facturable.');
        } catch (BillingException $e) {
            // El mensaje dice CUÁL quitar: un error que la caja no puede resolver es
            // tan malo como no avisar.
            $this->assertStringContainsString('#'.$todoPuntos->id, $e->getMessage());
            $this->assertStringContainsString('Quítalo de la selección', $e->getMessage());
        }

        $this->assertDatabaseCount('invoices', 0);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/invoices') && $r->method() === 'POST');
    }

    public function test_la_lista_de_candidatos_a_la_global_ofrece_el_importe_facturable(): void
    {
        $conPuntos = $this->cobro([1000], 232);   // facturable: 1,160 − 232 = 928
        $todoPuntos = $this->cobro([1000], 1160); // facturable: nada

        $data = $this->actingAs($this->user)
            ->getJson('/facturas/global/pendientes?date='.now()->toDateString())
            ->assertOk()
            ->json();

        $porId = collect($data['payments'])->keyBy('id');

        $this->assertSame(928.0, (float) $porId[$conPuntos->id]['total'], 'Se ofrece lo facturable, no la venta.');
        $this->assertSame(232.0, (float) $porId[$conPuntos->id]['points']);

        // El cobro íntegro con puntos ni siquiera se ofrece: no se puede seleccionar
        // algo que el candado del servidor va a rechazar.
        $this->assertArrayNotHasKey($todoPuntos->id, $porId->all());
        $this->assertSame(928.0, (float) $data['total']);
    }

    // ────────────────────────── la forma de pago SAT ─────────────────────────

    public function test_la_forma_de_pago_sat_es_la_del_dinero_real_aunque_los_puntos_sean_mayores(): void
    {
        // $960 en puntos contra $200 en efectivo: los puntos son el importe mayor.
        $payment = $this->cobro([1000], 960);

        $invoice = $this->facturar($payment);

        // 01 = Efectivo. Si los puntos compitieran, saldría 99 (Por definir), que le
        // diría al SAT que no se sabe cómo pagó el cliente cuando sí se sabe.
        $this->assertSame('01', $invoice->payment_form);
        $this->assertSame('01', $this->cuerpoEnviado()['payment_form'], 'Y así viaja al PAC.');
    }

    /**
     * SEGUNDA CAPA de la forma SAT: un cobro guardado ANTES del arreglo tiene «puntos»
     * como forma dominante. Al timbrar, el servicio relee el DESGLOSE y encuentra el
     * pago real — así los históricos también timbran bien.
     */
    public function test_un_cobro_historico_con_puntos_como_dominante_timbra_con_la_forma_real(): void
    {
        $payment = $this->cobro([1000], 960);
        // Como quedaban los cobros viejos: la dominante era el canje.
        $payment->forceFill(['payment_method' => PaymentMethod::PUNTOS->value])->save();

        $invoice = $this->facturar($payment->fresh(['categories.studyType', 'studies', 'tenders']));

        $this->assertSame('01', $invoice->payment_form, 'El desglose manda sobre payment_method.');
    }
}
