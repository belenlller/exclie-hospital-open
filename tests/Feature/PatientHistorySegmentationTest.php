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
use App\Models\StudyType;
use App\Models\User;
use App\Models\UserViewOverride;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * HISTÓRICO DE PACIENTES — la herramienta de retención (P3a del paquete del 26-ago-2026).
 *
 * Lo que estas pruebas amarran, y que un refactor no puede romper en silencio:
 *
 *  1. Los tres agregados (primer procedimiento, último y total) salen en UNA consulta.
 *  2. El INNER JOIN es deliberado… y por eso existe el padrón: el paciente recién dado de
 *     alta tiene que poder encontrarse, o recepción cree que el alta falló.
 *  3. Cada chip con su BORDE: «sin venir» mira el ÚLTIMO procedimiento y «nuevos» el
 *     PRIMERO. Confundirlos manda a recepción a «recuperar» pacientes activos.
 *  4. La búsqueda numérica corta es SOLO expediente (umbral de 7 dígitos para el teléfono).
 *  5. `whatsapp_url` se calcula en el servidor y es null si el teléfono no normaliza.
 *  6. El export sale de los MISMOS filtros de la pantalla y deja rastro en `audit_log`.
 *  7. DECISIÓN DE DOMINIO de este árbol: un procedimiento CANCELADO no es una visita.
 */
