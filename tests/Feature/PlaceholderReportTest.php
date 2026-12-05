<?php

namespace Tests\Feature;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\AdmissionRecord;
use App\Models\Branch;
use App\Models\Doctor;
use App\Models\Modality;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Setting;
use App\Models\Study;
use App\Models\StudyType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * REPORTE «SIN MÉDICO QUE ENVÍA» (clave `sinmedico`) — el noveno tipo del motor de
 * Reportes (`ReportController::referringGapReport()`).
 *
 * Lo que estas pruebas amarran, y que un refactor no puede romper en silencio:
 *
 *  1. El universo es `studies.doctor_id IS NULL`. NO es «los que apuntan a un médico
 *     comodín»: dar de alta doctores llamados «A QUIEN CORRESPONDA» o «SIN MÉDICO» y
 *     asignárselos a procedimientos NO los mete al reporte. Ese es justo el defecto del
 *     legacy de CR (`DOCTORENV IN (221,828)`, ids QUEMADOS) que aquí no se hereda.
 *  2. El rango se respeta en AMBOS extremos, incluido lo capturado a las 23:30 del último
 *     día (`whereDate`, no un `<=` contra la fecha pelona).
 *  3. El resumen va POR MES y con el más reciente PRIMERO: la lectura útil es la
 *     TENDENCIA, no el renglón suelto.
 *  4. Un periodo sin huecos devuelve listas vacías, sin error ni división entre cero — es
 *     el estado al que se quiere llegar, no un caso raro.
 *  5. El export CSV trae SU layout, no el de facturas (el agujero del sistema hermano).
 *  6. Los cancelados se incluyen A PROPÓSITO: un hueco es hueco aunque el procedimiento se
 *     cancele.
 */
