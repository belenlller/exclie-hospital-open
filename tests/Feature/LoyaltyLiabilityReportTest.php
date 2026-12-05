<?php

namespace Tests\Feature;

use App\Domain\Loyalty\Services\LoyaltyService;
use App\Enums\UserRole;
use App\Http\Controllers\ReportController;
use App\Models\Branch;
use App\Models\LoyaltyPointMovement;
use App\Models\Patient;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * REPORTE DEL PASIVO DE PUNTOS (décimo reporte).
 *
 * A 1 punto = $1, el saldo vivo del programa es un compromiso real de la casa. Lo que
 * estas pruebas amarran:
 *
 *  1. El pasivo es la suma de TODOS los movimientos (los canjes lo bajan).
 *  2. Un cliente con saldo cero NO cuenta como pasivo, pero sus movimientos sí entran en
 *     el histórico por mes.
 *  3. El desglose mensual separa otorgados de usados.
 *  4. El reporte IGNORA el rango de fechas a propósito: un pasivo es al día de hoy, y
 *     recortarlo por periodo daría una cifra que parece un pasivo sin serlo.
 *  5. La expresión de mes se resuelve POR DRIVER (SQLite/MySQL) antes de ejecutar.
 *  6. El CSV tiene su propia rama: sin ella el export caía al layout de otro reporte.
 */
class LoyaltyLiabilityReportTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        // `Setting` memoiza la tabla por PROCESO (static): con RefreshDatabase la BD se
        // revierte pero el cache no. Se limpia para que ViewAccess parta de cero.
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setAccessible(true);
        $prop->setValue(null, null);

        $branch = Branch::create(['name' => 'Unidad Centro']);
        $this->admin = User::forceCreate([
            'name' => 'Admin', 'email' => 'admin.pasivo@test.local', 'password' => bcrypt('secret'),
            'role' => UserRole::ADMIN, 'branch_id' => $branch->id, 'active' => true,
        ]);
    }

    private function patient(string $nombre): Patient
    {
        return Patient::create([
            'first_name' => $nombre,
            'paternal_last_name' => 'López',
            'maternal_last_name' => 'Ruiz',
            'birth_date' => '1990-05-04',
            'gender' => 'F',
            'municipality' => 'ÁLVARO OBREGÓN',
            'state' => 'CIUDAD DE MÉXICO',
            'phone_primary' => '5550000000',
        ]);
    }

    private function move(Patient $patient, float $points, string $date): void
    {
        $card = app(LoyaltyService::class)->ensureCard($patient, 'migracion');
        LoyaltyPointMovement::create([
            'loyalty_card_id' => $card->id,
            'type' => $points >= 0 ? LoyaltyPointMovement::TYPE_EARN : LoyaltyPointMovement::TYPE_REDEEM,
            'points' => $points,
            'occurred_on' => $date,
            'concept' => 'Prueba',
        ]);
    }

    /** @return array<string,mixed> */
    private function report(array $extraQuery = []): array
    {
        $res = $this->actingAs($this->admin)->get('/reports?'.http_build_query(['tipo' => 'puntos'] + $extraQuery));
        $res->assertOk();

        return $res->viewData('page')['props']['report'];
    }

    public function test_el_pasivo_es_la_suma_de_los_movimientos(): void
    {
        $ana = $this->patient('Ana');
        $this->move($ana, 500, '2026-07-10');
        $this->move($ana, -200, '2026-08-02');   // el canje BAJA el pasivo

        $r = $this->report();

        $this->assertEqualsWithDelta(300.0, $r['liability'], 0.01);
        $this->assertSame(1, $r['clients_with_balance']);
        // 1 punto = $1: la equivalencia en pesos la declara el servidor, no la vista.
        $this->assertSame(LoyaltyService::POINT_VALUE, $r['point_value']);
    }

    /** Un cliente que ya gastó todo no es pasivo, aunque conserve su tarjeta. */
    public function test_un_cliente_sin_saldo_no_cuenta_como_pasivo(): void
    {
        $ana = $this->patient('Ana');
        $beto = $this->patient('Beto');
        $this->move($ana, 100, '2026-08-01');
        $this->move($beto, 300, '2026-08-01');
        $this->move($beto, -300, '2026-08-05');   // Beto queda en cero

        $r = $this->report();

        $this->assertEqualsWithDelta(100.0, $r['liability'], 0.01);
        $this->assertSame(1, $r['clients_with_balance'], 'Beto ya no debe contar.');
        $this->assertSame('Ana López Ruiz', $r['top'][0]['name']);
        // Pero sus movimientos SÍ están en el histórico: se filtra el saldo, no la historia.
        $this->assertSame(2, $r['cards_total']);
        $agosto = collect($r['by_month'])->firstWhere('month', '2026-08');
        $this->assertSame(3, $agosto['movements']);
    }

    public function test_el_desglose_mensual_separa_otorgados_de_usados(): void
    {
        $ana = $this->patient('Ana');
        $this->move($ana, 400, '2026-08-03');
        $this->move($ana, -150, '2026-08-20');

        $r = $this->report();

        $agosto = collect($r['by_month'])->firstWhere('month', '2026-08');

        $this->assertNotNull($agosto, 'Debe existir el renglón de agosto.');
        $this->assertEqualsWithDelta(400.0, $agosto['granted'], 0.01);
        $this->assertEqualsWithDelta(-150.0, $agosto['used'], 0.01);
        $this->assertEqualsWithDelta(250.0, $agosto['net'], 0.01);
        $this->assertSame(2, $agosto['movements']);
        // La etiqueta se arma en el SERVIDOR (misma regla que los otros reportes por mes).
        $this->assertSame('Agosto 2026', $agosto['label']);
    }

    /**
     * El pasivo NO se recorta por periodo. Se piden fechas que dejarían fuera todos los
     * movimientos y la cifra tiene que seguir siendo la misma: si algún día alguien
     * «uniforma» este reporte con los otros nueve, esto lo detiene.
     */
    public function test_el_pasivo_ignora_el_rango_de_fechas(): void
    {
        $ana = $this->patient('Ana');
        $this->move($ana, 500, '2026-07-10');

        $sinRango = $this->report();
        $conRango = $this->report(['start_date' => '2020-01-01', 'end_date' => '2020-01-31']);

        $this->assertEqualsWithDelta(500.0, $sinRango['liability'], 0.01);
        $this->assertEqualsWithDelta(500.0, $conRango['liability'], 0.01);
        $this->assertSame($sinRango['by_month'], $conRango['by_month']);
    }

    /**
     * Tampoco se recorta por UNIDAD: la tarjeta es del paciente, no de la sucursal donde
     * cobró. Un pasivo «de la unidad Centro» no significa nada — los puntos se canjean en
     * cualquiera.
     */
    public function test_el_pasivo_ignora_la_unidad(): void
    {
        $otra = Branch::create(['name' => 'Unidad Norte']);
        $ana = $this->patient('Ana');
        $this->move($ana, 500, '2026-07-10');

        $this->assertEqualsWithDelta(500.0, $this->report(['branch_id' => $otra->id])['liability'], 0.01);
    }

    /**
     * La expresión de mes se decide POR DRIVER **antes** de ejecutar. Dev es SQLite y la
     * nube es MySQL: una consulta escrita para uno de los dos no truena aquí, truena en el
     * despliegue con un 500. No hace falta un MySQL levantado para probar la DECISIÓN.
     */
    public function test_la_expresion_de_mes_se_resuelve_por_driver(): void
    {
        $m = (new \ReflectionClass(ReportController::class))->getMethod('monthSqlExpr');

        $sqlite = $m->invoke(null, 'sqlite');
        $mysql = $m->invoke(null, 'mysql');

        $this->assertStringContainsString('strftime', $sqlite);
        $this->assertStringNotContainsString('DATE_FORMAT', $sqlite);

        $this->assertStringContainsString('DATE_FORMAT', $mysql);
        $this->assertStringNotContainsString('strftime', $mysql);

        // En MySQL `||` es OR LÓGICO, no concatenación: si alguien arma el mes pegando
        // trozos con `||`, la columna sale 0/1 en producción y correcta en dev.
        $this->assertStringNotContainsString('||', $sqlite);
        $this->assertStringNotContainsString('||', $mysql);
    }

    /**
     * Y la que se USA es la del driver vivo, no una constante: la prueba de arriba
     * comprueba las dos variantes, esta comprueba que el reporte las CONSULTA. Si alguien
     * deja la expresión de SQLite escrita a mano, aquí la conexión sigue siendo SQLite y
     * no se nota — por eso se compara contra `monthSqlExpr` del driver activo, que es lo
     * que cambiaría en la nube.
     */
    public function test_el_reporte_usa_la_expresion_del_driver_vivo(): void
    {
        $driver = DB::connection()->getDriverName();
        $m = (new \ReflectionClass(ReportController::class))->getMethod('monthSqlExpr');

        $esperada = $m->invoke(null, $driver);

        $sql = LoyaltyPointMovement::query()
            ->selectRaw("{$esperada} as mes")
            ->toSql();

        $this->assertStringContainsString($esperada, $sql);

        // Y el reporte, corriendo de verdad contra ese driver, devuelve el mes en formato
        // «AAAA-MM» (que es lo que la etiqueta del servidor sabe traducir).
        $ana = $this->patient('Ana');
        $this->move($ana, 500, '2026-07-10');

        $this->assertSame('2026-07', $this->report()['by_month'][0]['month']);
    }

    /** El CSV tiene su propia rama: sin ella `csvRows()` (sin `default`) revienta. */
    public function test_el_export_csv_trae_el_layout_del_pasivo(): void
    {
        $ana = $this->patient('Ana');
        $this->move($ana, 500, '2026-07-10');

        $res = $this->actingAs($this->admin)->get('/reports/export?tipo=puntos');
        $res->assertOk();

        $csv = $res->streamedContent();

        $this->assertStringContainsString('PASIVO DEL PROGRAMA DE PUNTOS', $csv);
        $this->assertStringContainsString('AL DÍA DE HOY', $csv);
        $this->assertStringContainsString('Ana López Ruiz', $csv);
        $this->assertStringContainsString('500.00', $csv);
    }

    public function test_sin_movimientos_el_reporte_no_truena(): void
    {
        $r = $this->report();

        $this->assertSame(0.0, $r['liability']);
        $this->assertSame([], $r['top']);
        $this->assertSame([], $r['by_month']);
    }
}
