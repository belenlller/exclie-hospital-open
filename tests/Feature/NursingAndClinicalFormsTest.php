<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\ClinicalNote;
use App\Models\MedicalOrder;
use App\Models\NursingFluidEntry;
use App\Models\NursingKardex;
use App\Models\NursingRecord;
use App\Models\NursingSolution;
use App\Models\NursingVitalSign;
use App\Models\Patient;
use App\Models\Setting;
use App\Models\Study;
use App\Models\SurgicalNote;
use App\Models\User;
use App\Services\Nursing\NursingChartService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Tests\TestCase;

/**
 * F3c — formatos de ENFERMERÍA, NOTAS MÉDICAS, HISTORIA CLÍNICA e INDICACIONES contra el
 * papel de la clínica (p. 8-26). Por sección: se guarda, se imprime, lo finalizado/firmado
 * no se edita (NOM-004), el balance de líquidos sale del servidor, la indicación suspendida
 * no se borra y queda en bitácora, y los registros viejos siguen imprimiendo.
 */
class NursingAndClinicalFormsTest extends TestCase
{
    use RefreshDatabase;

    private static int $seq = 0;

    private Study $study;

    protected function setUp(): void
    {
        parent::setUp();
        $prop = new \ReflectionProperty(Setting::class, 'cache');
        $prop->setAccessible(true);
        $prop->setValue(null, null);
        Setting::set('expediente_qx_enabled', true);
        $this->study = $this->study();
    }

    private function user(UserRole $role, string $name = 'Usuario'): User
    {
        return User::forceCreate([
            'name' => $name . ' ' . (++self::$seq),
            'email' => 'f3c' . self::$seq . '@test.local',
            'password' => bcrypt('secret'),
            'role' => $role,
            'branch_id' => $this->study->branch_id ?? null,
            'active' => true,
            'professional_id' => $role === UserRole::CIRUJANO ? '1234567' : null,
        ]);
    }

