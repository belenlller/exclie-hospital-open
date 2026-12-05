<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Patient;
use App\Models\Payment;
use App\Models\Setting;
use App\Models\Study;
use App\Models\StudyType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * LA LIMPIEZA NO PUEDE DEJAR DINERO DE MENTIRA EN LA CAJA.
 *
 * La primera versión de esta orden borraba pacientes, servicios y dependencias, y falló contra
 * la base real de la clínica. Investigando el error salió algo peor: **`payments` no cuelga del
 * paciente** —no tiene `patient_id`, se une a los estudios por `payment_study`—, así que borrar
 * a las pacientes de prueba habría dejado los cobros del beta test en la caja sin nada detrás.
 * Dinero de mentira, indistinguible del real, en el corte, en los reportes y en la contabilidad.
 *
 * Lo que se prueba aquí es el equilibrio: que el cobro de prueba SÍ se vaya (con su entrada de
 * ingreso, que sobreviviría por `nullOnDelete`), y que un cobro que también cubre a una paciente
 * real NO se vaya, porque borrarlo le quitaría a ella un pago que hizo.
 */
class PurgeTestDataKeepsTheBooksHonestTest extends TestCase
{
    use RefreshDatabase;

    private Branch $unidad;

    private User $cajera;

    private StudyType $servicio;

    protected function setUp(): void
    {
        parent::setUp();

        Setting::set('clinic_live', false);

        $this->unidad = Branch::create(['name' => 'Unidad Principal']);
        $this->cajera = User::create([
            'name' => 'Caja', 'email' => 'caja@test.local', 'password' => bcrypt('secret'),
            'role' => UserRole::ADMINISTRATIVO->value, 'branch_id' => $this->unidad->id, 'active' => true,
        ]);
        $this->servicio = StudyType::factory()->create(['name' => 'PRUEBA-Lipoescultura']);
    }

    private function paciente(string $nombre): Patient
    {
        return Patient::factory()->create(['first_name' => $nombre, 'paternal_last_name' => 'Beta']);
    }

    private function estudio(Patient $p): Study
    {
        return Study::factory()->create([
            'patient_id' => $p->id,
            'branch_id' => $this->unidad->id,
        ]);
    }

    private function cobro(array $estudios, float $total): Payment
    {
        $pago = Payment::create([
            'branch_id' => $this->unidad->id,
            'collected_by' => $this->cajera->id,
            'payment_method' => 'efectivo',
            'subtotal' => $total, 'tax' => 0, 'total' => $total,
        ]);

        foreach ($estudios as $e) {
            DB::table('payment_study')->insert(['payment_id' => $pago->id, 'study_id' => $e->id]);
        }

        DB::table('payment_categories')->insert([
            'payment_id' => $pago->id, 'study_type_id' => $this->servicio->id,
            'amount' => $total, 'created_at' => now(), 'updated_at' => now(),
        ]);

        DB::table('income_entries')->insert([
            'payment_id' => $pago->id, 'branch_id' => $this->unidad->id, 'user_id' => $this->cajera->id,
            'amount' => $total, 'concept' => 'Cobro', 'entry_date' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $pago;
    }

    public function test_el_cobro_de_prueba_sale_de_la_caja_y_de_los_libros(): void
    {
        $ana = $this->paciente('PRUEBA Ana');
        $cobro = $this->cobro([$this->estudio($ana)], 39672.00);

        $this->artisan('his:purgar-datos-de-prueba --ejecutar')->assertSuccessful();

        $this->assertDatabaseMissing('patients', ['id' => $ana->id]);
        $this->assertDatabaseMissing('payments', ['id' => $cobro->id]);

        // El renglón del ingreso sobrevive al cobro por `nullOnDelete`: si no se borra aparte,
        // los $39,672 se quedan en los libros con la referencia en blanco.
        $this->assertSame(0, DB::table('income_entries')->count(),
            'El ingreso del cobro de prueba sigue en los libros.');

        // Y sin cobros que lo referencien, el servicio de prueba ya puede irse.
        $this->assertDatabaseMissing('study_types', ['id' => $this->servicio->id]);
    }

    public function test_un_cobro_compartido_con_una_paciente_real_no_se_toca(): void
    {
        $ana = $this->paciente('PRUEBA Ana');
        $real = Patient::factory()->create(['first_name' => 'María', 'paternal_last_name' => 'Hernández']);

        $compartido = $this->cobro([$this->estudio($ana), $this->estudio($real)], 5000.00);

        $this->artisan('his:purgar-datos-de-prueba --ejecutar')->assertSuccessful();

        $this->assertDatabaseMissing('patients', ['id' => $ana->id]);
        $this->assertDatabaseHas('patients', ['id' => $real->id]);
        // Borrarlo le habría quitado a ella un pago que sí hizo.
        $this->assertDatabaseHas('payments', ['id' => $compartido->id]);
    }

    public function test_con_clinic_live_encendida_no_borra_nada(): void
    {
        Setting::set('clinic_live', true);
        $ana = $this->paciente('PRUEBA Ana');

        $this->artisan('his:purgar-datos-de-prueba --ejecutar')->assertFailed();

        $this->assertDatabaseHas('patients', ['id' => $ana->id]);
    }

    public function test_el_ensayo_no_borra(): void
    {
        $ana = $this->paciente('PRUEBA Ana');
        $cobro = $this->cobro([$this->estudio($ana)], 1000.00);

        $this->artisan('his:purgar-datos-de-prueba')->assertSuccessful();

        $this->assertDatabaseHas('patients', ['id' => $ana->id]);
        $this->assertDatabaseHas('payments', ['id' => $cobro->id]);
    }
}