class PlaceholderReportTest extends TestCase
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
        $this->admin = $this->user(UserRole::ADMIN);
    }

    // ---------------------------------------------------------------- helpers

    private function user(UserRole $role, string $name = 'Admin'): User
    {
        // Directo con forceCreate: `users` no tiene `email_verified_at` (ver ReportsLegacyTest).
        return User::forceCreate([
            'name' => $name,
            'email' => 'gap'.(++self::$seq).'@test.local',
            'password' => bcrypt('secret'),
            'role' => $role,
            'branch_id' => $this->branch->id,
            'active' => true,
        ]);
    }

    /**
     * Un procedimiento de la clínica. `doctor_id = null` es EL hueco que este reporte caza;
     * pasarle un `Doctor` lo saca del universo, se llame como se llame ese doctor.
     */
    private function makeStudy(
        string $date = '2026-08-10 09:00:00',
        ?Doctor $doctor = null,
        ?string $reason = null,
        ?int $status = null,
        string $patientName = 'Ana',
        ?string $referredBy = null,
    ): Study {
        $patient = Patient::create([
            'first_name' => $patientName,
            'paternal_last_name' => 'López',
            'maternal_last_name' => 'Ruiz',
            'birth_date' => '1990-05-04',
            'municipality' => 'CHIHUAHUA',
            'phone_primary' => '6140000000',
            'referred_by' => $referredBy,
        ]);

        $modality = Modality::firstOrCreate(['code' => 'CEX'], ['name' => 'Consulta Externa', 'active' => true]);
        $type = StudyType::firstOrCreate(
            ['name' => 'Consulta de valoración'],
            ['modality_id' => $modality->id, 'active' => true]
        );

        $study = Study::create([
            'patient_id' => $patient->id,
            'branch_id' => $this->branch->id,
            'payer_id' => $this->payer->id,
            'doctor_id' => $doctor?->id,
            'study_date' => $date,
            'status' => $status ?? StudyStatus::ENTREGADO->value,
            'placeholder_reason' => $reason,
        ]);

        $study->studyTypes()->attach($type->id);

        return $study;
    }

    private function doctor(string $name): Doctor
    {
        return Doctor::create(['name' => $name, 'active' => true]);
    }

    /** @return array<string,mixed> */
    private function report(array $extra = [], ?User $as = null): array
    {
        $response = $this->actingAs($as ?? $this->admin)->get('/reports?'.http_build_query(array_merge([
            'tipo' => 'sinmedico',
            'start_date' => '2026-08-01',
            'end_date' => '2026-08-31',
        ], $extra)));

        $response->assertOk();

        return $response->viewData('page')['props']['report'];
    }

    // ------------------------------------------------------------------ casos

    /**
     * El hueco se dice `IS NULL`. Los dos médicos-comodín del legacy («A QUIEN CORRESPONDA»
     * y «SIN MÉDICO») pueden existir aquí como doctores normales del catálogo — y NO cuentan
     * como hueco: quien tiene médico asignado, tiene médico asignado. En la clínica «A QUIEN
     * CORRESPONDA» es lo que los impresos PINTAN cuando el FK viene nulo, no un renglón del
     * catálogo; esta prueba impide que esa confusión vuelva a entrar por la puerta de atrás.
     */
    public function test_solo_lista_los_procedimientos_sin_medico_que_envia(): void
    {
        $sinMedico = $this->makeStudy('2026-08-10 09:00:00', null, 'A QUIEN CORRESPONDA');
        $conMedico = $this->makeStudy('2026-08-11 09:00:00', $this->doctor('Dr. Ejemplo'));
        $conComodin = $this->makeStudy('2026-08-12 09:00:00', $this->doctor('A QUIEN CORRESPONDA'));
        $conComodin2 = $this->makeStudy('2026-08-13 09:00:00', $this->doctor('SIN MÉDICO'));

        $report = $this->report();
        $ids = array_column($report['rows'], 'id');

        $this->assertSame([$sinMedico->id], $ids, 'el universo es doctor_id IS NULL y nada más');
        $this->assertNotContains($conMedico->id, $ids);
        $this->assertNotContains($conComodin->id, $ids, 'un doctor-comodín del catálogo NO es un hueco');
        $this->assertNotContains($conComodin2->id, $ids);
        $this->assertSame(1, $report['totals']['total']);
    }

    /**
     * Y que no se cuele un id quemado: el hueco es NULL, nunca una lista de ids. Se mira el
     * CÓDIGO del controlador con los comentarios FUERA (la documentación sí cita números —
     * `DOCTORENV IN (221,828)` y la línea de la migración — y no debe disparar la alarma).
     * Regla: ninguna línea de código que hable de `doctor_id` puede traer un dígito.
     */
    public function test_el_reporte_no_lleva_ids_de_medico_quemados_en_el_codigo(): void
    {
        $fuente = file_get_contents(app_path('Http/Controllers/ReportController.php'));

        $this->assertStringContainsString("whereNull('studies.doctor_id')", $fuente);

        $codigo = '';
        foreach (token_get_all($fuente) as $token) {
            if (is_array($token)) {
                $codigo .= in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)
                    ? str_repeat("\n", substr_count($token[1], "\n"))
                    : $token[1];
            } else {
                $codigo .= $token;
            }
        }

        $sospechosas = array_values(array_filter(
            explode("\n", $codigo),
            fn (string $linea) => str_contains($linea, 'doctor_id') && preg_match('/\d/', $linea)
        ));

        $this->assertSame([], $sospechosas, 'el hueco no puede expresarse con ids-comodín del catálogo');
    }

    /**
     * Rango en AMBOS extremos: lo capturado a las 23:30 del último día ENTRA (por eso el
     * filtro usa `whereDate` y no un `<=` contra la fecha pelona) y lo del día siguiente no.
     */
    public function test_respeta_el_rango_de_fechas_en_ambos_extremos(): void
    {
        $antes = $this->makeStudy('2026-07-31 23:59:00');
        $primerDia = $this->makeStudy('2026-08-01 00:05:00');
        $ultimoDiaTarde = $this->makeStudy('2026-08-31 23:30:00');
        $despues = $this->makeStudy('2026-09-01 00:10:00');

        $ids = array_column($this->report()['rows'], 'id');

        $this->assertContains($primerDia->id, $ids);
        $this->assertContains($ultimoDiaTarde->id, $ids, 'la noche del último día NO se pierde');
        $this->assertNotContains($antes->id, $ids);
        $this->assertNotContains($despues->id, $ids);
        $this->assertCount(2, $ids);
    }

    /** El resumen es por mes y el más reciente va primero: se lee la tendencia. */
    public function test_agrupa_por_mes_con_el_mas_reciente_primero(): void
    {
        $this->makeStudy('2026-06-05 09:00:00');
        $this->makeStudy('2026-07-05 09:00:00');
        $this->makeStudy('2026-07-20 09:00:00');
        $this->makeStudy('2026-08-02 09:00:00');

        $report = $this->report(['start_date' => '2026-06-01', 'end_date' => '2026-08-31']);

        $this->assertSame(
            ['2026-08', '2026-07', '2026-06'],
            array_column($report['byMonth'], 'period'),
            'el mes más reciente va primero'
        );
        $this->assertSame([1, 2, 1], array_column($report['byMonth'], 'total'));
        // La etiqueta del mes se arma en el SERVIDOR (la vista no formatea fechas).
        $this->assertSame('Agosto 2026', $report['byMonth'][0]['label']);
        $this->assertSame(3, $report['totals']['months']);

        // La gráfica va al revés que la tabla: cronológica, que es como se lee una tendencia.
        $this->assertSame(
            ['Junio 2026', 'Julio 2026', 'Agosto 2026'],
            array_column($report['chart'], 'label')
        );
    }

    /** La hora se formatea en el SERVIDOR, igual que en la sábana (zonas horarias). */
    public function test_formatea_la_hora_en_el_servidor(): void
    {
        $this->makeStudy('2026-08-10 09:05:00');

        $fila = $this->report()['rows'][0];

        $this->assertSame('2026-08-10', $fila['date']);
        $this->assertSame('09:05', $fila['time']);
    }

    /** Al estado que se quiere llegar: sin huecos, listas vacías y ni un error. */
    public function test_un_periodo_sin_huecos_devuelve_listas_vacias_sin_error(): void
    {
        $this->makeStudy('2026-08-10 09:00:00', $this->doctor('Dra. Muestra'));

        $report = $this->report();

        $this->assertSame([], $report['rows']);
        $this->assertSame([], $report['byMonth']);
        $this->assertSame([], $report['chart']);
        $this->assertSame(0, $report['totals']['total']);
        $this->assertSame(0, $report['totals']['with_reason']);
        $this->assertSame(0, $report['totals']['without_reason']);
        $this->assertSame(0, $report['totals']['patients']);
        $this->assertSame(0, $report['totals']['canceled']);
        $this->assertSame(0, $report['totals']['months']);
    }

    /**
     * Con motivo y sin motivo se cuentan aparte. La fila sin motivo es la peor: no solo
     * falta el médico, falta hasta la explicación de por qué falta — doblemente incompleta.
     */
    public function test_separa_los_que_traen_motivo_de_los_que_no(): void
    {
        $this->makeStudy('2026-08-10 09:00:00', null, 'A QUIEN CORRESPONDA', patientName: 'Ana');
        $this->makeStudy('2026-08-11 09:00:00', null, null, patientName: 'Beto');
        $this->makeStudy('2026-08-12 09:00:00', null, '   ', patientName: 'Carla');

        $report = $this->report();

        $this->assertSame(3, $report['totals']['total']);
        $this->assertSame(1, $report['totals']['with_reason']);
        $this->assertSame(2, $report['totals']['without_reason'], 'la cadena vacía es tan hueco como el NULL');
        $this->assertSame(3, $report['totals']['patients']);
        $this->assertSame(1, $report['byMonth'][0]['with_reason']);
        $this->assertSame(2, $report['byMonth'][0]['without_reason']);
    }

    /**
     * DECISIÓN CONSCIENTE, no herencia del filtro de la sábana: los cancelados NO se
     * excluyen. El registro incompleto ya se creó, y este reporte mide la calidad de la
     * captura de recepción, no la caja. La fila trae su estado para que quien lee lo sepa.
     */
    public function test_los_cancelados_se_incluyen_a_proposito(): void
    {
        $vivo = $this->makeStudy('2026-08-10 09:00:00');
        $cancelado = $this->makeStudy('2026-08-11 09:00:00', null, null, StudyStatus::CANCELADO->value);

        $report = $this->report();
        $ids = array_column($report['rows'], 'id');

        $this->assertContains($cancelado->id, $ids, 'un hueco es hueco aunque el procedimiento se cancele');
        $this->assertContains($vivo->id, $ids);
        $this->assertSame(1, $report['totals']['canceled']);

        $fila = collect($report['rows'])->firstWhere('id', $cancelado->id);
        $this->assertSame('Cancelado', $fila['status']);
        $this->assertTrue($fila['canceled']);
    }

    /**
     * Los DOS textos libres de la clínica (Hoja de Ingreso y «referido por» del expediente)
     * viajan como PISTA para cerrar el hueco, pero NO lo cierran: el dato que gobierna es el
     * FK al catálogo de médicos.
     */
    public function test_los_textos_libres_son_pista_pero_no_sustituyen_al_catalogo(): void
    {
        $study = $this->makeStudy('2026-08-10 09:00:00', referredBy: 'Clínica del Valle');
        AdmissionRecord::create([
            'study_id' => $study->id,
            'patient_id' => $study->patient_id,
            'admitted_at' => '2026-08-10 08:30:00',
            'referring_doctor' => 'Dr. Ejemplo (escrito a mano)',
        ]);

        $report = $this->report();

        $this->assertCount(1, $report['rows'], 'tener el nombre a mano NO saca al procedimiento del reporte');
        $this->assertSame('Dr. Ejemplo (escrito a mano)', $report['rows'][0]['admission_referrer']);
        $this->assertSame('Clínica del Valle', $report['rows'][0]['patient_referrer']);
    }

    /**
     * El filtro «médico que envía» es contradictorio con este reporte (busca justo los que
     * no tienen). Se descarta explícitamente en vez de devolver cero filas en silencio y
     * hacer creer que ya no hay huecos.
     */
    public function test_el_filtro_de_medico_que_envia_no_vacia_este_reporte(): void
    {
        $this->makeStudy('2026-08-10 09:00:00');
        $otro = $this->doctor('Dr. Ejemplo');

        $report = $this->report(['doctor_id' => $otro->id]);

        $this->assertCount(1, $report['rows'], 'el filtro de médico no puede apagar el reporte del hueco');
    }

    /** Los demás filtros del módulo SÍ mandan (mismo `applyToStudies()` que el resto). */
    public function test_respeta_los_filtros_comunes_del_modulo(): void
    {
        $otraUnidad = Branch::create(['name' => 'Unidad Norte']);
        $otroPayer = Payer::create(['name' => 'IMSS', 'active' => true]);

        $aqui = $this->makeStudy('2026-08-10 09:00:00');
        $alla = $this->makeStudy('2026-08-11 09:00:00');
        $alla->forceFill(['branch_id' => $otraUnidad->id, 'payer_id' => $otroPayer->id])->save();

        $ids = array_column($this->report(['branch_id' => $otraUnidad->id])['rows'], 'id');
        $this->assertSame([$alla->id], $ids);

        $ids = array_column($this->report(['payer_id' => $this->payer->id])['rows'], 'id');
        $this->assertSame([$aqui->id], $ids);
    }

    /**
     * LA TERCERA PATA. En el sistema hermano se agregaron la clave y el brazo del `match`
     * pero no la rama del CSV, y el export de este reporte caía al layout de FACTURAS. Aquí
     * trae SU encabezado, su resumen por mes y sus totales.
     */
    public function test_el_export_csv_trae_su_propio_layout_y_no_el_de_facturas(): void
    {
        $this->makeStudy('2026-08-10 09:00:00', null, 'A QUIEN CORRESPONDA', patientName: 'Ana');
        $this->makeStudy('2026-08-11 09:00:00', null, null, patientName: 'Beto');

        $response = $this->actingAs($this->admin)->get('/reports/export?'.http_build_query([
            'tipo' => 'sinmedico', 'start_date' => '2026-08-01', 'end_date' => '2026-08-31',
        ]));

        $response->assertOk();
        $response->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $csv = $response->streamedContent();

        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv, 'sin BOM Excel muestra Ã± en vez de ñ');

        $primera = strtok($csv, "\n");
        $this->assertStringContainsString('ID Procedimiento', $primera);
        $this->assertStringContainsString('Motivo capturado', $primera);
        // El layout de facturas: si aparece, este tipo cayó en la rama de otro reporte.
        $this->assertStringNotContainsString('Serie-Folio', $csv);
        $this->assertStringNotContainsString('UUID', $csv);

        $this->assertStringContainsString('RESUMEN POR MES', $csv);
        $this->assertStringContainsString('Agosto 2026', $csv);
        $this->assertStringContainsString('A QUIEN CORRESPONDA', $csv);
        $this->assertStringContainsString('SIN MOTIVO CAPTURADO', $csv);
        $this->assertStringContainsString('"Sin motivo capturado",1', $csv);
    }

    /** El export respeta el mismo rango que la pantalla (comparten filtros y consulta). */
    public function test_el_export_respeta_el_rango_igual_que_la_pantalla(): void
    {
        $this->makeStudy('2026-08-10 09:00:00', null, 'DENTRO DEL RANGO', patientName: 'Ana');
        $this->makeStudy('2026-09-02 09:00:00', null, 'FUERA DEL RANGO', patientName: 'Beto');

        $csv = $this->actingAs($this->admin)->get('/reports/export?'.http_build_query([
            'tipo' => 'sinmedico', 'start_date' => '2026-08-01', 'end_date' => '2026-08-31',
        ]))->streamedContent();

        $this->assertStringContainsString('DENTRO DEL RANGO', $csv);
        $this->assertStringNotContainsString('FUERA DEL RANGO', $csv);
    }

    /** Sin permiso de reportes no se entra tampoco a este tipo (ni a su export). */
    public function test_un_rol_sin_permiso_de_reportes_no_entra(): void
    {
        $medico = $this->user(UserRole::MEDICO, 'Médico');

        $this->actingAs($medico)->get('/reports?tipo=sinmedico')->assertForbidden();
        $this->actingAs($medico)->get('/reports/export?tipo=sinmedico')->assertForbidden();
    }
}