    private function study(): Study
    {
        $branchId = DB::table('branches')->insertGetId(['name' => 'Unidad F3c', 'created_at' => now(), 'updated_at' => now()]);
        $payerId = DB::table('payers')->insertGetId(['name' => 'Particular', 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $patient = Patient::forceCreate([
            'first_name' => 'Ana', 'paternal_last_name' => 'Pérez', 'maternal_last_name' => 'Ruiz',
            'gender' => 'Femenino', 'birth_date' => '1980-05-10', 'municipality' => 'Chihuahua', 'phone_primary' => '6141234567',
        ]);

        return Study::forceCreate([
            'patient_id' => $patient->id, 'branch_id' => $branchId, 'payer_id' => $payerId,
            'study_date' => now(), 'status' => 1,
        ]);
    }

    private function admin(): User
    {
        return $this->user(UserRole::ADMIN, 'Admin');
    }

    // ── Historia clínica (p. 8-9) ─────────────────────────────────────────────────────

    public function test_historia_clinica_estructurada_se_guarda_saneada_e_imprime_en_su_formato(): void
    {
        $doc = $this->user(UserRole::CIRUJANO, 'Dra. Historia');
        $this->actingAs($doc)->post("/studies/{$this->study->id}/clinical-note", [
            'type' => 'historia_clinica',
            'structured' => [
                'generales' => ['ocupacion' => 'Contadora', 'inventada' => 'x'],
                'nivel_socioeconomico' => 'bueno',
                'nivel_cultural' => 'pésimo', // fuera de catálogo: se descarta
                'personales_patologicos' => ['diabetes' => ['v' => 'si', 'detail' => 'DM2 desde 2015']],
                'toxicomanias' => ['tabaquismo' => ['v' => 'si', 'por_dia' => '5', 'tiempo' => '10 años']],
                'gineco_obstetricos' => ['gestas' => '2', 'partos' => '1', 'cesareas' => '1'],
                'aparatos_sistemas' => ['digestivo' => 'Sin alteraciones'],
                'signos_vitales' => ['ta' => '120/80', 'fc' => '72'],
                'diagnosticos' => 'Hipertrofia mamaria',
                'campo_desconocido' => 'no se guarda',
            ],
        ])->assertSessionHasNoErrors();

        $note = ClinicalNote::where('type', 'historia_clinica')->firstOrFail();
        $this->assertSame($this->study->id, $note->study_id);
        $this->assertArrayNotHasKey('campo_desconocido', $note->structured);
        $this->assertArrayNotHasKey('inventada', $note->structured['generales']);
        $this->assertSame('', $note->structured['nivel_cultural']);
        $this->assertStringContainsString('Diabetes: Sí — DM2 desde 2015', $note->content);
        $this->assertStringContainsString('Tabaquismo: Sí — ¿Cuántos por día? 5, Tiempo 10 años', $note->content);

        $this->actingAs($doc)->get("/studies/{$this->study->id}/print/historia-clinica")
            ->assertOk()
            ->assertSee('Historia Clínica')
            ->assertSee('Contadora')
            ->assertSee('DM2 desde 2015')
            ->assertSee('Hipertrofia mamaria')
            ->assertSee('Cédula profesional: 1234567')
            ->assertSee('II. Antecedentes personales y patológicos', false);
    }

    public function test_historia_finalizada_es_inmutable_y_corregirla_crea_version_nueva(): void
    {
        $doc = $this->user(UserRole::CIRUJANO);
        $this->actingAs($doc)->post("/studies/{$this->study->id}/clinical-note", [
            'type' => 'historia_clinica', 'structured' => ['diagnosticos' => 'Dx original'],
        ]);
        $v1 = ClinicalNote::where('type', 'historia_clinica')->firstOrFail();
        $this->actingAs($doc)->post("/clinical-notes/{$v1->id}/finalize")->assertSessionHasNoErrors();

        $this->actingAs($doc)->post("/studies/{$this->study->id}/clinical-note", [
            'type' => 'historia_clinica', 'structured' => ['diagnosticos' => 'Dx corregido'], 'note_id' => $v1->id,
        ]);

        $v1->refresh();
        $this->assertStringContainsString('Dx original', $v1->content, 'La versión finalizada no se toca.');
        $this->assertNull($v1->is_current);
        $v2 = ClinicalNote::where('note_group', $v1->note_group)->where('is_current', true)->firstOrFail();
        $this->assertSame(2, $v2->version);
        $this->assertStringContainsString('Dx corregido', $v2->content);
    }

    public function test_historia_nueva_se_precarga_de_antecedentes_alergias(): void
    {
        $p = $this->study->patient;
        $p->antecedents()->create(['type' => 'heredofamiliar', 'description' => 'Madre con cáncer de mama']);
        $p->antecedents()->create(['type' => 'quirurgico', 'description' => 'Colecistectomía 2019']);
        $p->allergies()->create(['substance' => 'Penicilina']);

        $json = $this->actingAs($this->admin())->getJson("/studies/{$this->study->id}/clinical-history/prefill")
            ->assertOk()->json();

        $this->assertSame('Madre con cáncer de mama', $json['structured']['heredofamiliares']);
        $this->assertSame(['v' => 'si', 'detail' => 'Colecistectomía 2019'], $json['structured']['personales_patologicos']['cirugias_previas']);
        $this->assertSame('si', $json['structured']['personales_patologicos']['alergias']['v']);
        $this->assertStringContainsString('Penicilina', $json['structured']['personales_patologicos']['alergias']['detail']);
        $this->assertSame('antecedentes del expediente', $json['source']);
    }

    public function test_historia_vieja_en_texto_libre_sigue_imprimiendo(): void
    {
        ClinicalNote::create([
            'patient_id' => $this->study->patient_id, 'study_id' => $this->study->id, 'user_id' => $this->admin()->id,
            'type' => 'historia_clinica', 'content' => 'Historia escrita a mano alzada en 2025', 'note_group' => (string) Str::uuid(),
            'is_current' => true, 'version' => 1,
        ]);

        $this->actingAs($this->admin())->get("/studies/{$this->study->id}/print/historia-clinica")
            ->assertOk()->assertSee('Historia escrita a mano alzada en 2025');
    }

    // ── Notas pre/postoperatoria y de egreso (p. 11, 21, 26) ──────────────────────────

    public function test_nota_preoperatoria_compone_tipo_de_cirugia_signos_y_factores_de_riesgo(): void
    {
        $this->actingAs($this->user(UserRole::CIRUJANO))->post("/studies/{$this->study->id}/clinical-note", [
            'type' => 'pre_operatoria',
            'structured' => [
                'tipo_cirugia' => 'programada',
                'signos_vitales' => ['peso' => '62', 'talla' => '1.60', 'spo2' => '98'],
                'factores_riesgo' => ['tabaquismo' => true, 'alcoholismo' => false],
                'diagnostico' => 'Macromastia',
            ],
        ])->assertSessionHasNoErrors();

        $note = ClinicalNote::where('type', 'pre_operatoria')->firstOrFail();
        $this->assertStringContainsString('Tipo de cirugía: Programada', $note->content);
        $this->assertStringContainsString('Peso 62', $note->content);
        $this->assertStringContainsString('Atención a factores de riesgo: Tabaquismo', $note->content);
        $this->assertStringNotContainsString('Alcoholismo', $note->content);
    }

    public function test_nota_de_egreso_imprime_planificacion_del_alta_y_la_vieja_sigue_imprimiendo(): void
    {
        $doc = $this->user(UserRole::CIRUJANO);
        // Nota vieja: solo los campos que existían antes.
        ClinicalNote::create([
            'patient_id' => $this->study->patient_id, 'study_id' => $this->study->id, 'user_id' => $doc->id,
            'type' => 'egreso', 'content' => 'Motivo: mejoría', 'structured' => ['motivo_egreso' => 'Mejoría', 'pronostico' => 'Bueno'],
            'note_group' => (string) Str::uuid(), 'is_current' => true, 'version' => 1,
        ]);
        $this->actingAs($doc)->get("/studies/{$this->study->id}/print/nota-egreso")
            ->assertOk()->assertSee('Mejoría')->assertSee('Planificación del alta:', false);

        $old = ClinicalNote::where('type', 'egreso')->firstOrFail();
        $this->actingAs($doc)->post("/studies/{$this->study->id}/clinical-note", [
            'type' => 'egreso', 'note_id' => $old->id,
            'structured' => [
                'planificacion_alta' => ['andador' => ['v' => 'si'], 'cama_especial' => ['v' => 'no']],
                'estado_alta' => 'estable',
                'medicamentos_egreso' => 'Paracetamol 500 mg c/8h',
                'factores_riesgo' => ['tabaquismo' => true],
                'motivo_egreso' => 'Mejoría',
            ],
        ])->assertSessionHasNoErrors();

        $html = $this->actingAs($doc)->get("/studies/{$this->study->id}/print/nota-egreso")->assertOk()->getContent();
        $this->assertStringContainsString('Paracetamol 500 mg c/8h', $html);
        $this->assertStringContainsString('Estable', $html);
        $this->assertMatchesRegularExpression('/Andador<\/td>\s*<td[^>]*>Sí ☒/u', $html);
    }

    public function test_nota_postquirurgica_guarda_e_imprime_lo_del_formato_y_se_sella_al_finalizar(): void
    {
        $doc = $this->user(UserRole::CIRUJANO);
        $this->actingAs($doc)->put("/studies/{$this->study->id}/surgical-note", [
            'surgery_urgency' => 'urgencia',
            'vitals' => ['ta' => '110/70', 'fc' => '80', 'inventado' => 'x'],
            'instrument_count_complete' => false,
            'instrument_count_detail' => 'Falta una pinza Kelly',
            'trans_studies' => true,
            'trans_studies_detail' => 'Biopsia transoperatoria',
            'finalize' => true,
        ])->assertSessionHasNoErrors();

        $note = SurgicalNote::firstOrFail();
        $this->assertSame(['ta' => '110/70', 'fc' => '80'], $note->vitals);
        $this->assertNotNull($note->finalized_at);

        $this->actingAs($doc)->get("/studies/{$this->study->id}/print/nota-quirurgica")
            ->assertOk()->assertSee('Urgencia')->assertSee('Falta una pinza Kelly')->assertSee('Biopsia transoperatoria');

        // Finalizada: inmutable.
        $this->actingAs($doc)->put("/studies/{$this->study->id}/surgical-note", ['surgery_urgency' => 'programada'])
            ->assertSessionHasErrors('error');
        $this->assertSame('urgencia', $note->fresh()->surgery_urgency);
    }

    // ── Registro clínico de enfermería (p. 12) ───────────────────────────────────────

    public function test_dia_clinico_y_columna_horaria(): void
    {
        $this->assertSame('2026-10-14', NursingChartService::clinicalDay(Carbon::parse('2026-10-15 03:00')));
        $this->assertSame('2026-10-15', NursingChartService::clinicalDay(Carbon::parse('2026-10-15 07:00')));
        $this->assertSame(8, NursingChartService::slotFor(Carbon::parse('2026-10-15 07:40')));
        $this->assertSame(0, NursingChartService::slotFor(Carbon::parse('2026-10-15 23:10')));
        $this->assertSame(6, NursingChartService::slotFor(Carbon::parse('2026-10-15 06:59')));
    }

    public function test_signos_vitales_se_grafican_y_un_renglon_anulado_no_se_grafica_ni_se_borra(): void
    {
        $nurse = $this->user(UserRole::ENFERMERIA);
        $day = now()->setTime(10, 0)->format('Y-m-d');
        foreach ([['08:00', 80, 36.5], ['10:00', 96, 37.2], ['12:00', 150, 39.0]] as [$h, $fc, $t]) {
            $this->actingAs($nurse)->post("/studies/{$this->study->id}/nursing-vitals", [
                'taken_at' => "{$day} {$h}", 'fc' => $fc, 'temp' => $t, 'ta_sys' => 120, 'ta_dia' => 80, 'glucose' => 110, 'pain' => 3,
            ])->assertSessionHasNoErrors();
        }
        $bad = NursingVitalSign::where('fc', 150)->firstOrFail();
        $this->actingAs($nurse)->post("/nursing-chart/vitals/{$bad->id}/void", ['reason' => 'Se capturó en otro paciente'])
            ->assertSessionHasNoErrors();

        $this->assertNotNull($bad->fresh()->voided_at, 'El renglón se anula…');
        $this->assertSame(3, NursingVitalSign::count(), '…y no se borra.');
        $this->assertTrue(AuditLog::where('action', 'NURSING_ROW_VOID')->exists());

        $html = $this->actingAs($nurse)->get("/studies/{$this->study->id}/print/registro-enfermeria")->assertOk()->getContent();
        $this->assertStringContainsString('Registro Clínico de Enfermería', $html);
        $this->assertMatchesRegularExpression('/<polyline[^>]*stroke="#dc2626"/', $html, 'Línea de FC');
        $this->assertStringContainsString('fill="#dc2626">96<', $html);
        $this->assertStringNotContainsString('fill="#dc2626">150<', $html, 'La toma anulada no se grafica.');
        $this->assertStringContainsString('120/80', $html);
    }

    public function test_el_renglon_de_enfermeria_no_se_edita_ni_se_borra_por_modelo(): void
    {
        $row = NursingVitalSign::create(['study_id' => $this->study->id, 'taken_at' => now(), 'fc' => 70, 'recorded_by' => $this->admin()->id]);

        try {
            $row->update(['fc' => 99]);
            $this->fail('Se pudo editar un renglón clínico.');
        } catch (LogicException) {
        }
        try {
            $row->delete();
            $this->fail('Se pudo borrar un renglón clínico.');
        } catch (LogicException) {
        }
        $this->assertSame(70, (int) $row->fresh()->fc);
    }

    public function test_balance_de_liquidos_por_turno_se_calcula_en_el_servidor_sin_los_anulados(): void
    {
        $nurse = $this->user(UserRole::ENFERMERIA);
        $d = now()->format('Y-m-d');
        $rows = [
            ["{$d} 09:00", 'ingreso', 'soluciones_iv', 500],
            ["{$d} 11:00", 'ingreso', 'via_oral', 250],
            ["{$d} 12:00", 'egreso', 'uresis', 300],
            ["{$d} 16:00", 'ingreso', 'via_oral', 100],
            ["{$d} 22:00", 'egreso', 'drenes', 80],
            ["{$d} 13:00", 'egreso', 'vomito', 999], // se anula
        ];
        foreach ($rows as [$at, $dir, $cat, $ml]) {
            $this->actingAs($nurse)->post("/studies/{$this->study->id}/nursing-fluids", [
                'recorded_at' => $at, 'direction' => $dir, 'category' => $cat, 'volume_ml' => $ml,
            ])->assertSessionHasNoErrors();
        }
        $vomit = NursingFluidEntry::where('volume_ml', 999)->firstOrFail();
        $this->assertSame('TM', $vomit->shift, 'El turno se deduce de la hora.');
        $this->actingAs($nurse)->post("/nursing-chart/fluids/{$vomit->id}/void", ['reason' => 'Duplicado']);

        // Concepto inválido para la dirección: rechazado.
        $this->actingAs($nurse)->post("/studies/{$this->study->id}/nursing-fluids", [
            'recorded_at' => "{$d} 10:00", 'direction' => 'ingreso', 'category' => 'uresis', 'volume_ml' => 10,
        ])->assertSessionHasErrors('category');

        $b = NursingChartService::balance(NursingFluidEntry::where('study_id', $this->study->id)->get());
        $this->assertSame(750, $b['shifts']['TM']['ingresos']);
        $this->assertSame(300, $b['shifts']['TM']['egresos']);
        $this->assertSame(450, $b['shifts']['TM']['balance']);
        $this->assertSame(100, $b['shifts']['TV']['balance']);
        $this->assertSame(-80, $b['shifts']['TN']['balance']);
        $this->assertSame(470, $b['balance']);

        $html = $this->actingAs($nurse)->get("/studies/{$this->study->id}/print/registro-enfermeria")->assertOk()->getContent();
        $this->assertStringContainsString('BALANCE', $html);
        $this->assertStringContainsString('+450', $html);
        $this->assertStringContainsString('+470', $html);
        $this->assertStringNotContainsString('999', $html);
    }

    public function test_sondas_cateter_y_soluciones_se_registran_retiran_e_imprimen_tambien_en_el_kardex(): void
    {
        $nurse = $this->user(UserRole::ENFERMERIA);
        $this->actingAs($nurse)->post("/studies/{$this->study->id}/nursing-devices", [
            'kind' => 'sonda', 'description' => 'Foley', 'installed_on' => now()->toDateString(), 'caliber' => '16 Fr', 'balloon' => '10 ml',
        ])->assertSessionHasNoErrors();
        $dev = \App\Models\NursingDevice::firstOrFail();
        $this->actingAs($nurse)->post("/nursing-devices/{$dev->id}/remove", ['removed_on' => now()->toDateString()])->assertSessionHasNoErrors();
        $this->actingAs($nurse)->post("/nursing-devices/{$dev->id}/remove", ['removed_on' => now()->toDateString()])->assertSessionHasErrors('removed_on');

        $this->actingAs($nurse)->post("/studies/{$this->study->id}/nursing-solutions", [
            'kind' => 'solucion', 'prescription' => 'Hartmann 1000 ml', 'dose' => '1000 ml', 'started_at' => now()->subHours(2)->format('Y-m-d H:i'), 'schedule' => 'p/8 h',
        ])->assertSessionHasNoErrors();
        $sol = NursingSolution::firstOrFail();
        $this->actingAs($nurse)->post("/nursing-solutions/{$sol->id}/end", ['ended_at' => now()->format('Y-m-d H:i')])->assertSessionHasNoErrors();

        $this->study->patient->allergies()->create(['substance' => 'Látex']);
        $this->actingAs($nurse)->put("/studies/{$this->study->id}/kardex", ['diet' => 'Blanda', 'vitals' => ['fc' => '78', 'dextrostix' => '105', 'basura' => 'x']])
            ->assertSessionHasNoErrors();
        $this->assertSame(['fc' => '78', 'dextrostix' => '105'], NursingKardex::firstOrFail()->vitals);

        $this->actingAs($nurse)->get("/studies/{$this->study->id}/print/registro-enfermeria")
            ->assertOk()->assertSee('Foley')->assertSee('16 Fr')->assertSee('Hartmann 1000 ml');
        $this->actingAs($nurse)->get("/studies/{$this->study->id}/print/kardex")
            ->assertOk()->assertSee('Dextrostix')->assertSee('105')->assertSee('Látex')->assertSee('Hartmann 1000 ml');
    }

    // ── Trans-operatorio (p. 14) y corta estancia (p. 18) ────────────────────────────

    public function test_registro_transoperatorio_totaliza_la_cuenta_y_marca_si_no_cuadra(): void
    {
        $nurse = $this->user(UserRole::ENFERMERIA, 'Enf. Circulante');
        $this->actingAs($nurse)->post("/studies/{$this->study->id}/nursing", [
            'shift' => 'matutino',
            'intraop' => [
                'material_count' => [
                    'gasas' => ['inicio' => '10', 'intermedio' => '5', 'final' => '15'],
                    'hoja_bisturi' => ['inicio' => '2', 'intermedio' => '', 'final' => '1'],
                ],
                'medications' => [['at' => now()->format('Y-m-d H:i'), 'medicamento' => 'Cefazolina', 'dosis' => '1 g', 'via' => 'IV', 'administra' => 'Enf. Circulante']],
                'pathology' => ['v' => 'si', 'especimen' => 'Tejido mamario', 'patologo' => 'Dr. Patólogo'],
                'incidents' => ['v' => 'no'],
                'transfer_service' => 'Recuperación',
            ],
        ])->assertSessionHasNoErrors();

        $io = NursingRecord::firstOrFail()->intraop;
        $this->assertSame('15', $io['material_count']['gasas']['total']);
        $this->assertTrue($io['material_count']['gasas']['ok']);
        $this->assertSame('2', $io['material_count']['hoja_bisturi']['total']);
        $this->assertFalse($io['material_count']['hoja_bisturi']['ok']);

        $this->actingAs($nurse)->get("/studies/{$this->study->id}/print/registro-transoperatorio")
            ->assertOk()->assertSee('Hoja de bisturí')->assertSee('NO')->assertSee('Cefazolina')
            ->assertSee('Tejido mamario')->assertSee('Dr. Patólogo')->assertSee('Recuperación');
    }

    public function test_registro_transoperatorio_viejo_con_cuenta_pre_primera_segunda_sigue_imprimiendo(): void
    {
        NursingRecord::create([
            'study_id' => $this->study->id, 'nurse_id' => $this->admin()->id, 'shift' => 'matutino',
            'intraop' => ['material_count' => ['cotonoides' => ['pre' => '4', 'primera' => '4', 'segunda' => '4', 'final' => '4']], 'adverse_events' => 'Ninguno grave'],
        ]);

        $this->actingAs($this->admin())->get("/studies/{$this->study->id}/print/registro-transoperatorio")
            ->assertOk()->assertSee('Cotonoides')->assertSee('Ninguno grave');
        $this->actingAs($this->admin())->get("/studies/{$this->study->id}/print/enfermeria")
            ->assertOk()->assertSee('Cotonoides')->assertSee('1ra Cuenta');
    }

    public function test_corta_estancia_con_time_out_se_guarda_e_imprime(): void
    {
        $nurse = $this->user(UserRole::ENFERMERIA);
        $this->actingAs($nurse)->post("/studies/{$this->study->id}/nursing", [
            'shift' => 'matutino',
            'short_stay' => [
                'riesgo_caida' => 'moderado', 'protesis_dental' => 'si', 'barreras' => 'Idioma', 'deglucion' => 'Ninguno',
                'preparacion_previa' => ['v' => 'si', 'detail' => 'Ayuno 8 h'],
                'vitals_phases' => ['pre' => ['sat' => '98', 'dolor' => '2']],
                'timeout' => ['paciente' => 'si', 'sitio' => 'si', 'inventado' => 'si'],
                'documento_valida' => ['consentimiento' => true],
            ],
        ])->assertSessionHasNoErrors();

        $ss = NursingRecord::firstOrFail()->short_stay;
        $this->assertSame('moderado', $ss['riesgo_caida']);
        $this->assertArrayNotHasKey('inventado', $ss['timeout']);

        $html = $this->actingAs($nurse)->get("/studies/{$this->study->id}/print/corta-estancia")->assertOk()->getContent();
        $this->assertStringContainsString('Moderado ☒', $html);
        $this->assertStringContainsString('Idioma', $html);
        $this->assertStringContainsString('Ayuno 8 h', $html);
        $this->assertStringContainsString('Consentimiento informado ☒', $html);
    }

    // ── Hoja de indicaciones (p. 25) ─────────────────────────────────────────────────

    public function test_indicacion_medica_ciclo_completo_y_suspendida_no_se_borra_y_queda_en_bitacora(): void
    {
        $doc = $this->user(UserRole::CIRUJANO, 'Dr. Indica');
        $nurse = $this->user(UserRole::ENFERMERIA, 'Enf. Aplica');

        // Enfermería no indica.
        $this->actingAs($nurse)->post("/studies/{$this->study->id}/medical-orders", ['ordered_at' => now(), 'body' => 'x'])->assertForbidden();

        $this->actingAs($doc)->post("/studies/{$this->study->id}/medical-orders", [
            'ordered_at' => now()->format('Y-m-d H:i'), 'body' => 'Ketorolaco 30 mg IV c/8 h',
        ])->assertSessionHasNoErrors();
        $order = MedicalOrder::firstOrFail();
        $this->assertSame($this->study->patient_id, $order->patient_id);
        $this->assertSame('1234567', $order->doctor_license);

        $this->actingAs($nurse)->post("/medical-orders/{$order->id}/acknowledge")->assertSessionHasNoErrors();
        $this->actingAs($nurse)->post("/medical-orders/{$order->id}/apply", ['note' => 'Primera dosis 08:00'])->assertSessionHasNoErrors();

        // Suspender exige motivo y solo el médico.
        $this->actingAs($nurse)->post("/medical-orders/{$order->id}/suspend", ['reason' => 'x'])->assertForbidden();
        $this->actingAs($doc)->post("/medical-orders/{$order->id}/suspend", [])->assertSessionHasErrors('reason');
        $this->actingAs($doc)->post("/medical-orders/{$order->id}/suspend", ['reason' => 'Cambio a vía oral'])->assertSessionHasNoErrors();

        $order->refresh();
        $this->assertNotNull($order->suspended_at);
        $this->assertSame('Ketorolaco 30 mg IV c/8 h', $order->body);
        $this->assertSame(1, MedicalOrder::count(), 'La indicación suspendida no se borra.');
        foreach (['MEDICAL_ORDER_CREATE', 'MEDICAL_ORDER_ACK', 'MEDICAL_ORDER_APPLY', 'MEDICAL_ORDER_SUSPEND'] as $a) {
            $this->assertTrue(AuditLog::where('action', $a)->where('study_id', $this->study->id)->exists(), "Falta {$a} en la bitácora.");
        }

        $html = $this->actingAs($doc)->get("/studies/{$this->study->id}/print/indicaciones")->assertOk()->getContent();
        $this->assertStringContainsString('Ketorolaco 30 mg IV c/8 h', $html);
        $this->assertStringContainsString('SUSPENDIDA', $html);
        $this->assertStringContainsString('Cambio a vía oral', $html);
        $this->assertStringContainsString('Céd. 1234567', $html);
        $this->assertStringContainsString('Aplicado: Enf. Aplica', $html);

        // El texto firmado no cambia ni por modelo.
        try {
            $order->update(['body' => 'otra cosa']);
            $this->fail('Se pudo editar una indicación firmada.');
        } catch (LogicException) {
        }
        $this->assertSame('Ketorolaco 30 mg IV c/8 h', $order->fresh()->body);
    }

    public function test_impresos_nuevos_salen_en_blanco_sin_captura(): void
    {
        foreach (['historia-clinica', 'registro-enfermeria', 'registro-transoperatorio', 'corta-estancia', 'indicaciones'] as $slug) {
            $this->actingAs($this->admin())->get("/studies/{$this->study->id}/print/{$slug}")
                ->assertOk()->assertSee('Formato en blanco.', false);
        }
    }

    public function test_los_datos_de_enfermeria_de_otra_unidad_no_se_alcanzan(): void
    {
        $other = User::forceCreate([
            'name' => 'Enf. de otra unidad', 'email' => 'otra' . (++self::$seq) . '@test.local', 'password' => bcrypt('x'),
            'role' => UserRole::ENFERMERIA, 'branch_id' => null, 'active' => true,
        ]);

        $this->actingAs($other)->getJson("/studies/{$this->study->id}/nursing-chart")->assertForbidden();
        $this->actingAs($other)->post("/studies/{$this->study->id}/nursing-vitals", ['taken_at' => now(), 'fc' => 80])->assertForbidden();
        $this->actingAs($other)->getJson("/studies/{$this->study->id}/medical-orders")->assertForbidden();
        $this->assertSame(0, NursingVitalSign::count());
    }

    /** Las llaves de los formularios del navegador espejan las del servidor (si no, se pierden al sanear). */
    public function test_los_catalogos_del_navegador_espejan_los_del_servidor(): void
    {
        $js = file_get_contents(resource_path('js/lib/nursingForms.js'));
        foreach (array_keys(\App\Support\Clinical\NursingIntraop::MATERIALS) as $k) {
            $this->assertStringContainsString("['{$k}',", $js, "INTRAOP_MATERIALS no tiene «{$k}».");
        }
        foreach ([\App\Support\Clinical\NursingShortStay::TIMEOUT, \App\Support\Clinical\NursingShortStay::ANTECEDENTS,
            \App\Support\Clinical\NursingShortStay::FALL_RISK, \App\Support\Clinical\NursingShortStay::PHASE_VITALS] as $map) {
            foreach (array_keys($map) as $k) {
                $this->assertStringContainsString("['{$k}',", $js, "nursingForms.js no tiene «{$k}».");
            }
        }
        $vue = file_get_contents(resource_path('js/Pages/Interpretations.vue'));
        foreach (array_keys(NursingKardex::VITALS) as $k) {
            $this->assertMatchesRegularExpression("/KARDEX_VITALS = \\{[^}]*\\b{$k}:/", $vue, "KARDEX_VITALS no tiene «{$k}».");
        }
    }
}