class PatientHistorySegmentationTest extends TestCase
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

        // Directo con forceCreate: `users` no tiene `email_verified_at` (ver PhiPrintRouteGatesTest).
        $this->admin = User::forceCreate([
            'name' => 'Admin',
            'email' => 'hist'.(++self::$seq).'@test.local',
            'password' => bcrypt('secret'),
            'role' => UserRole::ADMIN,
            'branch_id' => $this->branch->id,
            'active' => true,
        ]);
    }

    // ---------------------------------------------------------------- helpers

    /**
     * Un paciente con sus procedimientos en las fechas dadas.
     *
     * @param  string[]  $fechas  'Y-m-d'
     */
    private function paciente(
        string $nombre,
        array $fechas,
        string $telefono = '6251110001',
        string $gender = 'F',
        string $nacimiento = '1990-01-01',
    ): Patient {
        $p = Patient::create([
            'first_name' => $nombre,
            'paternal_last_name' => 'Prueba',
            'birth_date' => $nacimiento,
            'gender' => $gender,
            'municipality' => 'CHIHUAHUA',
            'phone_primary' => $telefono,
        ]);

        foreach ($fechas as $f) {
            $this->procedimiento($p, $f);
        }

        return $p;
    }

    private function procedimiento(
        Patient $p,
        string $fecha,
        ?Payer $payer = null,
        ?StudyType $servicio = null,
        ?int $status = null,
    ): Study {
        $study = Study::create([
            'patient_id' => $p->id,
            'branch_id' => $this->branch->id,
            'payer_id' => ($payer ?? $this->payer)->id,
            'study_date' => $fecha.' 10:00:00',
            'status' => $status ?? StudyStatus::ENTREGADO->value,
        ]);

        if ($servicio) {
            $study->studyTypes()->attach($servicio->id);
        }

        return $study;
    }

    private function servicio(string $name): StudyType
    {
        $modality = Modality::firstOrCreate(['code' => 'QX'], ['name' => 'Cirugía', 'active' => true]);

        return StudyType::firstOrCreate(['name' => $name], ['modality_id' => $modality->id, 'active' => true]);
    }

    private function listado(array $query = [])
    {
        return $this->actingAs($this->admin)->get('/patients?'.http_build_query($query));
    }

    /** @return string[] nombres de pila de las filas devueltas */
    private function nombres($response): array
    {
        $response->assertOk();

        return collect($response->viewData('page')['props']['patients']['data'])
            ->pluck('first_name')->all();
    }

    private function filas($response): \Illuminate\Support\Collection
    {
        return collect($response->viewData('page')['props']['patients']['data'])->keyBy('first_name');
    }

    // ------------------------------------------------------------- agregados

    public function test_cada_paciente_sale_con_primer_ultimo_y_total_en_una_sola_consulta(): void
    {
        $this->paciente('Ana', ['2026-01-10', '2026-03-05', '2026-08-01']);

        DB::enableQueryLog();
        $fila = $this->filas($this->listado())['Ana'];
        $consultas = collect(DB::getQueryLog())
            ->pluck('query')
            ->filter(fn ($sql) => str_contains($sql, 'MIN(studies.study_date)'));
        DB::disableQueryLog();

        $this->assertSame('2026-01-10', substr($fila['first_study'], 0, 10));
        $this->assertSame('2026-08-01', substr($fila['last_study'], 0, 10));
        $this->assertSame(3, (int) $fila['studies_count']);

        // Los tres agregados viajan en la MISMA consulta (la del conteo de la paginación
        // la envuelve, no la duplica): nada de un SELECT por fila.
        $this->assertCount(1, $consultas->filter(fn ($sql) => str_contains($sql, 'MAX(studies.study_date)')
            && str_contains($sql, 'COUNT(studies.id)') && ! str_starts_with($sql, 'select count(*)')));
    }

    public function test_el_inner_join_deja_fuera_a_quien_no_tiene_procedimientos(): void
    {
        Patient::create([
            'first_name' => 'SinHistoria', 'paternal_last_name' => 'Prueba',
            'birth_date' => '1990-01-01', 'municipality' => 'CHIHUAHUA', 'phone_primary' => '6251110009',
        ]);
        $this->paciente('Ana', ['2026-08-01']);

        $this->assertSame(['Ana'], $this->nombres($this->listado()));
    }

    public function test_el_padron_rescata_al_recien_dado_de_alta_que_el_historico_esconde(): void
    {
        // Sin esta vía, recepción da de alta a un paciente, no lo ve en la lista y cree
        // que el alta falló. El padrón lo muestra con cero procedimientos.
        Patient::create([
            'first_name' => 'ReciénAlta', 'paternal_last_name' => 'Prueba',
            'birth_date' => '1990-01-01', 'municipality' => 'CHIHUAHUA', 'phone_primary' => '6251110009',
        ]);
        $this->paciente('Ana', ['2026-08-01']);

        $filas = $this->filas($this->listado(['padron' => 1]));

        $this->assertCount(2, $filas);
        $this->assertSame(0, (int) $filas['ReciénAlta']['studies_count']);
        $this->assertNull($filas['ReciénAlta']['last_study']);

        // Y sigue apareciendo aunque haya un rango de fechas puesto: los recortes de
        // procedimientos viajan a la condición del JOIN, no al WHERE.
        $this->assertContains(
            'ReciénAlta',
            $this->nombres($this->listado(['padron' => 1, 'from' => '2026-08-01', 'to' => '2026-08-31'])),
        );
    }

    public function test_la_segunda_via_de_busqueda_general_sigue_viendo_a_todos_los_pacientes(): void
    {
        // El autocomplete (agenda, agenda-qx y captura) NO pasa por el INNER JOIN: el
        // recién dado de alta se puede agendar el mismo día en que se registró.
        Patient::create([
            'first_name' => 'Zoraida', 'paternal_last_name' => 'SinProcedimientos',
            'birth_date' => '1990-01-01', 'municipality' => 'CHIHUAHUA', 'phone_primary' => '6251110009',
        ]);

        $encontrados = $this->actingAs($this->admin)->get('/patients/autocomplete?q=Zoraida')
            ->assertOk()->json();

        $this->assertSame(['Zoraida'], collect($encontrados)->pluck('first_name')->all());
    }

    // ----------------------------------------------------------------- chips

    public function test_chip_frecuentes_exige_diez_o_mas_procedimientos(): void
    {
        $nueve = $this->paciente('Nueve', []);
        $diez = $this->paciente('Diez', []);

        foreach (range(1, 9) as $i) {
            $this->procedimiento($nueve, now()->subDays($i)->toDateString());
        }
        foreach (range(1, 10) as $i) {
            $this->procedimiento($diez, now()->subDays($i)->toDateString());
        }

        $this->assertSame(['Diez'], $this->nombres($this->listado(['chip' => 'frecuentes'])));
    }

    public function test_chip_sin_venir_6_meses_mira_el_ultimo_procedimiento_no_el_primero(): void
    {
        // Vino hace años PERO regresó el mes pasado: NO está perdido.
        $this->paciente('Regresó', ['2020-01-01', now()->subMonth()->toDateString()]);
        // Su último procedimiento fue hace 7 meses: este sí.
        $this->paciente('Perdido', [now()->subMonths(7)->toDateString()]);
        // Justo en el borde (hace 6 meses exactos): todavía NO se considera perdido.
        $this->paciente('Borde', [now()->subMonths(6)->toDateString()]);

        $this->assertSame(['Perdido'], $this->nombres($this->listado(['chip' => 'sin6m'])));
    }

    public function test_chip_sin_venir_12_meses_es_mas_estricto_que_el_de_6(): void
    {
        $this->paciente('Ocho', [now()->subMonths(8)->toDateString()]);
        $this->paciente('Trece', [now()->subMonths(13)->toDateString()]);

        // A 6 meses caen los dos; a 12, solo el de trece meses.
        $seis = $this->nombres($this->listado(['chip' => 'sin6m']));
        sort($seis);
        $this->assertSame(['Ocho', 'Trece'], $seis);
        $this->assertSame(['Trece'], $this->nombres($this->listado(['chip' => 'sin12m'])));
    }

    public function test_chip_nuevos_del_mes_mira_el_primer_procedimiento(): void
    {
        // Su primer procedimiento fue hace dos semanas: es nuevo.
        $this->paciente('Nuevo', [now()->subWeeks(2)->toDateString()]);
        // Vino hace dos semanas pero su historia empezó hace un año: NO es nuevo.
        $this->paciente('Viejo', [now()->subYear()->toDateString(), now()->subWeeks(2)->toDateString()]);

        $this->assertSame(['Nuevo'], $this->nombres($this->listado(['chip' => 'nuevos'])));
    }

    public function test_chip_hoy_toma_el_dia_completo_y_deja_fuera_el_de_ayer(): void
    {
        $this->paciente('DeHoy', [now()->toDateString()]);
        $this->paciente('DeAyer', [now()->subDay()->toDateString()]);
        // A las 23:50 de hoy sigue siendo hoy: el rango es [hoy 00:00, mañana 00:00).
        $tarde = $this->paciente('TardeHoy', []);
        Study::create([
            'patient_id' => $tarde->id, 'branch_id' => $this->branch->id, 'payer_id' => $this->payer->id,
            'study_date' => now()->toDateString().' 23:50:00', 'status' => StudyStatus::ENTREGADO->value,
        ]);

        $hoy = $this->nombres($this->listado(['chip' => 'hoy']));
        sort($hoy);
        $this->assertSame(['DeHoy', 'TardeHoy'], $hoy);
    }

    // ------------------------------------------------------------- búsqueda

    public function test_la_busqueda_numerica_corta_es_solo_expediente(): void
    {
        // Umbral de 7 dígitos: sin él, buscar el expediente «1» arrastra a todo teléfono
        // que lleve un 1 (o sea, a media ciudad) y la búsqueda deja de servir.
        $ana = $this->paciente('Ana', ['2026-08-01'], '6251110022');
        $this->paciente('Otra', ['2026-08-01'], '6259991111');

        $this->assertSame(['Ana'], $this->nombres($this->listado(['search' => (string) $ana->id])));
    }

    public function test_la_busqueda_numerica_larga_encuentra_el_telefono_tecleado_con_guiones(): void
    {
        // La BD guarda 6251110022 y la gente teclea 625-111-00-22: la normalización
        // (quitar guiones, espacios y paréntesis) ocurre en el SQL.
        $this->paciente('Ana', ['2026-08-01'], '6251110022');
        $this->paciente('Otra', ['2026-08-01'], '6259998877');

        $this->assertSame(['Ana'], $this->nombres($this->listado(['search' => '625-111-00-22'])));
        $this->assertSame(['Ana'], $this->nombres($this->listado(['search' => '(625) 111 0022'])));
    }

    public function test_la_busqueda_de_texto_encuentra_el_nombre_completo_en_ambos_ordenes(): void
    {
        // Con CONCAT, nunca con `||`: en MySQL `||` es OR lógico y esto devolvería
        // cualquier cosa — un bug que solo aparece en producción.
        $p = Patient::create([
            'first_name' => 'María Elena', 'paternal_last_name' => 'Ramírez', 'maternal_last_name' => 'Soto',
            'birth_date' => '1990-01-01', 'gender' => 'F', 'municipality' => 'CHIHUAHUA', 'phone_primary' => '6251112233',
        ]);
        $this->procedimiento($p, '2026-08-01');
        $this->paciente('Otra', ['2026-08-01'], '6259998877');

        $this->assertSame(['María Elena'], $this->nombres($this->listado(['search' => 'María Elena Ramírez'])));
        $this->assertSame(['María Elena'], $this->nombres($this->listado(['search' => 'Ramírez Soto María'])));
    }

    // -------------------------------------------------------------- filtros

    public function test_filtra_por_sexo_aunque_la_bd_mezcle_M_con_Masculino(): void
    {
        // MEDIDO en este árbol: `patients.gender` es string libre con default 'Otro'.
        // Recepción guarda 'M'/'F'/'O' y LegacyMigrationSeeder —la carga real de este
        // cliente— guarda 'Masculino'/'Femenino'/'Otro'. Un whitelist por igualdad exacta
        // filtraría a vacío EN SILENCIO sobre los migrados; por eso se compara por inicial.
        $this->paciente('Ella', ['2026-08-01'], '6251110001', 'F');
        $this->paciente('Femenina', ['2026-08-02'], '6251110002', 'Femenino');
        $this->paciente('Él', ['2026-08-03'], '6251110003', 'M');
        $this->paciente('Masculino', ['2026-08-04'], '6251110004', 'Masculino');
        $this->paciente('Otre', ['2026-08-05'], '6251110005', 'Otro');

        $f = $this->nombres($this->listado(['gender' => 'F']));
        sort($f);
        $this->assertSame(['Ella', 'Femenina'], $f);

        $m = $this->nombres($this->listado(['gender' => 'M']));
        sort($m);
        $this->assertSame(['Masculino', 'Él'], $m);

        $this->assertSame(['Otre'], $this->nombres($this->listado(['gender' => 'O'])));
    }

    public function test_el_rango_de_edad_deja_dentro_el_cumpleanos_del_dia(): void
    {
        // Cumple 40 HOY: tiene 40 → entra en «desde 40» y NO en «hasta 39».
        $this->paciente('CumpleHoy', ['2026-08-01'], '6251110001', 'F', now()->subYears(40)->toDateString());
        // Los cumple MAÑANA: hoy tiene 39 → al revés.
        $this->paciente('CumpleMañana', ['2026-08-02'], '6251110002', 'F', now()->subYears(40)->addDay()->toDateString());

        $this->assertSame(['CumpleHoy'], $this->nombres($this->listado(['age_min' => 40])));
        $this->assertSame(['CumpleMañana'], $this->nombres($this->listado(['age_max' => 39])));
    }

    public function test_filtra_por_dependencia_por_servicio_de_la_pivote_y_por_fechas(): void
    {
        $convenio = Payer::create(['name' => 'Convenio Empresa', 'active' => true]);
        $mastectomia = $this->servicio('Mastectomía');
        $curacion = $this->servicio('Curación');

        $conConvenio = $this->paciente('ConConvenio', []);
        $this->procedimiento($conConvenio, '2026-08-10', $convenio, $mastectomia);

        $particular = $this->paciente('Particular', []);
        // Un procedimiento tiene N servicios: el filtro por servicio va por la pivote.
        $this->procedimiento($particular, '2026-07-31', null, $curacion)->studyTypes()->attach($mastectomia->id);

        $this->assertSame(['ConConvenio'], $this->nombres($this->listado(['payer_id' => $convenio->id])));
        $this->assertSame(['Particular'], $this->nombres($this->listado(['study_type_id' => $curacion->id])));

        $ambos = $this->nombres($this->listado(['study_type_id' => $mastectomia->id]));
        sort($ambos);
        $this->assertSame(['ConConvenio', 'Particular'], $ambos);

        // Fechas con whereDate en AMBOS extremos: el 31 de julio queda fuera de agosto.
        $this->assertSame(['ConConvenio'], $this->nombres($this->listado(['from' => '2026-08-01', 'to' => '2026-08-31'])));
    }

    public function test_un_procedimiento_cancelado_no_cuenta_como_visita(): void
    {
        // DECISIÓN DE DOMINIO de este árbol. Si el cancelado contara, quien canceló hace
        // una semana saldría como «vino hace una semana» y quedaría FUERA de la lista de
        // a quién llamar — justo al revés de para lo que sirve esta pantalla.
        $canceladora = $this->paciente('Canceladora', [now()->subMonths(8)->toDateString()]);
        $this->procedimiento($canceladora, now()->subWeek()->toDateString(), null, null, StudyStatus::CANCELADO->value);

        $fila = $this->filas($this->listado())['Canceladora'];

        $this->assertSame(1, (int) $fila['studies_count'], 'el cancelado no suma al total');
        $this->assertSame(
            now()->subMonths(8)->toDateString(),
            substr($fila['last_study'], 0, 10),
            'el último procedimiento es la última visita REAL',
        );
        // Y por lo tanto sigue apareciendo como paciente a recuperar.
        $this->assertSame(['Canceladora'], $this->nombres($this->listado(['chip' => 'sin6m'])));
    }

    // ------------------------------------------------------------- WhatsApp

    public function test_whatsapp_url_se_calcula_en_el_servidor_y_es_null_si_el_telefono_no_normaliza(): void
    {
        $this->paciente('ConTel', ['2026-08-01'], '6251110022');
        $this->paciente('LadaLarga', ['2026-08-02'], '+52 1 625 111 0033');
        $this->paciente('LadaCorta', ['2026-08-03'], '526251110044');
        $this->paciente('Roto', ['2026-08-04'], '12345');
        $this->paciente('Basura', ['2026-08-05'], 'no tiene');

        $filas = $this->filas($this->listado());

        $this->assertStringContainsString('https://wa.me/526251110022', $filas['ConTel']['whatsapp_url']);
        $this->assertStringContainsString('wa.me/526251110033', $filas['LadaLarga']['whatsapp_url'], 'la lada 521 se quita');
        $this->assertStringContainsString('wa.me/526251110044', $filas['LadaCorta']['whatsapp_url'], 'la lada 52 se quita');
        $this->assertNull($filas['Roto']['whatsapp_url'], 'sin 10 dígitos limpios no se pinta el botón');
        $this->assertNull($filas['Basura']['whatsapp_url']);
    }

    public function test_el_saludo_de_whatsapp_lleva_la_identidad_de_esta_instalacion(): void
    {
        // White-label: el nombre sale de Configuración → Empresa, no quemado en el código.
        Setting::set('company_name', 'Hospital de Demostración');
        $this->paciente('ConTel', ['2026-08-01'], '6251110022');

        $url = $this->filas($this->listado())['ConTel']['whatsapp_url'];

        $this->assertStringContainsString(rawurlencode('Hospital de Demostración'), $url);
    }

    // --------------------------------------------------------------- export

    public function test_el_export_respeta_el_chip_activo_y_sale_con_bom_utf8(): void
    {
        $this->paciente('Perdida', [now()->subMonths(8)->toDateString()]);
        $this->paciente('Activa', [now()->toDateString()]);

        $response = $this->actingAs($this->admin)->get('/patients/history-export?chip=sin6m');

        $response->assertOk();
        $response->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $response->assertHeader('Content-Disposition', 'attachment; filename="historico-pacientes.csv"');

        $csv = $response->streamedContent();

        // Sin BOM, Excel abre el archivo como Latin-1 y muestra Ã± en vez de ñ.
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString('Primer procedimiento', $csv);
        $this->assertStringContainsString('Perdida', $csv);
        $this->assertStringNotContainsString('Activa', $csv, 'se exporta lo que se ve, no todo el padrón');
    }

    public function test_el_export_comparte_los_filtros_de_busqueda_de_la_pantalla(): void
    {
        $this->paciente('Ana', ['2026-08-01'], '6251110022');
        $this->paciente('Otra', ['2026-08-01'], '6259998877');

        $csv = $this->actingAs($this->admin)->get('/patients/history-export?search=625-111-00-22')
            ->assertOk()->streamedContent();

        $this->assertStringContainsString('Ana', $csv);
        $this->assertStringNotContainsString('Otra', $csv);
    }

    public function test_el_export_deja_rastro_de_quien_extrajo_datos_personales(): void
    {
        // 🔴 Cliente vivo: el CSV es una extracción masiva de PHI. NOM-024 / LFPDPPP
        // piden saber quién la hizo; sin este registro el archivo sale sin huella.
        $this->paciente('Ana', ['2026-08-01']);

        $this->actingAs($this->admin)->get('/patients/history-export?chip=frecuentes')->assertOk();

        $this->assertDatabaseHas('audit_log', [
            'user_id' => $this->admin->id,
            'action' => 'PATIENT_HISTORY_EXPORT',
        ]);
    }

    public function test_el_export_no_es_una_puerta_trasera_a_la_pantalla_apagada(): void
    {
        // La ruta del CSV lleva el MISMO gate de vista que la pantalla que refleja: si a
        // un usuario le apagaron Pacientes, tampoco puede bajarse el padrón entero en CSV.
        $this->paciente('Ana', ['2026-08-01']);

        $recepcion = User::forceCreate([
            'name' => 'Recepción', 'email' => 'rec'.(++self::$seq).'@test.local',
            'password' => bcrypt('secret'), 'role' => UserRole::RECEPCION,
            'branch_id' => $this->branch->id, 'active' => true,
        ]);

        // Con la vista encendida sí baja el CSV…
        $this->actingAs($recepcion)->get('/patients/history-export')->assertOk();

        // …y apagada, la pantalla Y el export devuelven 404 por igual.
        UserViewOverride::create([
            'user_id' => $recepcion->id, 'view_key' => 'menu.pacientes',
            'capability' => 'ver', 'enabled' => false,
        ]);

        $this->actingAs($recepcion)->get('/patients')->assertNotFound();
        $this->actingAs($recepcion)->get('/patients/history-export')->assertNotFound();
    }

    // --------------------------------------------------------- entrada sucia

    public function test_los_filtros_basura_no_llegan_al_sql_y_se_ignoran(): void
    {
        $this->paciente('Ana', ['2026-08-01']);

        $response = $this->listado([
            'chip' => '../etc/passwd',
            'from' => "2026-08-01' OR 1=1 --",
            'to' => '2026-02-31',
            'gender' => 'DROP TABLE',
            'age_min' => 'x',
            'payer_id' => 'abc',
        ]);

        $this->assertSame(['Ana'], $this->nombres($response));

        $filtros = $response->viewData('page')['props']['filters'];
        $this->assertNull($filtros['chip']);
        $this->assertNull($filtros['from']);
        $this->assertNull($filtros['to']);
        $this->assertNull($filtros['gender']);
        $this->assertNull($filtros['age_min']);
        $this->assertNull($filtros['payer_id']);
    }
}
