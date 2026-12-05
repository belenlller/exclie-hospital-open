<?php

namespace Tests\Feature\Security;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Patient;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * M2 (revisión de seguridad 2026-11-23): EL AUTOCOMPLETADO DE PACIENTES NO ES UN PADRÓN ABIERTO.
 *
 * `/patients/autocomplete` (y la bandeja de Procedimientos, que usa el mismo método) devolvía
 * por cada uno de hasta diez pacientes correo, segundo teléfono, estado, municipio, estado
 * civil y ocupación, que ninguna pantalla pinta: `PatientPicker` muestra nombre, edad, teléfono
 * y procedimientos; la Lista de Trabajo, al elegir, nombre, teléfono y domicilio; la bandeja, el
 * nombre. Ahora salen solo esos.
 *
 * Quién puede llamar a la ruta NO cambia aquí (hoy basta la sesión): eso queda para el responsable del producto.
 */
class PatientAutocompleteMinimizationTest extends TestCase
{
    use RefreshDatabase;

    /** Lo que ya no viaja a ningún navegador por esta vía. */
    private const NUNCA = ['email', 'phone_secondary', 'state', 'municipality', 'civil_status', 'occupation', 'birth_date'];

    private Branch $unidad;

    protected function setUp(): void
    {
        parent::setUp();
        $this->unidad = Branch::factory()->create();
        Patient::factory()->create([
            'first_name' => 'Zoraida', 'paternal_last_name' => 'Ficticia',
            'email' => 'zoraida@ejemplo.test', 'phone_primary' => '6250000001', 'phone_secondary' => '6250000002',
            'address' => 'Calle Ficticia 123', 'state' => 'CHIHUAHUA', 'municipality' => 'CHIHUAHUA',
            'civil_status' => 'Soltera', 'occupation' => 'Ficticia',
        ]);
    }

    private function usuario(UserRole $rol): User
    {
        static $n = 0;

        return User::forceCreate([
            'name' => 'Persona ficticia '.(++$n), 'email' => "ac{$n}@ejemplo.test", 'password' => bcrypt('x'),
            'role' => $rol, 'branch_id' => $this->unidad->id, 'active' => true,
        ]);
    }

    private function buscar(User $u, string $ruta = '/patients/autocomplete'): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($u)->getJson($ruta.'?q=Zoraida');
    }

    public function test_quien_ve_el_padron_recibe_lo_que_pinta_la_lista_de_trabajo_y_nada_mas(): void
    {
        $fila = $this->buscar($this->usuario(UserRole::RECEPCION))->assertOk()->json(0);

        $this->assertSame('Zoraida', $fila['first_name']);
        // Teléfono y domicilio: la Lista de Trabajo los muestra para confirmar a quién se eligió.
        $this->assertSame('6250000001', $fila['phone_primary']);
        $this->assertSame('Calle Ficticia 123', $fila['address']);
        foreach (self::NUNCA as $campo) {
            $this->assertArrayNotHasKey($campo, $fila, "El autocompletado volvió a entregar «{$campo}»");
        }
    }

    public function test_quien_solo_agenda_elige_paciente_sin_ver_sus_datos_de_contacto(): void
    {
        // El médico abre AgendaQX (usa el buscador) pero no el padrón.
        $fila = $this->buscar($this->usuario(UserRole::MEDICO))->assertOk()->json(0);

        $this->assertSame('Zoraida', $fila['first_name']);
        $this->assertArrayHasKey('label', $fila);
        $this->assertArrayNotHasKey('phone_primary', $fila);
        $this->assertArrayNotHasKey('address', $fila);
        foreach (self::NUNCA as $campo) {
            $this->assertArrayNotHasKey($campo, $fila);
        }
    }

    public function test_sin_ninguna_pantalla_que_lo_use_no_hay_autocompletado(): void
    {
        // Dependencia (aseguradora externa): ninguna de las pantallas del buscador.
        $this->buscar($this->usuario(UserRole::DEPENDENCIA))->assertForbidden();
    }

    public function test_la_dependencia_no_encuentra_pacientes_por_la_bandeja(): void
    {
        // A2: el rol excluido del expediente pasa el permiso de la ruta, pero no recibe filas.
        $this->buscar($this->usuario(UserRole::DEPENDENCIA), '/interpretations/patients/search')
            ->assertOk()->assertExactJson([]);
    }

    public function test_la_bandeja_de_procedimientos_sigue_buscando_con_su_propio_permiso(): void
    {
        // Su ruta ya exige `ver-interpretaciones`; recibe nombre, edad, sexo y conteo.
        // Con el MÉDICO (entra a la bandeja y no al padrón). Antes se probaba con DEPENDENCIA, pero
        // A2 (rama de permisos clínicos, integrada en el mismo main) la dejó fuera de la bandeja:
        // su búsqueda responde vacía y esta prueba quedó en rojo en main 0d34877 (revisión 2026-11-25).
        // Desde el cierre del 2026-11-25 (PatientPolicy por unidad) la bandeja solo encuentra a
        // quien el médico alcanza: un procedimiento suyo en su unidad.
        $medico = $this->usuario(UserRole::MEDICO);
        $this->buscar($medico, '/interpretations/patients/search')->assertOk()->assertJsonCount(0);
        \App\Models\Study::factory()->create(['patient_id' => Patient::where('first_name', 'Zoraida')->value('id'),
            'branch_id' => $this->unidad->id, 'radiologist_id' => $medico->id]);
        $fila = $this->buscar($medico, '/interpretations/patients/search')
            ->assertOk()->json(0);

        $this->assertSame('Zoraida', $fila['first_name']);
        $this->assertArrayHasKey('studies_count', $fila);
        $this->assertArrayNotHasKey('phone_primary', $fila);
        $this->assertArrayNotHasKey('email', $fila);
    }
}
