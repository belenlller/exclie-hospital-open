<?php

namespace Tests\Feature;

use App\Domain\Loyalty\Services\LoyaltyAdminService;
use App\Domain\Loyalty\Services\LoyaltyService;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\LoyaltyPointMovement;
use App\Models\LoyaltyReason;
use App\Models\LoyaltyRule;
use App\Models\Patient;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * P2 · ADMINISTRACIÓN del programa de puntos: lo que crea o destruye PASIVO.
 *
 * Aquí casi nada prueba que algo funcione — prueba que se NIEGUE: el ajuste fuera de
 * tope, el motivo con el signo equivocado, el saldo negativo, el doble reverso, la
 * caducidad con el interruptor apagado. Y que deshacer sea SIEMPRE por contrapartida:
 * el saldo es `SUM(points)` sin filtros, y un DELETE o una bandera «anulado» lo harían
 * mentir en todos los cálculos a la vez.
 *
 * El tope se lee de `loyalty_rules`: la prueba CAMBIA el dato en BD y el MISMO ajuste
 * pasa. Si algún día vuelve a ser una constante de PHP, este caso truena — que es
 * exactamente para lo que está.
 */
class LoyaltyAdminTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Patient $paciente;

    private Branch $branch;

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
        $this->admin = $this->user(UserRole::ADMIN);
        $this->actingAs($this->admin);

        $this->paciente = $this->patient('Ana');
    }

    // ---------------------------------------------------------------- helpers

    private function user(UserRole $role): User
    {
        // Directo con forceCreate: `users` no tiene `email_verified_at`.
        return User::forceCreate([
            'name' => 'Usuario '.(++self::$seq),
            'email' => 'user'.self::$seq.'@his.test',
            'password' => bcrypt('secret'),
            'role' => $role,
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

    private function svc(): LoyaltyAdminService
    {
        return app(LoyaltyAdminService::class);
    }

    private function loyalty(): LoyaltyService
    {
        return app(LoyaltyService::class);
    }

    private function tarjetaConSaldo(float $puntos = 100, ?Patient $patient = null)
    {
        $card = $this->loyalty()->ensureCard($patient ?? $this->paciente, 'prueba');
        if ($puntos > 0) {
            $this->loyalty()->accrue($card, $puntos, 'Saldo inicial de prueba');
        }

        return $card->fresh();
    }

    /** Los motivos los siembra la migración: se buscan por nombre, no por id. */
    private function motivo(string $nombre): LoyaltyReason
    {
        return LoyaltyReason::where('name', $nombre)->firstOrFail();
    }

    // ───────────────────────────── ajuste manual ─────────────────────────────

    public function test_mas_diez_y_menos_diez_dejan_el_saldo_igual_con_dos_movimientos(): void
    {
        $card = $this->tarjetaConSaldo(100);
        $correccion = $this->motivo('Corrección de captura'); // signo 0: ambos sentidos

        $this->svc()->adjust($card, 10, $correccion->id);
        $this->svc()->adjust($card, -10, $correccion->id);

        $this->assertSame(100.0, $this->loyalty()->balanceFor($this->paciente));
        $this->assertSame(
            2,
            LoyaltyPointMovement::where('type', LoyaltyPointMovement::TYPE_ADJUST)->count(),
            'Los dos ajustes existen: nada se compensa borrando.',
        );

        // El rastro guarda el saldo ANTES → DESPUÉS de cada uno: sin ese par, auditar un
        // ajuste obliga a recalcular toda la historia de la tarjeta.
        $log = AuditLog::where('action', 'LOYALTY_ADJUSTED')->orderBy('id')->first();
        $this->assertStringContainsString('100.00 → 110.00', $log->description);
        $this->assertSame($this->admin->id, (int) $log->user_id, 'El ajuste queda con nombre y apellido.');

        // Y el motivo viaja EN el movimiento: un ajuste sin motivo no tiene historia.
        $movimiento = LoyaltyPointMovement::where('type', LoyaltyPointMovement::TYPE_ADJUST)->first();
        $this->assertSame($correccion->id, (int) $movimiento->reason_id);
        $this->assertSame('admin', $movimiento->origin);
        $this->assertSame($this->admin->id, (int) $movimiento->authorized_by);
    }

    public function test_el_tope_viene_de_la_base_de_datos_no_de_una_constante(): void
    {
        $card = $this->tarjetaConSaldo();

        // 600 > tope de 500 sembrado por la migración.
        try {
            $this->svc()->adjust($card, 600, $this->motivo('Bonificación / promoción')->id);
            $this->fail('Debió rechazar por el tope.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('supera el tope', $e->getMessage());
        }

        // Se SUBE el tope EN BD —sin tocar una línea de código ni desplegar— y el MISMO
        // ajuste pasa: la regla es dato. Si el tope estuviera quemado, esto reventaría.
        LoyaltyRule::where('key', LoyaltyRule::AJUSTE_TOPE)->update(['value' => '1000']);
        $this->svc()->adjust($card, 600, $this->motivo('Bonificación / promoción')->id);

        $this->assertSame(700.0, $this->loyalty()->balanceFor($this->paciente));
    }

    public function test_el_signo_del_motivo_manda(): void
    {
        $card = $this->tarjetaConSaldo(100);

        // «Bonificación» (signo 1) solo abona.
        try {
            $this->svc()->adjust($card, -50, $this->motivo('Bonificación / promoción')->id);
            $this->fail('Debió rechazar: ese motivo solo abona.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('ABONAR', $e->getMessage());
        }

        // «Cargo por error del sistema» (signo −1) solo carga.
        try {
            $this->svc()->adjust($card, 50, $this->motivo('Cargo por error del sistema')->id);
            $this->fail('Debió rechazar: ese motivo solo carga.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('DESCONTAR', $e->getMessage());
        }

        $this->assertSame(100.0, $this->loyalty()->balanceFor($this->paciente), 'Ninguno de los dos entró.');
        $this->assertSame(0, LoyaltyPointMovement::where('type', LoyaltyPointMovement::TYPE_ADJUST)->count());
    }

    public function test_un_ajuste_no_puede_dejar_el_saldo_negativo(): void
    {
        $card = $this->tarjetaConSaldo(30);

        try {
            $this->svc()->adjust($card, -50, $this->motivo('Corrección de captura')->id);
            $this->fail('Debió rechazar por saldo negativo.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('saldo negativo', $e->getMessage());
        }

        // Todo o nada: ni movimiento ni rastro de un ajuste que no ocurrió.
        $this->assertSame(30.0, $this->loyalty()->balanceFor($this->paciente));
        $this->assertSame(0, LoyaltyPointMovement::where('type', LoyaltyPointMovement::TYPE_ADJUST)->count());
        $this->assertSame(0, AuditLog::where('action', 'LOYALTY_ADJUSTED')->count());
    }

    public function test_un_ajuste_de_cero_no_es_un_ajuste(): void
    {
        $card = $this->tarjetaConSaldo(30);

        $this->expectExceptionMessage('no pueden ser 0');
        $this->svc()->adjust($card, 0, $this->motivo('Corrección de captura')->id);
    }

    public function test_un_motivo_inactivo_no_sirve_para_ajustar(): void
    {
        $card = $this->tarjetaConSaldo(100);
        $motivo = $this->motivo('Corrección de captura');
        $motivo->update(['active' => false]);

        try {
            $this->svc()->adjust($card, 10, $motivo->id);
            $this->fail('Debió rechazar: el motivo está inactivo.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('válido y activo', $e->getMessage());
        }

        $this->assertSame(100.0, $this->loyalty()->balanceFor($this->paciente));
    }

    // ─────────────────────────── baja y reposición ───────────────────────────

    public function test_la_baja_corta_acumulacion_y_canje_pero_conserva_el_saldo(): void
    {
        $card = $this->tarjetaConSaldo(80);

        $this->svc()->deactivate($card, 'Tarjeta extraviada');
        $card = $card->fresh();

        $this->assertFalse($card->active);
        $this->assertSame('Tarjeta extraviada', $card->deactivation_reason);
        $this->assertSame($this->admin->id, (int) $card->deactivated_by);
        $this->assertNotNull($card->deactivated_at);
        $this->assertSame(80.0, $this->loyalty()->balanceFor($this->paciente), 'El saldo NO se toca.');

        // La baja SÍ apaga: ni acumula…
        $this->assertNull($this->loyalty()->accrue($card, 10, 'No debe entrar'));
        $this->assertSame(80.0, $this->loyalty()->balanceFor($this->paciente));

        // …ni canjea. En el legacy la bandera existía y nadie la miraba al cobrar.
        $this->expectException(\RuntimeException::class);
        $this->loyalty()->redeem($card, 10, 'No debe salir');
    }

    public function test_una_tarjeta_ya_dada_de_baja_no_se_da_de_baja_dos_veces(): void
    {
        $card = $this->tarjetaConSaldo(10);
        $this->svc()->deactivate($card, 'Primera baja');

        $this->expectExceptionMessage('ya está dada de baja');
        $this->svc()->deactivate($card->fresh(), 'Segunda baja');
    }

    public function test_reactivar_limpia_los_campos_de_la_baja(): void
    {
        $card = $this->tarjetaConSaldo();
        $this->svc()->deactivate($card, 'Prueba');

        $card = $this->svc()->reactivate($card->fresh());

        $this->assertTrue($card->active);
        $this->assertNull($card->deactivated_at);
        $this->assertNull($card->deactivation_reason);
        $this->assertNull($card->deactivated_by);

        // Y vuelve a servir: acumula otra vez.
        $this->assertNotNull($this->loyalty()->accrue($card, 5, 'Después de reactivar'));
    }

    public function test_la_reposicion_no_toca_la_tarjeta_solo_deja_bitacora(): void
    {
        $card = $this->tarjetaConSaldo(50);
        $movimientosAntes = LoyaltyPointMovement::count();

        $this->svc()->registerReplacement($card, 'Se dañó el plástico');

        // El monedero es el MISMO: lo que se repuso fue el pedazo de plástico.
        $this->assertSame(50.0, $this->loyalty()->balanceFor($this->paciente));
        $this->assertSame($movimientosAntes, LoyaltyPointMovement::count());
        $this->assertTrue($card->fresh()->active);
        $this->assertSame(0, (int) $card->fresh()->print_count, 'Reponer no es imprimir.');
        $this->assertDatabaseHas('loyalty_card_prints', [
            'loyalty_card_id' => $card->id,
            'kind' => 'reposicion',
            'reason' => 'Se dañó el plástico',
        ]);
        $this->assertSame(1, AuditLog::where('action', 'LOYALTY_CARD_REPLACED')->count());
    }

    public function test_imprimir_incrementa_un_contador_no_un_booleano(): void
    {
        $card = $this->tarjetaConSaldo();

        $this->svc()->registerPrint($card);
        $this->svc()->registerPrint($card->fresh());
        $this->svc()->registerPrint($card->fresh());

        // Con un booleano la tercera reimpresión sería indistinguible de la primera.
        $this->assertSame(3, (int) $card->fresh()->print_count);
        $this->assertSame(3, $card->prints()->count());
        $this->assertNotNull($card->fresh()->printed_at);
    }

    // ───────────────────── reverso por contrapartida ─────────────────────────

    public function test_reversar_un_canje_devuelve_los_puntos_sin_borrar_nada(): void
    {
        $card = $this->tarjetaConSaldo(100);
        $canje = $this->loyalty()->redeem($card, 40, 'Canje equivocado');

        $this->assertSame(60.0, $this->loyalty()->balanceFor($this->paciente));

        $reverso = $this->svc()->reverse($canje, 'Se cobró de más por error');

        $this->assertSame(100.0, $this->loyalty()->balanceFor($this->paciente));
        $this->assertSame(40.0, (float) $reverso->points, 'La contrapartida es el inverso exacto.');

        // El canje original SIGUE ahí; el reverso apunta a él.
        $this->assertDatabaseHas('loyalty_point_movements', ['id' => $canje->id]);
        $this->assertDatabaseHas('loyalty_point_movements', [
            'type' => LoyaltyPointMovement::TYPE_REVERSAL,
            'reverses_movement_id' => $canje->id,
        ]);

        // Y el saldo sigue siendo SUM sin filtros: 3 movimientos, ninguno oculto ni
        // marcado «anulado» —una bandera así obligaría a filtrarla en TODOS lados—.
        $this->assertSame(3, $card->movements()->count());
        $this->assertSame(1, AuditLog::where('action', 'LOYALTY_REVERSED')->count());
    }

    public function test_un_movimiento_no_se_reversa_dos_veces(): void
    {
        $card = $this->tarjetaConSaldo(100);
        $canje = $this->loyalty()->redeem($card, 40, 'Canje');
        $this->svc()->reverse($canje, 'Primera vez');

        try {
            $this->svc()->reverse($canje, 'Segunda vez');
            $this->fail('Debió rechazar el segundo reverso.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('ya fue reversado', $e->getMessage());
        }

        // Si pasara, el paciente se quedaría con 40 pts regalados.
        $this->assertSame(100.0, $this->loyalty()->balanceFor($this->paciente));
        $this->assertSame(3, $card->movements()->count());
    }

    public function test_un_reverso_no_se_reversa(): void
    {
        $card = $this->tarjetaConSaldo(100);
        $canje = $this->loyalty()->redeem($card, 40, 'Canje');
        $reverso = $this->svc()->reverse($canje, 'Primera vez');

        $this->expectExceptionMessage('no se reversa un reverso');
        $this->svc()->reverse($reverso, 'Y otra vuelta');
    }

    public function test_un_reverso_no_puede_dejar_el_saldo_negativo(): void
    {
        $card = $this->tarjetaConSaldo(0);
        $abono = $this->loyalty()->accrue($card, 50, 'Acumulación por cobro');
        // El paciente ya gastó esos puntos.
        $this->loyalty()->redeem($card->fresh(), 50, 'Canje posterior');

        $this->expectExceptionMessage('saldo negativo');
        $this->svc()->reverse($abono, 'Se quiere deshacer la acumulación');
    }

    // ─────────────────── caducidad: construida y APAGADA ─────────────────────

    public function test_simular_caducidad_no_escribe_ni_un_movimiento(): void
    {
        $this->tarjetaConSaldo(100);
        // Envejecer el movimiento para que la tarjeta sea candidata.
        LoyaltyPointMovement::query()->update(['occurred_on' => Carbon::today()->subMonths(20)]);

        $antes = LoyaltyPointMovement::count();
        $sim = $this->svc()->simulateExpiry(Carbon::today(), 12);

        $this->assertSame(1, $sim['patients']);
        $this->assertSame(100.0, $sim['points']);
        $this->assertSame(100.0, $sim['pasivo']);
        $this->assertSame($antes, LoyaltyPointMovement::count(), 'Simular no toca un solo saldo.');
        $this->assertSame(100.0, $this->loyalty()->balanceFor($this->paciente));
        $this->assertDatabaseHas('loyalty_expiry_runs', ['id' => $sim['run_id'], 'status' => 'previo']);

        // La muestra sale FORMATEADA DEL SERVIDOR (la pantalla no interpreta fechas).
        $this->assertSame(
            Carbon::today()->subMonths(20)->toDateString(),
            $sim['sample'][0]['ultimo'],
        );
        $this->assertSame($this->paciente->id, $sim['sample'][0]['expediente']);
    }

    public function test_aplicar_con_el_interruptor_apagado_se_niega_aunque_todo_lo_demas_este_bien(): void
    {
        $this->tarjetaConSaldo(100);
        LoyaltyPointMovement::query()->update(['occurred_on' => Carbon::today()->subMonths(20)]);
        $sim = $this->svc()->simulateExpiry(Carbon::today(), 12);

        // La regla sembrada es caducidad_activa = 0: NADA caduca solo. Ni con la
        // simulación fresca, ni con la palabra tecleada bien, ni con tope de sobra.
        $this->assertSame('0', $this->svc()->rule(LoyaltyRule::CADUCIDAD_ACTIVA));

        try {
            $this->svc()->applyExpiry($sim['run_id'], 'CADUCAR');
            $this->fail('Debió negarse: la caducidad está apagada.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('APAGADA', $e->getMessage());
        }

        $this->assertSame(100.0, $this->loyalty()->balanceFor($this->paciente));
        $this->assertSame(0, LoyaltyPointMovement::where('type', LoyaltyPointMovement::TYPE_EXPIRY)->count());
        $this->assertDatabaseHas('loyalty_expiry_runs', ['id' => $sim['run_id'], 'status' => 'previo']);
    }

    public function test_con_el_interruptor_encendido_exige_teclear_caducar_y_aplica_por_lote(): void
    {
        $this->tarjetaConSaldo(100);
        LoyaltyPointMovement::query()->update(['occurred_on' => Carbon::today()->subMonths(20)]);
        LoyaltyRule::where('key', LoyaltyRule::CADUCIDAD_ACTIVA)->update(['value' => '1']);
        LoyaltyRule::where('key', LoyaltyRule::CADUCIDAD_TOPE_PCT)->update(['value' => '100']);

        $sim = $this->svc()->simulateExpiry(Carbon::today(), 12);

        // Sin la palabra EXACTA, nada: «caducar» en minúsculas no cuenta.
        try {
            $this->svc()->applyExpiry($sim['run_id'], 'caducar');
            $this->fail('Debió exigir CADUCAR en mayúsculas.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('CADUCAR', $e->getMessage());
        }
        $this->assertSame(100.0, $this->loyalty()->balanceFor($this->paciente));

        $resultado = $this->svc()->applyExpiry($sim['run_id'], 'CADUCAR');

        $this->assertSame(1, $resultado['patients']);
        $this->assertSame(0.0, $this->loyalty()->balanceFor($this->paciente), 'El saldo inactivo caducó.');
        $this->assertDatabaseHas('loyalty_expiry_runs', [
            'id' => $sim['run_id'],
            'status' => 'aplicada',
            'batch' => $resultado['batch'],
        ]);
        // Por LOTE: es lo que hace la corrida reversible de un solo golpe.
        $this->assertSame(
            1,
            LoyaltyPointMovement::where('batch', $resultado['batch'])
                ->where('type', LoyaltyPointMovement::TYPE_EXPIRY)->count(),
        );

        // REVERTIR restaura por contrapartidas, sin borrar la corrida ni los movimientos.
        $this->assertSame(1, $this->svc()->revertExpiry($resultado['batch']));
        $this->assertSame(100.0, $this->loyalty()->balanceFor($this->paciente));
        $this->assertDatabaseHas('loyalty_expiry_runs', ['batch' => $resultado['batch'], 'status' => 'revertida']);

        // Y correrlo dos veces no duplica: lo ya revertido se salta.
        $this->assertSame(0, $this->svc()->revertExpiry($resultado['batch']));
        $this->assertSame(100.0, $this->loyalty()->balanceFor($this->paciente));
    }

    public function test_aplicar_se_niega_si_los_datos_cambiaron_desde_la_simulacion(): void
    {
        $card = $this->tarjetaConSaldo(100);
        LoyaltyPointMovement::query()->update(['occurred_on' => Carbon::today()->subMonths(20)]);
        LoyaltyRule::where('key', LoyaltyRule::CADUCIDAD_ACTIVA)->update(['value' => '1']);

        $sim = $this->svc()->simulateExpiry(Carbon::today(), 12);

        // Entre simular y aplicar el paciente acumuló: el mundo cambió, y la corrida
        // caducaría un importe que ya no es el que alguien autorizó.
        $this->loyalty()->accrue($card->fresh(), 25, 'Cobro nuevo');

        try {
            $this->svc()->applyExpiry($sim['run_id'], 'CADUCAR');
            $this->fail('Debió negarse: los datos cambiaron.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Vuelve a simular', $e->getMessage());
        }

        $this->assertSame(125.0, $this->loyalty()->balanceFor($this->paciente));
        $this->assertSame(0, LoyaltyPointMovement::where('type', LoyaltyPointMovement::TYPE_EXPIRY)->count());
    }

    public function test_aplicar_se_niega_si_la_corrida_supera_el_tope_del_pasivo(): void
    {
        // Un inactivo con 100 pts y un activo con 100: la corrida se llevaría el 50%.
        $this->tarjetaConSaldo(100);
        LoyaltyPointMovement::query()->update(['occurred_on' => Carbon::today()->subMonths(20)]);

        $otro = $this->patient('Luis');
        $this->loyalty()->accrue($this->loyalty()->ensureCard($otro, 'prueba'), 100, 'Saldo activo');

        LoyaltyRule::where('key', LoyaltyRule::CADUCIDAD_ACTIVA)->update(['value' => '1']);
        LoyaltyRule::where('key', LoyaltyRule::CADUCIDAD_TOPE_PCT)->update(['value' => '25']);

        $sim = $this->svc()->simulateExpiry(Carbon::today(), 12);

        $this->expectExceptionMessage('tope es 25%');
        $this->svc()->applyExpiry($sim['run_id'], 'CADUCAR');
    }

    public function test_aplicar_sin_simulacion_previa_no_procede(): void
    {
        LoyaltyRule::where('key', LoyaltyRule::CADUCIDAD_ACTIVA)->update(['value' => '1']);

        $this->expectExceptionMessage('Simula primero');
        $this->svc()->applyExpiry(9999, 'CADUCAR');
    }

    // ──────────────────────── la pantalla y su puerta ────────────────────────

    public function test_la_pantalla_de_administracion_abre_para_admin_con_su_entrada_de_menu(): void
    {
        $this->tarjetaConSaldo(100);

        $response = $this->actingAs($this->admin)->get('/tarjetas-admin');
        $response->assertOk();

        $props = $response->viewData('page')['props'];
        $this->assertFalse($props['expiryEnabled'], 'La caducidad nace apagada.');
        $this->assertStringContainsString('500', $props['notice'], 'El aviso trae el tope leído de BD.');
        $this->assertNotEmpty($props['cards']['data']);
        $this->assertSame(100.0, (float) $props['pasivoTotal']);
        $this->assertNotEmpty($props['reasons'], 'Los motivos del catálogo llegan a la pantalla.');

        // La entrada de menú entra CON la pantalla, no después.
        $this->assertTrue($props['auth']['views']['menu.tarjetas']);
        $this->assertContains('menu.tarjetas', array_column(\App\Support\ViewRegistry::all(), 'key'));
    }

    public function test_recepcion_no_entra_a_la_administracion_de_tarjetas(): void
    {
        $recepcion = $this->user(UserRole::RECEPCION);

        // Cobra con puntos todos los días, pero ajustar el PASIVO no es tarea de caja.
        $this->actingAs($recepcion)->get('/tarjetas-admin')->assertForbidden();

        $card = $this->tarjetaConSaldo(100);
        $this->actingAs($recepcion)->post("/tarjetas-admin/{$card->id}/ajuste", [
            'points' => 10,
            'reason_id' => $this->motivo('Corrección de captura')->id,
        ])->assertForbidden();

        $this->actingAs($recepcion)->post("/tarjetas-admin/{$card->id}/baja", [
            'reason' => 'Porque sí',
        ])->assertForbidden();

        $this->assertSame(100.0, $this->loyalty()->balanceFor($this->paciente));
        $this->assertTrue($card->fresh()->active);
    }

    public function test_el_error_del_ajuste_vuelve_a_la_pantalla_como_aviso_no_como_pantalla_rota(): void
    {
        $card = $this->tarjetaConSaldo(10);

        // El servicio lanza; el controlador lo convierte en un error de formulario.
        $this->actingAs($this->admin)->post("/tarjetas-admin/{$card->id}/ajuste", [
            'points' => -50,
            'reason_id' => $this->motivo('Corrección de captura')->id,
        ])->assertSessionHasErrors('adjust');

        $this->assertSame(10.0, $this->loyalty()->balanceFor($this->paciente));
    }

    public function test_el_estado_de_cuenta_marca_lo_ya_reversado_para_no_reversarlo_otra_vez(): void
    {
        $card = $this->tarjetaConSaldo(100);
        $canje = $this->loyalty()->redeem($card, 40, 'Canje');
        $this->svc()->reverse($canje, 'Error de caja');

        $data = $this->actingAs($this->admin)
            ->getJson("/tarjetas-admin/{$card->id}/movimientos")
            ->assertOk()
            ->json();

        $this->assertSame(100.0, (float) $data['balance']);
        $porId = collect($data['movements'])->keyBy('id');
        $this->assertTrue($porId[$canje->id]['already_reversed'], 'La pantalla no debe ofrecer reversarlo de nuevo.');
        $this->assertFalse($porId[$canje->id]['is_reversal']);
    }
}
