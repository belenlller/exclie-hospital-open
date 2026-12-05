<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AnesthesiaRecord;
use App\Models\AuditLog;
use App\Models\DocumentSeal;
use App\Models\Patient;
use App\Models\RecoveryRecord;
use App\Models\Setting;
use App\Models\Study;
use App\Models\User;
use App\Services\DocumentSealService;
use App\Support\AnesthesiaChart;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * F3b (2026-10-16) — Anestesia y recuperación según los formatos de la clínica (NOM-006):
 * valoración pre-anestésica (p.10), hoja trans-operatoria con gráfica de 5 min (p.19) y
 * recuperación con Aldrete por intervalos, EVA, notas firmadas y egreso (p.15-16).
 */
class AnesthesiaRecoveryCaptureTest extends TestCase
{
    use RefreshDatabase;

    private static int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        // Setting memoiza por proceso; con RefreshDatabase el cache quedaría pegado.
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setValue(null, null);
    }

    private function admin(): User
    {
        return User::forceCreate([
            'name' => 'Dra. Anestesia', 'email' => 'f3b'.(++self::$seq).'@test.local',
            'password' => bcrypt('secret'), 'role' => UserRole::ADMIN, 'active' => true,
        ]);
    }

    private function study(): Study
    {
        $branchId = DB::table('branches')->insertGetId(['name' => 'Unidad', 'created_at' => now(), 'updated_at' => now()]);
        $payerId = DB::table('payers')->insertGetId(['name' => 'Particular', 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $patient = Patient::forceCreate([
            'first_name' => 'Ana', 'paternal_last_name' => 'Pérez', 'gender' => 'Femenino', 'birth_date' => '1985-02-26',
            'municipality' => 'Chihuahua', 'phone_primary' => '6141234567',
        ]);

        return Study::forceCreate([
            'patient_id' => $patient->id, 'branch_id' => $branchId, 'payer_id' => $payerId,
            'study_date' => now(), 'status' => 1,
        ]);
    }

    private function fullAnesthesiaPayload(): array
    {
        return [
            'asa' => 'II', 'mallampati' => 'I',
            'pre_eval' => [
                'date' => '2026-10-16', 'time' => '07:10', 'last_meal' => '2026-10-15 22:00',
                'history' => ['tabaquismo' => ['on' => 'si', 'detail' => '5 cig/día'], 'asma' => ['on' => 'no']],
                'exam' => ['peso' => '62', 'talla' => '165', 'ta' => '120/80'],
                'findings' => ['orofaringe' => 'Sin alteraciones'],
                'labs' => ['hb' => '13.2'],
                'difficult_airway' => 'no', 'patil_cm' => '6.5', 'asa_emergency' => 'no', 'goldman' => 'I',
                'raq' => 'Bajo', 'plan' => 'Anestesia general balanceada con TOT.',
                'campo_inventado' => 'se descarta',
            ],
            'trans_setup' => [
                'monitoring' => ['ekg_leads' => '5', 'capnografia' => 'si', 'bis' => 'no'],
                'position' => 'Decúbito supino', 'arms' => 'abducidos',
                'general' => ['induction' => 'iv', 'tot_caliber' => '7.0', 'tot_route' => 'oral', 'cormack' => 'I', 'attempts' => 1, 'globo' => 'si'],
                'regional' => ['neuraxial' => 'epidural', 'space' => 'L2-L3'],
            ],
            'vitals' => [
                ['t' => '08:05', 'ta_sys' => 118, 'ta_dia' => 72, 'pulso' => 76, 'spo2' => 99, 'etco2' => 34, 'temp' => 36.4, 'vt' => 450, 'mode' => 'VC'],
                ['t' => '08:00', 'ta_sys' => 125, 'ta_dia' => 80, 'pulso' => 82, 'fr' => 14, 'spo2' => 98],
            ],
            'agents' => [
                ['t' => '08:01', 'kind' => 'farmaco', 'name' => 'Propofol', 'dose' => '120 mg', 'route' => 'IV'],
                ['t' => '08:02', 'kind' => 'solucion', 'name' => 'Hartmann', 'dose' => '1000 ml'],
            ],
            'balance' => ['cristaloides' => 1000, 'coloides' => 0],
            'fluids_ml' => 1000, 'blood_loss_ml' => 150, 'urine_ml' => 300,
        ];
    }

    // --- Anestesia: pre / trans -----------------------------------------------------

    public function test_guarda_la_valoracion_y_la_hoja_trans_operatoria_estructuradas(): void
    {
        $study = $this->study();
        $this->actingAs($this->admin())->put("/studies/{$study->id}/anesthesia", $this->fullAnesthesiaPayload())
            ->assertSessionHasNoErrors();

        $r = AnesthesiaRecord::where('study_id', $study->id)->first();
        $this->assertSame('si', $r->pre_eval['history']['tabaquismo']['on']);
        $this->assertSame(6.5, $r->pre_eval['patil_cm']);
        $this->assertArrayNotHasKey('campo_inventado', $r->pre_eval, 'Las llaves desconocidas no entran al JSON.');
        $this->assertSame('5', $r->trans_setup['monitoring']['ekg_leads']);
        // La serie se guarda ordenada por hora.
        $this->assertSame(['08:00', '08:05'], array_column($r->vitals, 't'));
        $this->assertCount(2, $r->agents);
        $this->assertSame(1000, $r->balance['cristaloides']);
    }

    public function test_un_valor_fuera_de_rango_se_rechaza_en_su_campo(): void
    {
        $study = $this->study();
        $this->actingAs($this->admin())->put("/studies/{$study->id}/anesthesia", [
            'vitals' => [['t' => '08:00', 'spo2' => 140]],
        ])->assertSessionHasErrors('vitals.0.spo2');

        $this->actingAs($this->admin())->put("/studies/{$study->id}/anesthesia", [
            'vitals' => [['pulso' => 80]],
        ])->assertSessionHasErrors('vitals.0.t');
    }

    public function test_un_cliente_que_no_manda_las_secciones_no_borra_lo_capturado(): void
    {
        $study = $this->study();
        $admin = $this->admin();
        $this->actingAs($admin)->put("/studies/{$study->id}/anesthesia", $this->fullAnesthesiaPayload());
        $this->actingAs($admin)->put("/studies/{$study->id}/anesthesia", ['asa' => 'III'])->assertSessionHasNoErrors();

        $r = AnesthesiaRecord::where('study_id', $study->id)->first();
        $this->assertSame('III', $r->asa);
        $this->assertCount(2, $r->vitals);
    }

    public function test_finalizado_no_se_edita_y_el_sello_cubre_los_campos_nuevos(): void
    {
        $study = $this->study();
        $admin = $this->admin();
        $this->actingAs($admin)->put("/studies/{$study->id}/anesthesia", $this->fullAnesthesiaPayload() + ['finalize' => true])
            ->assertSessionHasNoErrors();

        $r = AnesthesiaRecord::where('study_id', $study->id)->first();
        $this->assertNotNull($r->finalized_at);
        $this->assertTrue(app(DocumentSealService::class)->verify($r, $r->sealPayload()));

        // Alterar la gráfica por fuera rompe el sello.
        $tampered = $r->sealPayload();
        $tampered['vitals'][0]['pulso'] = 150;
        $this->assertFalse(app(DocumentSealService::class)->verify($r, $tampered));

        $this->actingAs($admin)->put("/studies/{$study->id}/anesthesia", ['vitals' => [['t' => '09:00', 'pulso' => 60]]])
            ->assertSessionHasErrors('error');
        $this->assertCount(2, $r->fresh()->vitals);
    }

    public function test_el_sello_de_un_registro_viejo_sigue_cuadrando(): void
    {
        // Registro sellado antes de los campos estructurados: su payload no los incluía.
        $study = $this->study();
        $this->actingAs($this->admin());
        $r = AnesthesiaRecord::create(['study_id' => $study->id, 'asa' => 'I', 'finalized_at' => now()]);
        $oldPayload = $r->only(array_diff(AnesthesiaRecord::SEALED_FIELDS, ['pre_eval', 'trans_setup', 'vitals', 'agents', 'balance']));
        app(DocumentSealService::class)->seal($r, $oldPayload);

        $this->assertTrue(app(DocumentSealService::class)->verify($r, $r->fresh()->sealPayload()));
    }

    // --- Impresos de anestesia ------------------------------------------------------

    public function test_imprime_la_valoracion_pre_anestesica_con_lo_capturado_y_labs_del_sistema(): void
    {
        $study = $this->study();
        $admin = $this->admin();
        $this->actingAs($admin)->put("/studies/{$study->id}/anesthesia", $this->fullAnesthesiaPayload());
        // Resultado de laboratorio capturado en Laboratorios: precarga la creatinina.
        $orderId = DB::table('lab_orders')->insertGetId(['study_id' => $study->id, 'patient_id' => $study->patient_id, 'status' => 'cargado', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('lab_order_items')->insert(['lab_order_id' => $orderId, 'test_key' => 'qs', 'test_name' => 'Química sanguínea', 'status' => 'cargado',
            'values' => json_encode([['label' => 'Creatinina', 'value' => '0.8', 'unit' => 'mg/dl']]), 'resulted_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        $this->actingAs($admin)->get("/studies/{$study->id}/print/valoracion-preanestesica")
            ->assertOk()
            ->assertSee('Valoración Pre-anestésica')
            ->assertSee('5 cig/día')
            ->assertSee('Anestesia general balanceada con TOT.')
            ->assertSee('6.5')
            ->assertSee('0.8')            // creatinina tomada del laboratorio
            ->assertSee('(lab.)', false)
            ->assertSee('13.2');
    }

    public function test_imprime_la_hoja_trans_operatoria_con_grafica_svg(): void
    {
        $study = $this->study();
        $admin = $this->admin();
        $this->actingAs($admin)->put("/studies/{$study->id}/anesthesia", $this->fullAnesthesiaPayload());

        $html = $this->actingAs($admin)->get("/studies/{$study->id}/print/anestesia")
            ->assertOk()
            ->assertSee('Valoración pre-inducción')
            ->assertSee('Propofol')
            ->assertSee('Balance de líquidos')
            ->assertSee('08:00')
            ->getContent();

        $this->assertStringContainsString('<svg', $html);
        $this->assertStringContainsString('<polyline', $html, 'El pulso se dibuja como línea.');
        $this->assertSame(2, substr_count($html, 'fill="#b3261e" />') / 2, 'Dos tomas de TA → 2 ▼ + 2 ▲.');
    }

    public function test_un_registro_viejo_sin_campos_nuevos_imprime_igual(): void
    {
        $study = $this->study();
        $admin = $this->admin();
        AnesthesiaRecord::create([
            'study_id' => $study->id, 'asa' => 'II', 'pre_assessment' => 'Texto libre de la valoración anterior',
            'trans_events' => [['t' => '09:00', 'ta' => '120/80', 'fc' => 70, 'farmaco' => 'Fentanilo']],
            'aldrete' => ['actividad' => 2, 'respiracion' => 2, 'circulacion' => 2, 'conciencia' => 1, 'saturacion' => 2], 'aldrete_total' => 9,
        ]);

        $this->actingAs($admin)->get("/studies/{$study->id}/print/anestesia")->assertOk()
            ->assertSee('Fentanilo')->assertDontSee('Valoración pre-inducción');
        $this->actingAs($admin)->get("/studies/{$study->id}/print/valoracion-preanestesica")->assertOk()
            ->assertSee('Texto libre de la valoración anterior');
        // El Aldrete único viejo cae en la columna de entrada (escala modificada).
        $this->actingAs($admin)->get("/studies/{$study->id}/print/ucpa")->assertOk()
            ->assertSee('Aldrete modificado (SpO₂)')->assertSee('Mantiene SpO₂ > 92%');
    }

    public function test_los_tres_impresos_salen_en_blanco_sin_captura(): void
    {
        $study = $this->study();
        $admin = $this->admin();
        foreach (['valoracion-preanestesica' => 'I. Interrogatorio', 'anestesia' => 'Anestesia regional', 'ucpa' => 'Autorización de egreso de recuperación'] as $slug => $text) {
            $this->actingAs($admin)->get("/studies/{$study->id}/print/{$slug}")->assertOk()->assertSee($text);
        }
    }

    public function test_la_grafica_parte_en_segmentos_de_dos_horas_y_cruza_medianoche(): void
    {
        $segments = AnesthesiaChart::segments([
            ['t' => '23:10', 'pulso' => 80], ['t' => '23:58', 'pulso' => 82], ['t' => '01:20', 'pulso' => 70],
        ]);
        $this->assertCount(2, $segments, '23:10 → 01:20 son 2 h 10 min: dos segmentos.');
        $this->assertSame('23:10', $segments[0]['labels'][0]);
        $this->assertSame('01:10', $segments[1]['labels'][0]);
        $this->assertSame(2, (int) floor($segments[1]['points'][0]['x']), '01:20 cae en la columna 2 del 2º segmento (01:20-01:25).');
    }

    // --- Recuperación ---------------------------------------------------------------

    private function intervals(int $salidaColoracion = 2): array
    {
        $row = fn ($m, $t, $c, $eva) => ['moment' => $m, 't' => $t, 'actividad' => 2, 'respiracion' => 2,
            'circulacion' => 2, 'conciencia' => 1, 'coloracion' => $c, 'saturacion' => 0, 'eva' => $eva,
            'spo2' => 97, 'fc' => 78, 'ta_sys' => 115, 'ta_dia' => 70, 'fr' => 14, 'temp' => 36.5, 'drain_ml' => 20];

        return [$row('entrada', '10:00', 1, 6), $row('30', '10:30', 2, 4), $row('salida', '11:00', $salidaColoracion, 2)];
    }

    public function test_la_serie_de_aldrete_clasico_se_totaliza_en_el_servidor(): void
    {
        $study = $this->study();
        $this->actingAs($this->admin())->put("/studies/{$study->id}/recovery", [
            'aldrete_version' => 'clasico', 'room' => '204', 'intervals' => $this->intervals(),
            'venous_access' => ['site' => 'Dorso mano izq.', 'gauge' => '18G', 'installed_on' => '2026-10-16'],
            'foley' => 'No', 'drain_type' => 'Blake 15 Fr',
        ])->assertSessionHasNoErrors();

        $r = RecoveryRecord::where('study_id', $study->id)->first();
        // Clásico: suma coloración, NO la saturación capturada por error (0).
        $this->assertSame([8, 9, 9], array_column($r->intervals, 'total'));
        $this->assertSame(9, $r->exitScore());

        $this->actingAs($this->admin())->put("/studies/{$study->id}/recovery", ['aldrete_version' => 'modificado']);
        $this->assertSame([7, 7, 7], array_column($r->fresh()->intervals, 'total'), 'Al cambiar de versión se recalcula con SpO₂.');
    }

    public function test_egreso_bajo_el_minimo_no_se_bloquea_pero_avisa_y_deja_bitacora(): void
    {
        $study = $this->study();
        $admin = $this->admin();
        // Salida: 2+2+2+1+0 = 7 < 8 (mínimo por omisión de la clínica).
        $this->actingAs($admin)->put("/studies/{$study->id}/recovery", [
            'intervals' => $this->intervals(0), 'authorize_discharge' => true,
            'discharge_override_reason' => 'Indicación del Dr. por dolor controlado',
        ])->assertSessionHasNoErrors()->assertSessionHas('success', fn ($m) => str_contains($m, 'AVISO'));

        $r = RecoveryRecord::where('study_id', $study->id)->first();
        $this->assertNotNull($r->finalized_at);
        $this->assertSame(7, $r->discharge_score);
        $this->assertSame(8, $r->discharge_min_score);
        $this->assertTrue(AuditLog::where('action', 'RECOVERY_DISCHARGE_BELOW_MIN')->where('study_id', $study->id)->exists());
        $this->assertTrue(DocumentSeal::where('sealable_type', RecoveryRecord::class)->where('sealable_id', $r->id)->exists());

        $this->actingAs($admin)->get("/studies/{$study->id}/print/ucpa")->assertOk()
            ->assertSee('Egreso autorizado con Aldrete 7 (mínimo 8)')
            ->assertSee('Indicación del Dr. por dolor controlado');
    }

    public function test_el_minimo_es_configurable(): void
    {
        $study = $this->study();
        $admin = $this->admin();
        $this->actingAs($admin)->put('/recovery/aldrete-minimo', ['aldrete_alta_minimo' => 10])->assertSessionHasNoErrors();
        $this->assertSame(10, RecoveryRecord::minScore());

        $this->actingAs($admin)->put("/studies/{$study->id}/recovery", ['intervals' => $this->intervals(), 'authorize_discharge' => true]);
        $this->assertTrue(AuditLog::where('action', 'RECOVERY_DISCHARGE_BELOW_MIN')->exists(), '9 < 10 configurado.');
        $this->actingAs($admin)->get("/studies/{$study->id}/print/ucpa")->assertSee('CALIFICACIÓN MÍNIMA DE 10');
    }

    public function test_solo_el_admin_cambia_el_minimo(): void
    {
        $medico = User::forceCreate(['name' => 'Med', 'email' => 'm'.(++self::$seq).'@t.local', 'password' => 'x', 'role' => UserRole::MEDICO, 'active' => true]);
        $this->actingAs($medico)->put('/recovery/aldrete-minimo', ['aldrete_alta_minimo' => 5])->assertForbidden();
        $this->assertSame(8, RecoveryRecord::minScore());
    }

    public function test_cada_nota_se_firma_por_separado_y_firmada_no_cambia(): void
    {
        $study = $this->study();
        $admin = $this->admin();
        $this->actingAs($admin)->put("/studies/{$study->id}/recovery", ['nursing_note' => 'Paciente tranquila.', 'sign' => 'nursing'])
            ->assertSessionHasNoErrors();
        $r = RecoveryRecord::where('study_id', $study->id)->first();
        $this->assertNotNull($r->nursing_signed_at);
        $this->assertNull($r->anesthesia_signed_at);

        $this->actingAs($admin)->put("/studies/{$study->id}/recovery", ['nursing_note' => 'Reescrita'])
            ->assertSessionHasErrors('nursing_note');
        $this->assertSame('Paciente tranquila.', $r->fresh()->nursing_note);

        // La anestésica sigue editable; firmar vacía no se permite.
        $this->actingAs($admin)->put("/studies/{$study->id}/recovery", ['sign' => 'anesthesia'])->assertSessionHasErrors('anesthesia_note');
        $this->actingAs($admin)->put("/studies/{$study->id}/recovery", ['anesthesia_note' => 'Sin eventos.', 'sign' => 'anesthesia'])
            ->assertSessionHasNoErrors();

        $this->actingAs($admin)->get("/studies/{$study->id}/print/ucpa")->assertOk()
            ->assertSee('Paciente tranquila.')->assertSee('Sin eventos.')->assertSee('Dra. Anestesia');
    }

    public function test_recuperacion_finalizada_es_inmutable(): void
    {
        $study = $this->study();
        $admin = $this->admin();
        $this->actingAs($admin)->put("/studies/{$study->id}/recovery", ['intervals' => $this->intervals(), 'authorize_discharge' => true]);
        $this->actingAs($admin)->put("/studies/{$study->id}/recovery", ['room' => '999'])->assertSessionHasErrors('error');
        $this->assertNull(RecoveryRecord::where('study_id', $study->id)->value('room'));
    }

    public function test_no_se_autoriza_egreso_sin_aldrete(): void
    {
        $study = $this->study();
        $this->actingAs($this->admin())->put("/studies/{$study->id}/recovery", ['authorize_discharge' => true])
            ->assertSessionHasErrors('intervals');
    }

    public function test_imprime_la_hoja_de_recuperacion_con_la_serie_y_eva(): void
    {
        $study = $this->study();
        $admin = $this->admin();
        $this->actingAs($admin)->put("/studies/{$study->id}/recovery", [
            'intervals' => $this->intervals(), 'room' => '204', 'drain_type' => 'Blake 15 Fr', 'arrival_time' => '09:55',
        ]);

        $this->actingAs($admin)->get("/studies/{$study->id}/print/ucpa")->assertOk()
            ->assertSee('Registro de Enfermería en Recuperación')
            ->assertSee('Aldrete clásico (coloración)')
            ->assertSee('Rosado / buena coloración')
            ->assertSee('Blake 15 Fr')
            ->assertSee('115/70')
            ->assertSee('09:55')
            ->assertSee('Insoportable')
            ->assertSee('CALIFICACIÓN MÍNIMA DE 8');
    }

    public function test_renglones_vacios_de_tomas_e_intervalos_no_se_guardan(): void
    {
        $study = $this->study();
        $admin = $this->admin();
        $this->actingAs($admin)->put("/studies/{$study->id}/anesthesia", [
            'vitals' => [['t' => '08:00'], ['t' => '08:05', 'pulso' => 70]],
            'agents' => [['t' => '08:00', 'kind' => 'farmaco']],
        ])->assertSessionHasNoErrors();
        $r = AnesthesiaRecord::where('study_id', $study->id)->first();
        $this->assertSame(['08:05'], array_column($r->vitals, 't'));
        $this->assertSame([], $r->agents);

        $this->actingAs($admin)->put("/studies/{$study->id}/recovery", [
            'intervals' => [['moment' => 'entrada', 't' => '10:00'], ['moment' => '30', 't' => '10:30', 'eva' => 3]],
        ])->assertSessionHasNoErrors();
        $this->assertSame(['30'], array_column(RecoveryRecord::where('study_id', $study->id)->value('intervals') ? RecoveryRecord::where('study_id', $study->id)->first()->intervals : [], 'moment'));
    }
}
